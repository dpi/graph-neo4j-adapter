<?php

/*
 * This file is part of dpi/graph-neo4j-adapter.
 *
 * SPDX-License-Identifier: BSD-3-Clause
 * License text: https://spdx.org/licenses/BSD-3-Clause.html
 */

declare(strict_types=1);

namespace Dpi\Graph\Adapter\Bridge\Neo4j;

use Dpi\Graph\Adapter;
use Dpi\Graph\Adapter\Bridge\Neo4j;
use Dpi\Graph\Algorithm;
use Dpi\Graph\Support;
use Laudis\Neo4j\Contracts\ClientInterface;
use Laudis\Neo4j\Types\CypherList;
use Laudis\Neo4j\Types\CypherMap;

use function Safe\ini_get;
use function Safe\preg_replace;

/**
 * A GraphAdapterInterface backed by Neo4j 5.x, over Bolt with
 * laudis/neo4j-php-client.
 *
 * AbstractCypherAdapter contains the queries. Neo4jAdapter adds native
 * `shortestPath()`, uniqueness constraints, and, when APOC is installed, the
 * APOC Dijkstra and imports and large reads sent as JSON. Other cheapest-path
 * searches run in PHP.
 */
final class Neo4jAdapter extends Adapter\Cypher\AbstractCypherAdapter
{
    /**
     * The pattern for a namespace: the characters that a label and a constraint
     * name may contain without quoting, because labels and names end with the
     * namespace (Node_<namespace>, graph_node_id_<namespace>).
     *
     * Neo4j names are case-sensitive.
     */
    private const NAMESPACE_PATTERN = '/^[A-Za-z][A-Za-z0-9_]{0,63}$/';
    private const NAMESPACE_RULE = 'a letter then up to 63 letters, digits or underscores';

    private ?bool $apoc = null;

    private ?bool $apocJson = null;

    /**
     * @param string|null $namespace
     *   see withNamespace()
     */
    public function __construct(
        private readonly ClientInterface $client,
        private readonly ?string $namespace = null,
    ) {
        Adapter\Storage\GraphNamespace::check($namespace, self::NAMESPACE_PATTERN, self::NAMESPACE_RULE);
    }

    /**
     * For a graph stored before nodes had qualified ids: drops the constraint
     * on node ids (graph_node_id), which an id in a property other than `id`
     * could break, and empties the graph (resetEarlierLayout()).
     */
    #[\Override]
    public function ensureSchema(): void
    {
        $this->query('DROP CONSTRAINT ' . $this->name('graph_node_id') . ' IF EXISTS', write: true);
        foreach ($this->constraints() as $name => [$label, $property]) {
            $this->query("CREATE CONSTRAINT {$name} IF NOT EXISTS FOR (x:{$label}) REQUIRE x.{$property} IS UNIQUE", write: true);
        }
        $this->query('CREATE INDEX ' . $this->name('graph_node_id_property') . ' IF NOT EXISTS FOR (x:Node) ON (' . Adapter\Cypher\CypherFilter::property('x', $this->idProperty()) . ')', write: true);
        $this->resetEarlierLayout();
    }

    #[\Override]
    public function reset(): void
    {
        // In batches, so a big graph does not have to be deleted inside one
        // transaction. By label, so other namespaces are left alone.
        $this->query('MATCH (n) WHERE n:Node OR n:SavedPath CALL { WITH n DETACH DELETE n } IN TRANSACTIONS OF 10000 ROWS', write: true);
    }

    /**
     * Community edition has only one database, so a namespace is a pair of
     * labels, Node_<namespace> and SavedPath_<namespace>, each label with a
     * separate constraint.
     *
     * Edges and steps join only nodes within the same namespace.
     */
    #[\Override]
    #[\NoDiscard]
    public function withNamespace(?string $namespace): static
    {
        return new self(
            client: $this->client,
            namespace: $namespace,
        )
            |> $this->keepPropsFactory(...)
            |> $this->keepNodeFactory(...)
            |> $this->keepIdProperty(...);
    }

    #[\Override]
    public function acceptsNamespace(string $namespace): bool
    {
        return 1 === preg_match(self::NAMESPACE_PATTERN, $namespace);
    }

