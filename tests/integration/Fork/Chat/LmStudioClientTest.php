<?php

/*
 * LmStudioClientTest.php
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

use FireflyIII\Fork\Chat\ChatException;
use FireflyIII\Fork\Chat\LmStudioClient;
use FireflyIII\Fork\Chat\ModelCatalog;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Tests\integration\TestCase;

/**
 * FORK: the completions client sends the model the server has loaded, not a hard-coded name.
 *
 * @internal
 *
 * @coversNothing
 */
final class LmStudioClientTest extends TestCase
{
    use FakesModelServer;

    /** @var list<array{request: \Psr\Http\Message\RequestInterface}> */
    private array $sent = [];

    public function testCompletionsCarryTheApiKey(): void
    {
        config(['fork.chat_llm_key' => 'lm-key-123']);
        $client = $this->client($this->catalog([$this->models('m')]), [
            new Response(200, [], (string) json_encode(['choices' => [['message' => ['content' => 'hi']]]]))
        ]);
        $client->complete([['role' => 'user', 'content' => 'x']], []);

        self::assertSame('Bearer lm-key-123', $this->sent[0]['request']->getHeaderLine('Authorization'));
    }

    public function testFailedCompletionForgetsTheCachedStatus(): void
    {
        $catalog = $this->catalog([$this->models('a'), $this->models('b')]);
        self::assertSame('a', $catalog->status()['model']);

        $refused = static fn(): ConnectException => new ConnectException('Connection refused', new Request('POST', 'x'));
        $client  = $this->client($catalog, [$refused(), $refused(), $refused()]);

        $failed = false;

        try {
            $client->complete([['role' => 'user', 'content' => 'x']], []);
        } catch (ChatException) {
            $failed = true;
        }
        self::assertTrue($failed, 'expected a ChatException');
        self::assertSame('b', $catalog->status()['model'], 'the cached list was dropped after the failure');
    }

    public function testNoLoadedModelFailsWithoutRetrying(): void
    {
        // Two empty answers: the cached one, and the recheck current() makes before giving up.
        $client = $this->client($this->catalog([$this->models(), $this->models()]), []);

        try {
            $client->complete([['role' => 'user', 'content' => 'x']], []);
            self::fail('expected a ChatException');
        } catch (ChatException $e) {
            self::assertStringContainsString('no model is loaded', $e->getMessage());
        }
        self::assertSame([], $this->sent, 'no completion was attempted');
    }

    public function testSendsTheModelTheServerHasLoaded(): void
    {
        $client = $this->client($this->catalog([$this->models('loaded-model')]), [
            new Response(200, [], (string) json_encode(['choices' => [['message' => ['content' => 'hi']]]]))
        ]);

        self::assertSame(['content' => 'hi'], $client->complete([['role' => 'user', 'content' => 'x']], []));
        self::assertCount(1, $this->sent);
        $body = json_decode((string) $this->sent[0]['request']->getBody(), true);
        self::assertSame('loaded-model', $body['model']);
        self::assertFalse($this->sent[0]['request']->hasHeader('Authorization'), 'no key configured, no header');
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->useModelServer();
        $this->sent = [];
    }

    /**
     * @param list<mixed> $responses
     */
    private function client(ModelCatalog $catalog, array $responses): LmStudioClient
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->sent));

        return new LmStudioClient(new Client(['handler' => $stack]), $catalog);
    }
}
