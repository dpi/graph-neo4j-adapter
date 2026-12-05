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

/**
 * Builds a Neo4jAdapter from a DSN such as bolt://user:password@host:7687 (or
 * neo4j://).
 */
#[Adapter\Factory\AsGraphAdapter('Neo4j', ['bolt', 'neo4j'], 'bolt://user:password@host:7687', packages: ['laudis/neo4j-php-client' => \Laudis\Neo4j\ClientBuilder::class])]
final class Neo4jAdapterFactory implements Adapter\Factory\GraphAdapterFactoryInterface
{
    public function create(Adapter\Factory\Dsn $dsn): Neo4jAdapter
    {
        return new Neo4jAdapter(Neo4jClientFactory::create($dsn->getOriginalDsn()));
    }

    public function supports(Adapter\Factory\Dsn $dsn): bool
    {
        return in_array($dsn->getScheme(), ['bolt', 'neo4j'], true);
    }
}
