<?php

namespace App\Mcp\Tools\Concerns;

use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Support\Tr;

/** One voucher as Klok reads it: the same facts as the entry's page in the app. */
trait PresentsEntries
{
    /** @return list<string> */
    protected function entryRelations(): array
    {
        return ['lines.account:id,code,name,type,subtype', 'lines.costCenter:id,name', 'lines.animal:id,tag', 'party:id,name', 'creator:id,name', 'reversalOf:id,number', 'reversedBy:id,number'];
    }

    /** @return array<string, mixed> */
    protected function presentEntry(JournalEntry $entry): array
    {
        $entry->loadMissing($this->entryRelations());

        return array_filter([
            'id' => $entry->id,
            'number' => $entry->number,
            'date' => $entry->date->toDateString(),
            'type' => $entry->type,
            'type_label' => Tr::get(JournalEntry::TYPES[$entry->type] ?? $entry->type),
            'description' => $entry->description,
            'reference' => $entry->reference,
            'party' => $entry->party?->name,
            'amount' => round($entry->lines->sum('debit') / 100, 2),
            'entered_by' => $entry->creator->name,
            'entered_at' => $entry->created_at?->toDateTimeString(),
            'cancelled' => $entry->reversed_by_id !== null,
            'cancelled_by' => $entry->reversedBy?->number,
            'cancels' => $entry->reversalOf?->number,
            'lines' => $entry->lines->map(fn (JournalLine $line) => array_filter([
                'line_id' => $line->id,
                'account_id' => $line->account_id,
                'account' => $line->account->code.' · '.$line->account->name,
                'account_type' => $line->account->type,
                'cost_center_id' => $line->cost_center_id,
                'cost_center' => $line->costCenter?->name,
                'animal' => $line->animal?->tag,
                'debit' => $line->debit > 0 ? round($line->debit / 100, 2) : null,
                'credit' => $line->credit > 0 ? round($line->credit / 100, 2) : null,
                'memo' => $line->memo,
            ], fn ($v) => $v !== null))->values()->all(),
            'link' => route('entries.show', $entry->id),
        ], fn ($v) => $v !== null);
    }
}
