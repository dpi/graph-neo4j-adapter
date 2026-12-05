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
use Dpi\Graph\Traversal;

/**
 * The native Neo4j shortestPath(), which applies the filter inside the search,
 * between two different nodes. $fallback searches in PHP from a node to the
 * same node.
 */
final readonly class Neo4jFewestHops implements Algorithm\FewestHops\FewestHops
{
    /**
     * @param \Closure(string, array<string,mixed>): list<array<string,mixed>> $query
     *   AbstractCypherAdapter::query()
     * @param \Closure(array<string,mixed>): Traversal\Path $toPath
     *   AbstractCypherAdapter::toPath()
     */
    public function __construct(
        private \Closure $query,
        private \Closure $toPath,
        private Adapter\Storage\StorageIds $ids,
        private Algorithm\FewestHops\FewestHops $fallback,
    ) {
    }

    public function find(Algorithm\FewestHops\FewestHopsQuery $query): ?Traversal\Path
    {
        [$from, $to] = $this->ids->qualifiedList($query->from, $query->to);
        // A shortest-path search needs two different ends.
        if ($from === $to) {
            return $this->fallback->find($query);
        }

        [$predicates, $params] = Adapter\Cypher\CypherFilter::compile($query->filter);
        $rows = ($this->query)(
            "MATCH (a:Node {_qualifiedId: \$from}), (b:Node {_qualifiedId: \$to})
             MATCH p = shortestPath((a)-[:EDGE*1..{$query->maxHops}]->(b))" . ([] === $predicates ? '' : ' WHERE ' . implode(' AND ', $predicates)) . '
             RETURN ' . Adapter\Cypher\AbstractCypherAdapter::PATH_PROJECTION,
            ['from' => $from, 'to' => $to] + $params,
        );

        return isset($rows[0]) ? ($this->toPath)($rows[0]) : null;
    }
}
