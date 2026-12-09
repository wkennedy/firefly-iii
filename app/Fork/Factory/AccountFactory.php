<?php

/*
 * AccountFactory.php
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

namespace FireflyIII\Fork\Factory;

use FireflyIII\Factory\AccountFactory as UpstreamFactory;
use FireflyIII\Fork\Payees\PayeeAliaser;
use FireflyIII\Models\Account;
use FireflyIII\Models\AccountType;
use FireflyIII\User;
use Override;

/**
 * FORK: bound in place of the upstream factory. Every path that turns a payee string into an
 * expense/revenue account ends here (the journal factory via AccountRepository::store(), rule
 * actions via findOrCreate()), so applying the alias here means the fragment account is never
 * created — the canonical one is found or created instead.
 */
final class AccountFactory extends UpstreamFactory
{
    private null|User $forkUser = null;

    #[Override]
    public function create(array $data): Account
    {
        if (null !== $this->forkUser && PayeeAliaser::enabled()) {
            $type = $this->accountTypeOf($data);
            if (null !== $type && array_key_exists('name', $data)) {
                $data['name'] = app(PayeeAliaser::class)->resolve((int) $this->forkUser->user_group_id, $type, (string) $data['name']);
            }
        }

        return parent::create($data);
    }

    #[Override]
    public function findOrCreate(string $accountName, string $accountType): Account
    {
        if (null !== $this->forkUser && PayeeAliaser::enabled()) {
            $accountName = app(PayeeAliaser::class)->resolve((int) $this->forkUser->user_group_id, $accountType, $accountName);
        }

        return parent::findOrCreate($accountName, $accountType);
    }

    #[Override]
    public function setUser(User $user): void
    {
        parent::setUser($user);
        $this->forkUser = $user;
    }

    /**
     * The account type name create() will use, resolved the way upstream's (now private)
     * getAccountType() does: by id, by type name, or by identifier ("expense" → Expense account).
     * Null when nothing matches; parent::create() then raises upstream's own error.
     *
     * @param array<string, mixed> $data
     */
    private function accountTypeOf(array $data): null|string
    {
        $id   = (int) ($data['account_type_id'] ?? 0);
        $name = $data['account_type_name'] ?? null;
        $type = null;
        if ($id > 0) {
            $type = AccountType::find($id);
        }
        if (is_string($name)) {
            $types = (array) (config(sprintf('firefly.accountTypeByIdentifier.%s', $name)) ?? []);
            $type =
                AccountType::query()->where('type', $name)->first()
                ?? AccountType::query()->whereIn('type', [] === $types ? [$name] : $types)->first()
                ?? $type;
        }

        return $type instanceof AccountType ? $type->type : null;
    }
}
