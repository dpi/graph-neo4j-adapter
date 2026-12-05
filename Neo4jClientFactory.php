<?php

/*
 * This file is part of dpi/graph-neo4j-adapter.
 *
 * SPDX-License-Identifier: BSD-3-Clause
 * License text: https://spdx.org/licenses/BSD-3-Clause.html
 */

declare(strict_types=1);

namespace Dpi\Graph\Adapter\Bridge\Neo4j;

use Laudis\Neo4j\ClientBuilder;
use Laudis\Neo4j\Contracts\ClientInterface;

/**
 * Builds the Bolt client from NEO4J_URL, e.g.
 * bolt://neo4j:password@localhost:7687.
 *
 * @internal
 */
final class Neo4jClientFactory
{
    public static function create(string $url): ClientInterface
    {
        return ClientBuilder::create()->withDriver('bolt', $url)->build();
    }
}
