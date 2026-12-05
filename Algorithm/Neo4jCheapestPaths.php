<?php

/*
 * This file is part of dpi/graph-neo4j-adapter.
 *
 * SPDX-License-Identifier: BSD-3-Clause
 * License text: https://spdx.org/licenses/BSD-3-Clause.html
 */

declare(strict_types=1);

namespace Dpi\Graph\Adapter\Bridge\Neo4j\Algorithm;

use Dpi\Graph\Adapter;
use Dpi\Graph\Algorithm;
use Dpi\Graph\Support;
use Dpi\Graph\Traversal;

/**
 * The APOC Dijkstra for the single cheapest path, when APOC is installed.
 * $fallback searches in PHP otherwise.
 *
 * The APOC Dijkstra has no cost cap, so Dijkstra runs only when there is no
 * cap. An edge without a numeric weight gets a prohibitive weight. When the
 * cheapest path still needs such an edge, a negative weight, or more than the
 * query hops, $fallback decides instead.
 */
final readonly class Neo4jCheapestPaths implements Algorithm\CheapestPaths\CheapestPaths
{
    /**
     * The weight given to an edge without a usable weight, so that Dijkstra
     * avoids such edges.
     *
     * A path that still uses such an edge is rejected.
     */
    private const UNUSABLE_WEIGHT = 1.0e300;

    /**
     * @param \Closure(string, array<string,mixed>): list<array<string,mixed>> $query
     *   AbstractCypherAdapter::query()
     * @param \Closure(array<string,mixed>): Traversal\Path $toPath
     *   AbstractCypherAdapter::toPath()
     * @param \Closure(): bool $hasApoc
     *   whether the APOC Dijkstra is installed
     */
    public function __construct(
        private \Closure $query,
        private \Closure $toPath,
        private \Closure $hasApoc,
        private Adapter\Storage\StorageIds $ids,
        private Algorithm\CheapestPaths\CheapestPaths $fallback,
    ) {
    }

    public function find(Algorithm\CheapestPaths\CheapestPathsQuery $query): array
    {
        if (1 !== $query->limit || null !== $query->filter || null !== $query->costCap || !($this->hasApoc)()) {
            return $this->fallback->find($query);
        }

        [$from, $to] = $this->ids->qualifiedList($query->from, $query->to);
        $rows = ($this->query)(
            "MATCH (a:Node {_qualifiedId: \$from}), (b:Node {_qualifiedId: \$to})
             CALL apoc.algo.dijkstra(a, b, 'EDGE>', \$weightProp, \$unusable, 1) YIELD path AS p, weight
             RETURN weight, " . Adapter\Cypher\AbstractCypherAdapter::PATH_PROJECTION,
            ['from' => $from, 'to' => $to, 'weightProp' => $query->weightProp, 'unusable' => self::UNUSABLE_WEIGHT],
        );
        if ([] === $rows) {
            return [];
        }

        $edges = Support\Value::maps($rows[0]['edgeProps'] ?? null);
        foreach ($edges as $props) {
            $weight = $props[$query->weightProp] ?? null;
            if (!(is_int($weight) || is_float($weight)) || $weight < 0) {
                return $this->fallback->find($query);
            }
        }

        return count($edges) > $query->maxHops ? $this->fallback->find($query) : [($this->toPath)($rows[0])];
    }
}
