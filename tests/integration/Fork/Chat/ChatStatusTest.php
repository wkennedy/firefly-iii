<?php

/*
 * ChatStatusTest.php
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

use FireflyIII\Fork\Chat\ChatCompletionClient;
use FireflyIII\Fork\Chat\ModelCatalog;
use Tests\integration\TestCase;

/**
 * FORK: the chat header's status dot (GET /fork/chat/status) and the model a question asks for.
 *
 * @internal
 *
 * @coversNothing
 */
final class ChatStatusTest extends TestCase
{
    use FakesModelServer;

    private ModelCatalog $catalog;
    private FakeCompletionClient $model;

    public function testOverlongModelNameIsRejected(): void
    {
        $this->signIn();

        $this->postJson(route('fork.chat.send'), ['message' => 'hi', 'model' => str_repeat('x', 201)])->assertUnprocessable();
    }

    public function testSendPassesTheRequestedModelToTheCatalog(): void
    {
        $this->signIn();
        $this->model->willSay('ok');

        $this->postJson(route('fork.chat.send'), ['message' => 'hi', 'model' => 'b'])->assertOk();
        self::assertSame('b', $this->catalog->current());
    }

    public function testStatusIs404WhenChatIsOff(): void
    {
        $this->signIn();
        config(['fork.chat' => false]);

        $this->getJson(route('fork.chat.status'))->assertNotFound();
    }

    public function testStatusReportsTheProvider(): void
    {
        $this->signIn();

        $this
            ->getJson(route('fork.chat.status'))
            ->assertOk()
            ->assertJsonPath('data.connected', true)
            ->assertJsonPath('data.model', 'a')
            ->assertJsonPath('data.models', ['a', 'b']);
    }

    public function testStatusRequiresLogin(): void
    {
        $this->get(route('fork.chat.status'))->assertRedirect();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpForkTestSupport();
        $this->useModelServer();
        config(['fork.chat' => true]);
        $this->catalog = $this->catalog([$this->models('a', 'b')]);
        $this->app->instance(ModelCatalog::class, $this->catalog);
        $this->model = new FakeCompletionClient();
        $this->app->instance(ChatCompletionClient::class, $this->model);
    }

    private function signIn(): void
    {
        $this->actingAs($this->createAuthenticatedUser());
    }
}
