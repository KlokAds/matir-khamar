<?php

namespace App\Mcp\Tools;

use App\Models\Account;
use App\Models\JournalLine;
use App\Models\User;
use App\Support\Lookups;
use App\Support\Tr;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description(<<<'TXT'
Accounts ("খাত") the entry forms offer: expense heads (feed, labour, medicine, electricity ...), income heads (milk sale, grass sale ...) and money places (cash in hand, bank, bKash/Nagad wallet, money kept with a person) with their balance now. Use these ids in add_entry (account_id on each line, money_account_id) and correct_entry. Accounts the app posts to by itself (animal cost, internal transfers) are not offered, as in the app.
TXT)]
class ListAccounts extends KlokTool
{
    protected string $name = 'list_accounts';

    protected function fields(JsonSchema $schema): array
    {
        return [
            'kind' => $schema->string()->enum(['all', 'expense', 'income', 'money'])->default('all')->description('Which accounts: expense heads, income heads, money places, or all three.'),
        ];
    }

    protected function run(Request $request, User $owner): array
    {
        $kind = $request->validate(['kind' => ['nullable', 'in:all,expense,income,money']])['kind'] ?? 'all';
        $row = fn (Account $account) => ['id' => $account->id, 'code' => $account->code, 'name' => $account->name];

        $money = null;

        if (in_array($kind, ['all', 'money'], true)) {
            // A money place's balance is money in minus money out, worked out exactly as the money
            // page (/money) and period_summary do, so Momo never tells a different figure.
            $places = array_values(Lookups::moneyAccounts());
            $nets = JournalLine::query()->toBase()
                ->whereIn('account_id', array_map(fn (Account $account) => $account->id, $places))
                ->groupBy('account_id')
                ->selectRaw('account_id, SUM(debit) - SUM(credit) as net')
                ->pluck('net', 'account_id');

            $money = array_map(fn (Account $account) => [
                ...$row($account),
                'place' => Tr::get(Account::MONEY_PLACES[$account->subtype] ?? (string) $account->subtype),
                'balance' => $this->taka((int) ($nets[$account->id] ?? 0)),
            ], $places);
        }

        return array_filter([
            'expense' => in_array($kind, ['all', 'expense'], true) ? array_map($row, array_values(Lookups::accounts('expense'))) : null,
            'income' => in_array($kind, ['all', 'income'], true) ? array_map($row, array_values(Lookups::accounts('income'))) : null,
            'money' => $money,
        ], fn ($v) => $v !== null);
    }
}
