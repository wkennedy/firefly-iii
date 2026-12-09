<?php

/*
 * FakesModelServer.php
 * Copyright (c) 2026 the fork authors.
 *
 * This file is part of a fork of Firefly III (https://github.com/firefly-iii).
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see https://www.gnu.org/licenses/.
 */

declare(strict_types=1);

namespace Tests\integration\Fork\Chat;

use FireflyIII\Fork\Chat\ModelCatalog;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

/**
 * FORK: canned answers from an OpenAI-compatible model server. A MockHandler with an empty queue
 * throws on any request, which is how a test asserts that nothing was asked.
 */
trait FakesModelServer
{
    /**
     * @param list<mixed> $responses
     */
    private function catalog(array $responses = []): ModelCatalog
    {
        return new ModelCatalog(new Client(['handler' => HandlerStack::create(new MockHandler($responses))]));
    }

    private function models(string ...$ids): Response
    {
        return new Response(
            200,
            [],
            (string) json_encode([
                'object' => 'list',
                'data'   => array_map(static fn(string $id): array => ['id' => $id, 'object' => 'model'], $ids)
            ])
        );
    }

    /**
     * Like catalog(), but every request it makes is appended to $sent (Guzzle history entries).
     *
     * @param list<mixed>                    $responses
     * @param array<int, array<string, mixed>> $sent
     */
    private function recordingCatalog(array $responses, array &$sent): ModelCatalog
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($sent));

        return new ModelCatalog(new Client(['handler' => $stack]));
    }

    private function useModelServer(): void
    {
        config([
            'cache.default'        => 'array',
            'fork.chat_llm_url'    => 'http://10.0.0.5:1234/v1',
            'fork.chat_model'      => '',
            'fork.chat_llm_key'    => '',
            'fork.chat_status_ttl' => 30
        ]);
    }
}
