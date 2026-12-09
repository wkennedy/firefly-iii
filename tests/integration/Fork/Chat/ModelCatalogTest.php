<?php

/*
 * ModelCatalogTest.php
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
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Tests\integration\TestCase;

/**
 * FORK: the chat follows whichever model the LLM server has loaded (config fork.chat_model empty).
 *
 * @internal
 *
 * @coversNothing
 */
final class ModelCatalogTest extends TestCase
{
    use FakesModelServer;

    public function testACachedConnectionFailureIsRecheckedBeforeAQuestionFails(): void
    {
        $catalog = $this->catalog([new ConnectException('Connection refused', new Request('GET', 'x')), $this->models('b')]);
        self::assertFalse($catalog->status()['connected']);

        self::assertSame('b', $catalog->current());
    }

    public function testACachedEmptyListIsRecheckedBeforeAQuestionFails(): void
    {
        // A status poll landed while the server was between models; B is loaded moments later.
        $catalog = $this->catalog([$this->models(), $this->models('b')]);
        self::assertNull($catalog->status()['model']);

        self::assertSame('b', $catalog->current());
        self::assertSame('b', $catalog->status()['model'], 'the fresh answer replaced the cached one');
    }

    public function testAQuantSuffixedAliasOfALoadedModelIsNotASecondModel(): void
    {
        // Unsloth Studio lists the loaded model under its id and again as "<id>:<quant>".
        $listing = new Response(
            200,
            [],
            (string) json_encode([
                'object' => 'list',
                'data'   => [
                    ['id' => 'unsloth/Qwen4-35B-A3B-GGUF', 'object' => 'model', 'loaded' => true],
                    ['id' => 'unsloth/Qwen4-35B-A3B-GGUF:UD-Q5_K_XL', 'object' => 'model', 'loaded' => false],
                    ['id' => 'unsloth/Qwen4-35B-A3B-GGUF:UD-IQ4_XS', 'object' => 'model', 'loaded' => true]
                ]
            ])
        );

        self::assertSame(['unsloth/Qwen4-35B-A3B-GGUF'], $this->catalog([$listing])->status()['models']);
    }

    public function testARejectedKeySaysWhichSettingToCheck(): void
    {
        $refused = new Response(401, [], '{"error":{"message":"Not authenticated"}}');
        $status  = $this->catalog([$refused])->status();

        self::assertFalse($status['connected']);
        self::assertStringContainsString('FORK_CHAT_LLM_KEY', (string) $status['error']);
    }

    public function testAServerThatFlagsNothingLoadedHasNoModel(): void
    {
        $listing = new Response(
            200,
            [],
            (string) json_encode([
                'object' => 'list',
                'data'   => [
                    ['id' => 'cached-a', 'object' => 'model', 'loaded' => false],
                    ['id' => 'cached-b', 'object' => 'model', 'loaded' => false]
                ]
            ])
        );
        $status = $this->catalog([$listing])->status();

        self::assertTrue($status['connected']);
        self::assertSame([], $status['models']);
        self::assertNull($status['model']);
    }

    public function testChoosesARequestedModelOnlyFromTheLiveList(): void
    {
        $catalog = $this->catalog([$this->models('a', 'b')]);
        $catalog->choose('b');
        self::assertSame('b', $catalog->current());

        $catalog->forget();
        $fresh = $this->catalog([$this->models('a', 'b')]);
        $fresh->choose('evil');
        self::assertSame('a', $fresh->current());
        $fresh->choose(null);
        self::assertSame('a', $fresh->current());
    }

    public function testErrorsDoNotRevealTheServerAddress(): void
    {
        config(['fork.chat_llm_url' => 'http://user:secret@10.0.0.5:1234/v1']);
        $refused = new ConnectException(
            'cURL error 7: Failed to connect to 10.0.0.5 port 1234',
            new Request('GET', 'http://user:secret@10.0.0.5:1234/v1/models')
        );
        $status = $this->catalog([$refused])->status();

        self::assertFalse($status['connected']);
        self::assertStringNotContainsString('10.0.0.5', (string) $status['error']);
        self::assertStringNotContainsString('secret', (string) $status['error']);
    }

    public function testGarbageResponseIsOffline(): void
    {
        $status = $this->catalog([new Response(200, [], '<html>nope</html>')])->status();

        self::assertFalse($status['connected']);
        self::assertStringContainsString('unexpected', (string) $status['error']);
    }