    /**
     * Lists the namespaces that have a constraint named
     * graph_node_qualified_id_<namespace>, or a node labelled Node_<namespace>.
     */
    #[\Override]
    public function namespaces(): array
    {
        $namespaces = array_unique([
            ...Adapter\Storage\GraphNamespace::extract(array_map(static fn (array $row): string => Support\Value::string($row['name']), $this->query('SHOW CONSTRAINTS YIELD name RETURN name')), '/^graph_node_qualified_id_(.+)$/', self::NAMESPACE_PATTERN),
            ...Adapter\Storage\GraphNamespace::extract(array_map(static fn (array $row): string => Support\Value::string($row['label']), $this->query('CALL db.labels() YIELD label RETURN label')), '/^Node_(.+)$/', self::NAMESPACE_PATTERN),
        ]);
        sort($namespaces);

        return $namespaces;
    }

    #[\Override]
    public function drop(): void
    {
        $this->reset();
        foreach ([...array_keys($this->constraints()), $this->name('graph_node_id')] as $name) {
            $this->query("DROP CONSTRAINT {$name} IF EXISTS", write: true);
        }
        $this->query('DROP INDEX ' . $this->name('graph_node_id_property') . ' IF EXISTS', write: true);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     *   the uniqueness constraints: name => [label (as the queries write the
     *   label), property]
     */
    private function constraints(): array
    {
        return [
            $this->name('graph_node_qualified_id') => ['Node', Adapter\Storage\StorageIds::QUALIFIED_ID_PROPERTY],
            $this->name('graph_saved_path_id') => ['SavedPath', 'id'],
        ];
    }

    /**
     * The name of a constraint or an index in this namespace.
     */
    private function name(string $name): string
    {
        return null === $this->namespace ? $name : "{$name}_{$this->namespace}";
    }

    /**
     * Runs a statement and reads the whole result.
     *
     * The client is lazy: a statement runs to completion only once the
     * statement result is read. Every statement, including DDL and the batched
     * delete in reset(), goes through query(), so each statement finishes
     * before the next statement starts.
     */
    #[\Override]
    protected function query(string $cypher, array $params = [], bool $write = false): array
    {
        if (null !== $this->namespace) {
            // The queries are written with the labels of the default namespace,
            // so swap in the labels of this namespace.
            $cypher = preg_replace('/:(Node|SavedPath)\\b/', ':$1_' . $this->namespace, $cypher);
        }

        $rows = [];
        // The client connects on the first statement. A failed connection
        // throws, and the socket also raises a warning, which @ hides.
        foreach (@$this->client->run($cypher, $params) as $row) {
            $rows[] = Support\Value::map(self::plain($row));
        }

        return $rows;
    }

    /**
     * Readers of the values of a CypherMap or CypherList, by class (see
     * built()), or null until first used.
     *
     * @var array<class-string, \Closure(object): (array<array-key, mixed>|null)>|null
     */
    private static ?array $readers = null;

    /**
     * Converts the client result types into plain nested arrays.
     *
     * The client conversion goes only one level deep.
     */
    private static function plain(mixed $value): mixed
    {
        if (!$value instanceof CypherList && !$value instanceof CypherMap) {
            return $value;
        }
        $read = (self::$readers ??= self::readers())[$value::class] ?? null;

        return array_map(self::plain(...), (null === $read ? null : $read($value)) ?? $value->toArray());
    }

    /**
     * For each of CypherMap and CypherList, a reader that returns the values of
     * a sequence built from an array, and null for any other sequence.
     *
     * Such a sequence contains every value already, and toArray() of the
     * sequence costs more the more sequences are alive, so that reading a
     * 40k-row result took twice as long as receiving the result. When the
     * client classes lack the properties read, plain() uses toArray().
     *
     * @return array<class-string, \Closure(object): (array<array-key, mixed>|null)>
     */
    private static function readers(): array
    {
        $readers = [];
        foreach ([CypherMap::class, CypherList::class] as $class) {
            if (property_exists($class, 'generator') && property_exists($class, 'cache') && property_exists($class, 'keyCache')) {
                /** @var \Closure(object): (array<array-key, mixed>|null) $reader */
                $reader = \Closure::bind(
                    // @phpstan-ignore property.notFound, property.notFound, property.notFound, property.notFound
                    static fn (object $sequence): ?array => $sequence->generator instanceof \ArrayIterator && count($sequence->cache) === count($sequence->keyCache) ? $sequence->cache : null,
                    null,
                    $class,
                );
                $readers[$class] = $reader;
            }
        }

        return $readers;
    }

    /**
     * Fetches the rows as one JSON string from APOC, when APOC is installed
     * (checked once per adapter).
     *
     * The client decodes a result value by value, which costs far more than the
     * query itself on a large result. Collecting after `WITH ... ORDER BY`
     * keeps the order. JSON sends NaN and the infinities as strings, so a
     * result with such a string is fetched again, row by row.
     */
    #[\Override]
    protected function select(string $match, array $columns, string $order, array $params): array
    {
        if (!$this->hasApocJson()) {
            return parent::select($match, $columns, $order, $params);
        }

        $names = array_keys($columns);
        $with = implode(', ', array_map(static fn (string $column, string $expression): string => "{$expression} AS {$column}", $names, $columns));
        $json = $this->query("{$match} WITH {$with}{$order} RETURN apoc.convert.toJson(collect([" . implode(', ', $names) . '])) AS rows', $params)[0]['rows'] ?? null;
        try {
            $values = json_decode(Support\Value::string($json), true, flags: \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $values = null;
        }
        if (!is_array($values) || self::holdsNonFinite($values)) {
            return parent::select($match, $columns, $order, $params);
        }

        $rows = [];
        foreach ($values as $row) {
            $rows[] = array_combine($names, is_array($row) ? $row : []);
        }

        return $rows;
    }

    /**
     * Whether decoded JSON contains a string that apoc.convert.toJson() writes
     * for NaN or an infinity.
     *
     * @param array<mixed> $values
     */
    private static function holdsNonFinite(array $values): bool
    {
        $found = false;
        array_walk_recursive($values, static function (mixed $value) use (&$found): void {
            if ('NaN' === $value || 'Infinity' === $value || '-Infinity' === $value) {
                $found = true;
            }
        });

        return $found;
    }

    #[\Override]
    protected function stringOrNull(string $property): string
    {
        return "CASE WHEN {$property} IS :: STRING THEN {$property} END";
    }

    /**
     * Sends an import batch as one JSON string for APOC to decode, when APOC is
     * installed (checked once per adapter).
     *
     * The Bolt client writes each value of a parameter to the socket
     * separately, so a batch of maps costs one write per id, key and property.
     * A 40k-edge import took about 2.8s that way, against about 0.5s as JSON.
     * Values that JSON cannot represent (NAN, INF, invalid UTF-8) are sent as
     * maps. Everything is sent as maps when json_encode() would round floats
     * (when serialize_precision is not -1).
     */
    #[\Override]
    protected function unwindRows(array $rows): array
    {
        if ('-1' === ini_get('serialize_precision') && $this->hasApocJson()) {
            try {
                // Floats keep the fraction, otherwise 12.0 would arrive as an
                // integer.
                return ['apoc.convert.fromJsonList($rows)', json_encode($rows, \JSON_PRESERVE_ZERO_FRACTION | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR)];
            } catch (\JsonException) {
                // JSON cannot represent the batch, so send the batch as maps.
            }
        }

        return parent::unwindRows($rows);
    }

    /**
     * The native Neo4j shortestPath(), and the APOC Dijkstra when APOC is
     * installed (checked once per adapter).
     */
    #[\Override]
    protected function algorithms(): Algorithm\Algorithms
    {
        [$defaults, $ids] = [$this->defaultAlgorithms(), $this->storageIds()];

        return parent::algorithms()
            ->with(Algorithm\FewestHops\FewestHops::class, new Neo4j\Algorithm\Neo4jFewestHops($this->query(...), $this->toPath(...), $ids, $defaults->fewestHops()))
            ->with(Algorithm\CheapestPaths\CheapestPaths::class, new Neo4j\Algorithm\Neo4jCheapestPaths($this->query(...), $this->toPath(...), $this->hasApoc(...), $ids, $defaults->cheapestPaths()));
    }

    private function hasApoc(): bool
    {
        return $this->apoc ??= [] !== $this->query("SHOW PROCEDURES YIELD name WHERE name = 'apoc.algo.dijkstra' RETURN name");
    }

    /**
     * Whether the APOC JSON functions are installed: apoc.convert.fromJsonList
     * for unwindRows(), and apoc.convert.toJson for select().
     */
    private function hasApocJson(): bool
    {
        return $this->apocJson ??= 2 === count($this->query("SHOW FUNCTIONS YIELD name WHERE name IN ['apoc.convert.fromJsonList', 'apoc.convert.toJson'] RETURN name"));
    }
}
