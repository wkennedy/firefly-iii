<?php

/*
 * ModelCatalog.php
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

namespace FireflyIII\Fork\Chat;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * FORK: which model the chat talks to. The LLM server holds one model at a time and will not load
 * another on request, so a hard-coded name goes stale on every swap. Unless config fork.chat_model
 * pins a name, this asks the server ({url}/models) what it has loaded and uses that. The answer is
 * cached for fork.chat_status_ttl seconds — failures too, so an offline server is not hammered by
 * every open chat panel. Bound scoped: choose() holds one request's wish.
 */
final class ModelCatalog
{
    private const int LOOKUP_TIMEOUT = 3;

    private null|string $requested = null;

    public function __construct(
        private readonly Client $client
    ) {}

    /**
     * The Authorization header for the model server, when FORK_CHAT_LLM_KEY is set (LM Studio's
     * "require authentication" API tokens, or any OpenAI-compatible server's key). Shared with
     * LmStudioClient so the model list and the completions authenticate the same way.
     *
     * @return array<string, string>
     */
    public function authorization(): array
    {
        $key = trim((string) config('fork.chat_llm_key'));

        return '' === $key ? [] : ['Authorization' => sprintf('Bearer %s', $key)];
    }

    public function choose(null|string $requested): void
    {
        $this->requested = $requested;
    }

    /**
     * The model for this request: the pin, else the requested one if the server lists it, else the
     * first one the server lists.
     *
     * @throws ChatException
     */
    public function current(): string
    {
        $pin = $this->pin();
        if (null !== $pin) {
            return $pin;
        }
        $lookup = $this->lookup();
        if ([] === $lookup['models']) {
            // A cached "nothing loaded" or "unreachable" may be a status poll that landed mid-swap or
            // in a blip. Status dots can live with that for a TTL; a question should not fail on it.
            $this->forget();
            $lookup = $this->lookup();
        }
        if (null !== $this->requested && in_array($this->requested, $lookup['models'], true)) {
            return $this->requested;
        }
        if ([] !== $lookup['models']) {
            return $lookup['models'][0];
        }

        throw new ChatException(sprintf('no model is loaded on the language-model server%s', null === $lookup['error'] ? '' : ': ' . $lookup['error']));
    }

    public function forget(): void
    {
        Cache::forget($this->cacheKey());
    }

    /**
     * @return array{connected: bool, models: list<string>, model: string|null, model_loaded: bool, pinned: bool, error: string|null}
     */
    public function status(): array
    {
        $lookup = $this->lookup();
        $pin    = $this->pin();
        $model  = $pin ?? $lookup['models'][0] ?? null;

        return [
            'connected'    => null === $lookup['error'],
            'models'       => $lookup['models'],
            'model'        => $model,
            'model_loaded' => null !== $model && in_array($model, $lookup['models'], true),
            'pinned'       => null !== $pin,
            'error'        => $lookup['error']
        ];
    }

    private function cacheKey(): string
    {
        return 'fork.chat.models.' . sha1($this->url());
    }

    /**
     * @return array{models: list<string>, error: string|null}
     */
    private function fetch(): array
    {
        $url = $this->url();
        if ('' === $url) {
            return ['models' => [], 'error' => 'FORK_CHAT_LLM_URL is not set'];
        }

        try {
            $response = $this->client->get(sprintf('%s/models', $url), [
                'timeout'         => self::LOOKUP_TIMEOUT,
                'connect_timeout' => self::LOOKUP_TIMEOUT,
                'headers'         => ['Accept' => 'application/json'] + $this->authorization()
            ]);
        } catch (ConnectException $e) {
            // The error goes to every logged-in user's status dot, so it names no host, port or
            // credentials; the full message is in the log for whoever runs the server.
            Log::warning(sprintf('fork.chat: model list unavailable: %s', $e->getMessage()));

            return ['models' => [], 'error' => 'cannot reach the model server'];
        } catch (GuzzleException $e) {
            Log::warning(sprintf('fork.chat: model list unavailable: %s', $e->getMessage()));
            $code = $e instanceof RequestException ? $e->getResponse()?->getStatusCode() : null;

            if (401 === $code || 403 === $code) {
                return ['models' => [], 'error' => sprintf('model server refused the request (HTTP %d): check FORK_CHAT_LLM_KEY', $code)];
            }

            return ['models' => [], 'error' => null === $code ? 'model server returned an error' : sprintf('model server returned HTTP %d', $code)];
        }

        $json = json_decode((string) $response->getBody(), true);
        if (!is_array($json) || !is_array($json['data'] ?? null)) {
            return ['models' => [], 'error' => 'model server gave an unexpected response to /models'];
        }
        $models = [];
        $loaded = [];
        $flags  = false;
        foreach ($json['data'] as $entry) {
            if (!is_array($entry) || !is_string($entry['id'] ?? null) || '' === $entry['id']) {
                continue;
            }
            $models[] = $entry['id'];
            $state    = $this->loadState($entry);
            $flags    = $flags || null !== $state;
            if (true === $state) {
                $loaded[] = $entry['id'];
            }
        }

        // Servers that list their whole cache (Unsloth Studio, LM Studio with JIT loading) flag what is
        // in memory; only those count. A plain OpenAI-style list flags nothing and lists what it serves.
        $listed = $flags ? $loaded : $models;

        // "<id>:<quant>" is Unsloth Studio's second name for a model it also lists as "<id>": the
        // same weights, so it is not offered as a second choice.
        $listed = array_values(array_filter(
            $listed,
            static fn(string $id): bool => !str_contains($id, ':') || !in_array(substr($id, 0, (int) strrpos($id, ':')), $listed, true)
        ));

        return ['models' => $listed, 'error' => null];
    }

    /**
     * Whether a /models entry says it is loaded: `loaded: true|false` or `status.value` (Unsloth
     * Studio), or `state: "loaded"` (LM Studio). Null when the entry does not say.
     *
     * @param array<mixed> $entry
     */
    private function loadState(array $entry): null|bool
    {
        if (is_bool($entry['loaded'] ?? null)) {
            return $entry['loaded'];
        }
        $state = $entry['status']['value'] ?? $entry['state'] ?? null;

        return is_string($state) ? 'loaded' === $state : null;
    }

    /**
     * @return array{models: list<string>, error: string|null}
     */
    private function lookup(): array
    {
        /** @var array{models: list<string>, error: string|null} */
        return Cache::remember($this->cacheKey(), (int) config('fork.chat_status_ttl'), fn(): array => $this->fetch());
    }

    private function pin(): null|string
    {
        $pin = trim((string) config('fork.chat_model'));

        return '' === $pin ? null : $pin;
    }

    private function url(): string
    {
        return rtrim((string) config('fork.chat_llm_url'), '/');
    }
}
