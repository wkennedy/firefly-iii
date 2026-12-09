<?php

/*
 * ForkServiceProvider.php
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

namespace FireflyIII\Providers;

use FireflyIII\Factory\AccountFactory as UpstreamAccountFactory;
use FireflyIII\Factory\TransactionJournalFactory as UpstreamTransactionJournalFactory;
use FireflyIII\Fork\Chat\ChatCompletionClient;
use FireflyIII\Fork\Chat\LmStudioClient;
use FireflyIII\Fork\Chat\ModelCatalog;
use FireflyIII\Fork\Chat\ProposalStore;
use FireflyIII\Fork\Config\LiabilityTransfers;
use FireflyIII\Fork\Console\Commands\AutoBudgetCatchUp;
use FireflyIII\Fork\Console\Commands\BudgetsApplyDefaults;
use FireflyIII\Fork\Console\Commands\BudgetsSuggest;
use FireflyIII\Fork\Console\Commands\ExternalIdsBackfill;
use FireflyIII\Fork\Console\Commands\PairTransfers;
use FireflyIII\Fork\Console\Commands\PayeesMerge;
use FireflyIII\Fork\Console\Commands\PayeesPruneEmpty;
use FireflyIII\Fork\Console\Commands\PurgeDeletedTransactions;
use FireflyIII\Fork\Console\Commands\SeedDevData;
use FireflyIII\Fork\Dedup\ExternalIdObserver;
use FireflyIII\Fork\Factory\AccountFactory;
use FireflyIII\Fork\Factory\TransactionJournalFactory;
use FireflyIII\Fork\Services\JournalUpdateService;
use FireflyIII\Fork\Support\Steam;
use FireflyIII\Fork\TransactionRules\Actions\ConvertToLiabilityTransfer;
use FireflyIII\Models\TransactionJournalMeta;
use FireflyIII\Services\Internal\Update\JournalUpdateService as UpstreamJournalUpdateService;
use GuzzleHttp\Client as GuzzleClient;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Override;

/**
 * FORK: the one place fork behaviour is wired in. Registered last in
 * bootstrap/providers.php so its bindings win over upstream's.
 */
final class ForkServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Fork API under /api/v1/fork/* — same middleware as upstream's API group (routes/fork.php).
        Route::middleware('api')
            ->prefix('api/v1/fork')
            ->group(function (): void {
                $this->loadRoutesFrom(base_path('routes/fork.php'));
            });

        // Fork web routes under /fork/* — session-authenticated, for the logged-in UI itself
        // (routes/fork-web.php). The chat widget posts here; it cannot use the API, which is
        // Passport-only.
        Route::middleware(['web', 'user-full-auth'])
            ->prefix('fork')
            ->group(function (): void {
                $this->loadRoutesFrom(base_path('routes/fork-web.php'));
            });

        TransactionJournalMeta::observe(ExternalIdObserver::class);

        // Registered unconditionally, not only runningInConsole(): PayeeAliasController::merge and
        // BudgetSuggestionController reach these through Artisan::call() during an HTTP request, and
        // under the console-only guard that failed with 'the command does not exist'. Laravel
        // resolves commands lazily, so registering them always costs nothing.
        $this->commands([
            AutoBudgetCatchUp::class,
            BudgetsApplyDefaults::class,
            BudgetsSuggest::class,
            ExternalIdsBackfill::class,
            PairTransfers::class,
            PayeesMerge::class,
            PayeesPruneEmpty::class,
            PurgeDeletedTransactions::class,
            SeedDevData::class
        ]);
    }

    #[Override]
    public function register(): void
    {
        // Steam with the floatalize() fix (see FireflyIII\Fork\Support\Steam).
        $this->app->bind('steam', static fn(): Steam => new Steam());
        // Journal creation wrapped in a DB transaction so external_id reservations are atomic
        // (config fork.external_id_dedup; see FireflyIII\Fork\Dedup\ExternalIdRegistry).
        $this->app->bind(UpstreamTransactionJournalFactory::class, TransactionJournalFactory::class);
        // Payee aliases applied before an expense/revenue account is created (config fork.payee_aliases).
        $this->app->bind(UpstreamAccountFactory::class, AccountFactory::class);
        // Category corrections become learned rules (config fork.learned_rules).
        $this->app->bind(UpstreamJournalUpdateService::class, JournalUpdateService::class);

        // One proposal store per request: the write tool puts a proposal in it and the controller
        // reads the same instance back to send the confirmation card to the browser.
        $this->app->scoped(ProposalStore::class);

        // Chat assistant: the completions client is bound behind an interface so the agent can be
        // tested against a replaying fake instead of a running model (config fork.chat).
        // Which model the chat uses: the one the LLM server has loaded unless fork.chat_model pins one.
        // Scoped, because it carries the model a request asked for.
        $this->app->scoped(ModelCatalog::class, static fn(): ModelCatalog => new ModelCatalog(new GuzzleClient()));
        $this->app->bind(
            ChatCompletionClient::class,
            static fn(Application $app): LmStudioClient => new LmStudioClient(new GuzzleClient(), $app->make(ModelCatalog::class))
        );

        // Rule action `convert_liability_transfer` is always registered (so existing rules keep
        // validating); it refuses to act unless the flag below is on.
        config()->set('firefly.rule-actions.convert_liability_transfer', ConvertToLiabilityTransfer::class);
        config()->set(
            'firefly.context-rule-actions',
            array_values(array_unique(array_merge((array) config('firefly.context-rule-actions'), ['convert_liability_transfer'])))
        );

        // Asset → liability transfers (config fork.liability_transfers; see Fork\Config\LiabilityTransfers).
        if (LiabilityTransfers::enabled()) {
            LiabilityTransfers::apply();
        }
    }
}