    public function testNoModelLoadedThrows(): void
    {
        // Two empty answers: the cached one, and the recheck current() makes before giving up.
        $catalog = $this->catalog([$this->models(), $this->models()]);
        $status  = $catalog->status();
        self::assertTrue($status['connected']);
        self::assertNull($status['model']);

        $this->expectException(ChatException::class);
        $this->expectExceptionMessage('no model is loaded');
        $catalog->current();
    }

    public function testOfflineProviderIsReported(): void
    {
        $status = $this->catalog([new ConnectException('Connection refused', new Request('GET', 'x'))])->status();

        self::assertFalse($status['connected']);
        self::assertNull($status['model']);
        self::assertSame([], $status['models']);
        self::assertStringContainsString('cannot reach', (string) $status['error']);
    }

    public function testOnlyLoadedModelsCountWhenTheServerSaysWhichAreLoaded(): void
    {
        // Unsloth Studio lists its whole model cache and flags the one in memory.
        $listing = new Response(
            200,
            [],
            (string) json_encode([
                'object' => 'list',
                'data'   => [
                    ['id' => 'cached-a', 'object' => 'model', 'loaded' => false, 'status' => ['value' => 'unloaded']],
                    ['id' => 'in-memory', 'object' => 'model', 'loaded' => true, 'status' => ['value' => 'loaded']],
                    ['id' => 'cached-b', 'object' => 'model', 'status' => ['value' => 'unloaded']],
                    ['id' => 'also-in-memory', 'object' => 'model', 'status' => ['value' => 'loaded']]
                ]
            ])
        );
        $catalog = $this->catalog([$listing]);
        $catalog->choose('cached-a');

        self::assertSame(['in-memory', 'also-in-memory'], $catalog->status()['models']);
        self::assertSame('in-memory', $catalog->current(), 'an unloaded model is never sent, even when asked for');
    }

    public function testPinnedModelNotLoadedIsReported(): void
    {
        config(['fork.chat_model' => 'a']);
        $status = $this->catalog([$this->models('b')])->status();

        self::assertTrue($status['connected']);
        self::assertSame('a', $status['model']);
        self::assertFalse($status['model_loaded']);
        self::assertTrue($status['pinned']);
    }

    public function testPinWinsWithoutAskingTheProvider(): void
    {
        config(['fork.chat_model' => 'pinned-model']);

        self::assertSame('pinned-model', $this->catalog()->current());
    }

    public function testRequestedModelIgnoredWhenPinned(): void
    {
        config(['fork.chat_model' => 'pinned-model']);
        $catalog = $this->catalog();
        $catalog->choose('other');

        self::assertSame('pinned-model', $catalog->current());
    }

    public function testResultIsCachedAndForgettable(): void
    {
        $catalog = $this->catalog([$this->models('a'), $this->models('b')]);

        self::assertSame('a', $catalog->status()['model']);
        self::assertSame('a', $catalog->status()['model'], 'second call is served from the cache');
        $catalog->forget();
        self::assertSame('b', $catalog->status()['model']);
    }

    public function testSendsNoAuthorizationWithoutAKey(): void
    {
        $sent = [];
        $this->recordingCatalog([$this->models('a')], $sent)->status();

        self::assertFalse($sent[0]['request']->hasHeader('Authorization'));
    }

    public function testSendsTheApiKeyWhenOneIsSet(): void
    {
        config(['fork.chat_llm_key' => 'lm-key-123']);
        $sent = [];
        $this->recordingCatalog([$this->models('a')], $sent)->status();

        self::assertSame('Bearer lm-key-123', $sent[0]['request']->getHeaderLine('Authorization'));
    }

    public function testStatusReportsTheLoadedModel(): void
    {
        self::assertSame(
            ['connected' => true, 'models' => ['qwen3.8-27b'], 'model' => 'qwen3.8-27b', 'model_loaded' => true, 'pinned' => false, 'error' => null],
            $this->catalog([$this->models('qwen3.8-27b')])->status()
        );
    }

    public function testUnsetUrlIsReportedWithoutARequest(): void
    {
        config(['fork.chat_llm_url' => '']);
        $status = $this->catalog()->status();

        self::assertFalse($status['connected']);
        self::assertStringContainsString('FORK_CHAT_LLM_URL', (string) $status['error']);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->useModelServer();
    }
}
