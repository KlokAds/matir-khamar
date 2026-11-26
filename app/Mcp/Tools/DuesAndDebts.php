<?php

namespace App\Mcp\Tools;

use App\Models\Debt;
use App\Models\User;
use App\Services\DebtBook;
use App\Services\DuesBook;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description(<<<'TXT'
Who owes the farm and whom the farm owes, as of today. "receivable": credit sales not yet collected (পাওনা), party by party with the age of the oldest unpaid sale. "payable": credit purchases not yet paid (দেনা). "debts": money lent out to be returned (direction out) and loans taken to pay back (direction in), with the balance left and the next instalment.
TXT)]
class DuesAndDebts extends KlokTool
{
    protected string $name = 'dues_and_debts';

    protected function fields(JsonSchema $schema): array
    {
        return [
            'include_closed' => $schema->boolean()->default(false)->description('Also list debts already paid off.'),
        ];
    }

    protected function run(Request $request, User $owner): array
    {
        $closed = (bool) ($request->validate(['include_closed' => ['nullable', 'boolean']])['include_closed'] ?? false);
        $book = app(DuesBook::class)->book();
        $debtBook = app(DebtBook::class);
        $due = fn (array $row) => array_filter([
            'party_id' => $row['party_id'],
            'name' => $row['name'],
            'phone' => $row['phone'],
            'balance' => $this->taka($row['balance']),
            'oldest_unpaid_on' => $row['oldest_on'],
            'age_days' => $row['age_days'],
            'last_paid_on' => $row['last_paid_on'],
        ], fn ($v) => $v !== null);

        $cards = Debt::query()
            ->when(! $closed, fn ($query) => $query->whereNull('closed_on'))
            ->orderBy('started_on')
            ->get()
            ->map(fn (Debt $debt) => $debtBook->card($debt));
        $debts = $cards->map(fn (array $card) => array_filter([
            'id' => $card['id'],
            'direction' => $card['direction'],
            'person' => $card['person_name'],
            'purpose' => $card['purpose'],
            'started_on' => $card['started_on'],
            'due_on' => $card['due_on'],
            'closed_on' => $card['closed_on'],
            'balance' => $this->taka($card['balance']),
            'next_due_on' => $card['next_due_on'],
            'next_amount' => $card['next_amount'] !== null ? $this->taka($card['next_amount']) : null,
        ], fn ($v) => $v !== null))
            ->values();

        return [
            'receivable' => array_map($due, $book['receivables']),
            'receivable_total' => $this->taka($book['total_receivable']),
            'payable' => array_map($due, $book['payables']),
            'payable_total' => $this->taka($book['total_payable']),
            'debts' => $debts->all(),
            'lent_out_total' => $this->taka((int) $cards->where('direction', 'out')->sum('balance')),
            'borrowed_total' => $this->taka((int) $cards->where('direction', 'in')->sum('balance')),
            'links' => ['dues' => route('cash.index', ['tab' => 'dues']), 'debts' => route('debts.index')],
        ];
    }
}
