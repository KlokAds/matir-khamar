<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\PresentsEntries;
use App\Models\CostCenter;
use App\Models\JournalEntry;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description(<<<'TXT'
The farm's vouchers (খাতা), newest first, with every line (account, category, amount, memo) and who entered each. Filter by days, category (a project includes its categories), type, party, or text found in the description, number, reference or a line's memo. Check here before adding an entry the owner may have entered already, and to find the entry to correct. Cancelled entries show "cancelled" and the reversal that cancelled them; leave both out of totals.
TXT)]
class ListEntries extends KlokTool
{
    use PresentsEntries;

    protected string $name = 'list_entries';

    protected function fields(JsonSchema $schema): array
    {
        return [
            'from' => $schema->string()->format('date')->description('First day (YYYY-MM-DD).'),
            'to' => $schema->string()->format('date')->description('Last day (YYYY-MM-DD).'),
            'cost_center_id' => $schema->integer()->min(1)->description('Only entries with a line in this category or any category under it (list_cost_centers).'),
            'type' => $schema->string()->enum(array_keys(JournalEntry::TYPES))->description('Only this kind of entry, e.g. expense, income, stock_purchase, stock_issue, reversal.'),
            'party_id' => $schema->integer()->min(1)->description('Only entries with this party.'),
            'q' => $schema->string()->max(100)->description('Text in the description, voucher number (MK-2026-00012), reference or a line memo.'),
            'account_id' => $schema->integer()->min(1)->description('Only entries with a line on this account, e.g. a money place (cash, bank, bKash) when matching a statement or a cash count.'),
            'amount' => $schema->number()->min(0.01)->description('Only entries for this amount in taka (any line), to find one payment.'),
            ...$this->pageFields($schema),
        ];
    }

    protected function run(Request $request, User $owner): array
    {
        $filters = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'cost_center_id' => ['nullable', 'integer', 'exists:cost_centers,id'],
            'type' => ['nullable', Rule::in(array_keys(JournalEntry::TYPES))],
            'party_id' => ['nullable', 'integer', 'exists:parties,id'],
            'q' => ['nullable', 'string', 'max:100'],
            'account_id' => ['nullable', 'integer', 'exists:accounts,id'],
            'amount' => ['nullable', 'numeric', 'min:0.01', 'max:999999999'],
        ]);
        [$page, $limit] = $this->paging($request);

        $query = JournalEntry::query()
            ->with($this->entryRelations())
            ->when($filters['type'] ?? null, fn ($query, $type) => $query->where('type', $type))
            ->when($filters['from'] ?? null, fn ($query, $from) => $query->whereDate('date', '>=', $from))
            ->when($filters['to'] ?? null, fn ($query, $to) => $query->whereDate('date', '<=', $to))
            ->when($filters['party_id'] ?? null, fn ($query, $party) => $query->where('party_id', $party))
            ->when($filters['q'] ?? null, fn ($query, $q) => $query->where(fn ($inner) => $inner
                ->where('description', 'like', "%{$q}%")
                ->orWhere('number', 'like', "%{$q}%")
                ->orWhere('reference', 'like', "%{$q}%")
                ->orWhereHas('lines', fn ($lines) => $lines->where('memo', 'like', "%{$q}%"))))
            ->when($filters['account_id'] ?? null, fn ($query, $account) => $query->whereHas('lines', fn ($lines) => $lines->where('account_id', $account)))
            ->when($filters['amount'] ?? null, function ($query, $amount) {
                $poisha = (int) round(((float) $amount) * 100);
                $query->whereHas('lines', fn ($lines) => $lines->where('debit', $poisha)->orWhere('credit', $poisha));
            })
            ->when($filters['cost_center_id'] ?? null, function ($query, $centerId) {
                $ids = CostCenter::query()->findOrFail((int) $centerId)->descendantIds();
                $query->whereHas('lines', fn ($lines) => $lines->whereIn('cost_center_id', $ids));
            });

        $total = (clone $query)->count();
        $entries = $query->orderByDesc('date')->orderByDesc('id')->forPage($page, $limit)->get();

        return array_filter([
            'total' => $total,
            'page' => $page,
            'next_page' => $page * $limit < $total ? $page + 1 : null,
            'entries' => $entries->map(fn (JournalEntry $entry) => $this->presentEntry($entry))->all(),
            'link' => route('entries.index', array_filter(['from' => $filters['from'] ?? null, 'to' => $filters['to'] ?? null, 'center' => $filters['cost_center_id'] ?? null, 'type' => $filters['type'] ?? null, 'party' => $filters['party_id'] ?? null, 'q' => $filters['q'] ?? null])),
        ], fn ($v) => $v !== null);
    }
}
