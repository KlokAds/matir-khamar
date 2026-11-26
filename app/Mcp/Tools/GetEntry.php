<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\PresentsEntries;
use App\Models\JournalEntry;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description(<<<'TXT'
One voucher in full: every line with its line_id, the stock it moved (kg), attached vouchers, and whether it can be corrected with correct_entry (only expense and income entries that are not cancelled).
TXT)]
class GetEntry extends KlokTool
{
    use PresentsEntries;

    protected string $name = 'get_entry';

    protected function fields(JsonSchema $schema): array
    {
        return [
            'entry_id' => $schema->integer()->min(1)->description('The entry id (from list_entries).'),
            'number' => $schema->string()->max(30)->description('Or the voucher number, e.g. MK-2026-00012.'),
        ];
    }

    protected function run(Request $request, User $owner): array
    {
        $data = $request->validate([
            'entry_id' => ['nullable', 'integer', 'required_without:number'],
            'number' => ['nullable', 'string', 'max:30'],
        ]);

        $entry = JournalEntry::query()
            ->when($data['entry_id'] ?? null, fn ($query, $id) => $query->whereKey($id), fn ($query) => $query->where('number', $data['number']))
            ->withCount('attachments')
            ->first();

        if ($entry === null) {
            throw new KlokToolError('No such entry. Look it up with list_entries.');
        }

        $stock = StockMovement::query()->with(['item:id,name,unit', 'costCenter:id,name'])->where('journal_entry_id', $entry->id)->get();

        return [
            ...$this->presentEntry($entry),
            'stock' => $stock->map(fn (StockMovement $move) => array_filter([
                'item' => $move->item->name,
                'direction' => $move->direction,
                'qty' => $move->qty,
                'unit' => $move->item->unit,
                'value' => $this->taka($move->value),
                'cost_center' => $move->costCenter?->name,
            ], fn ($v) => $v !== null))->all(),
            'attachments' => $entry->attachments_count,
            'can_correct' => in_array($entry->type, ['expense', 'income'], true) && $entry->reversed_by_id === null,
        ];
    }
}
