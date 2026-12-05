<?php

/*
 * This file is part of dpi/graph-neo4j-adapter.
 *
 * SPDX-License-Identifier: BSD-3-Clause
 * License text: https://spdx.org/licenses/BSD-3-Clause.html
 */

declare(strict_types=1);

namespace Dpi\Graph\Adapter\Bridge\Neo4j\Tests;

use Dpi\Graph\Adapter;
use Dpi\Graph\Adapter\Bridge\Neo4j;
use Dpi\Graph\Algorithm;
use Dpi\Graph\Filter;
use Dpi\Graph\Id;
use Dpi\Graph\Node;
use Dpi\Graph\Tests;
use PHPUnit\Framework\Attributes\Group;

/**
 * Runs the contract against the Neo4j at NEO4J_TEST_URL, in a separate
 * namespace for the test.
 */
#[Group('neo4j')]
final class Neo4jAdapterTest extends Tests\Contract\AbstractGraphAdapterContract
{
    #[\Override]
    protected function createAdapter(): Adapter\GraphAdapterInterface
    {
        return new Neo4j\Neo4jAdapter(Neo4j\Neo4jClientFactory::create(Tests\Env::require('NEO4J_TEST_URL')));
    }

    /**
     * With APOC, an import batch goes as JSON (see Neo4jAdapter::unwindRows()):
     * every type comes back as sent.
     */
    public function testImportValueTypes(): void
    {
        $props = ['i' => 3, 'f' => 12.0, 'tenth' => 0.1, 'big' => \PHP_INT_MAX, 'b' => false, 's' => 'é/"x', 'l' => [1, 2]];
        $this->store->import(Node\Nodes::fromArray(['T1' => $props, 'T2' => []]), Tests\Fixture\Edges::of([['T1', 'T2', ['w' => 1.0]]]));

        $path = $this->store->algorithm(Algorithm\FewestHops\FewestHops::class)->find(new Algorithm\FewestHops\FewestHopsQuery(
            from: Id\NodeId::of('T1'),
            to: Id\NodeId::of('T2'),
        ));
        self::assertNotNull($path);
        $stored = array_intersect_key($path->nodes[0]->props->toArray(), $props);
        ksort($props);
        // Neo4j keeps no property order
        ksort($stored);
        self::assertSame($props, $stored);
        self::assertSame(1.0, $path->edges[0]->props['w']);
    }

    /**
     * With APOC, nodes() and edges() read the rows as JSON (see
     * Neo4jAdapter::select()): every type comes back as stored, and a string
     * that JSON would write for NAN or INF stays a string.
     */
    public function testReadValueTypes(): void
    {
        $props = ['i' => 3, 'f' => 12.0, 'tenth' => 0.1, 'big' => \PHP_INT_MAX, 'b' => false, 's' => 'é/"x', 'l' => [1.5, 2.0], 'nanText' => 'NaN'];
        $this->store->import(Node\Nodes::fromArray(['T1' => $props, 'T2' => []]), Tests\Fixture\Edges::of([['T1', 'T2', ['w' => 1.0, 'l' => [1, 2]]]]));

        [$nodeProps] = [...self::values($this->store->nodes(new Filter\Criteria\NodeCriteria(ids: [Id\NodeId::of('T1')])))];
        $stored = array_intersect_key($nodeProps->toArray(), $props);
        ksort($props);
        // Neo4j keeps no property order
        ksort($stored);
        self::assertSame($props, $stored);
        [$edgeProps] = [...self::values($this->store->edges(new Filter\Criteria\EdgeCriteria(from: [Id\NodeId::of('T1')])))];
        self::assertSame(1.0, $edgeProps['w']);
        self::assertSame([1, 2], $edgeProps['l']);
    }

    /**
     * JSON has no NAN or INF, so a read of such values is fetched again, row by
     * row.
     */
    public function testReadNonJson(): void
    {
        $this->store->import(Node\Nodes::fromArray(['F1' => ['nan' => \NAN, 'inf' => \INF], 'F2' => []]), Tests\Fixture\Edges::of([['F1', 'F2', ['w' => -\INF]]]));

        [$nodeProps] = [...self::values($this->store->nodes(new Filter\Criteria\NodeCriteria(ids: [Id\NodeId::of('F1')])))];
        self::assertNan($nodeProps['nan']);
        self::assertSame(\INF, $nodeProps['inf']);
        [$edgeProps] = [...self::values($this->store->edges(new Filter\Criteria\EdgeCriteria(from: [Id\NodeId::of('F1')])))];
        self::assertSame(-\INF, $edgeProps['w']);
    }

    /**
     * The values of an iterable keyed by objects, checking there is exactly
     * one.
     *
     * @template V
     *
     * @param iterable<mixed, V> $items
     *
     * @return list<V>
     */
    private static function values(iterable $items): array
    {
        $values = [];
        foreach ($items as $value) {
            $values[] = $value;
        }
        self::assertCount(1, $values);

        return $values;
    }

    /**
     * JSON has no NAN or INF, so such a batch is sent as maps.
     */
    public function testImportNonJson(): void
    {
        $this->store->import(Node\Nodes::fromArray(['F1' => ['nan' => \NAN, 'inf' => \INF], 'F2' => []]), Tests\Fixture\Edges::of([['F1', 'F2', ['w' => -\INF]]]));

        $path = $this->store->algorithm(Algorithm\FewestHops\FewestHops::class)->find(new Algorithm\FewestHops\FewestHopsQuery(
            from: Id\NodeId::of('F1'),
            to: Id\NodeId::of('F2'),
        ));
        self::assertNotNull($path);
        self::assertNan($path->nodes[0]->props['nan']);
        self::assertSame(\INF, $path->nodes[0]->props['inf']);
        self::assertSame(-\INF, $path->edges[0]->props['w']);
    }
}
