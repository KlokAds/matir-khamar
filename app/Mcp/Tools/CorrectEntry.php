<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\PresentsEntries;
use App\Models\Account;
use App\Models\Attachment;
use App\Models\CostCenter;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\User;
use App\Services\AccountCodes;
use App\Services\Ledger;
use App\Services\SplitEntry;
use App\Support\Lookups;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;

/**
 * Posted vouchers are never edited or deleted in this app: a mistake is cancelled by a
 * reversal and booked again. This does both in one step, the way the owner would by hand
 * (Cancel on the entry's page, then the same form again with the fix), so the books keep the
 * wrong entry, its reversal and the right one, each with who made it.
 */
#[Description(<<<'TXT'
Correct an expense or income entry: its account (খাত), its category (cost center), a line's amount or memo, the description, or its day (new_date, when the memo's date is not the booked one). As in the app, a booked voucher is never edited or deleted: the old one is cancelled by a reversal (উল্টো এন্ট্রি) and a corrected copy is booked, both by Klok and both dated the original day unless date is given (a locked month refuses this). Everything else (date, money place or credit party, reference, other lines, attached vouchers) is carried over. With more than one account line, say which one with line_id (get_entry). reason is required and is kept on the reversal. Only expense and income entries that are not cancelled can be corrected; stock, animal and other entries are corrected in the app.
TXT)]
class CorrectEntry extends KlokTool
{
    use PresentsEntries;

    protected string $name = 'correct_entry';

    protected array $abilities = ['post-entries', 'reverse-entries'];

    protected bool $writes = true;

    protected function fields(JsonSchema $schema): array
    {
        return [
            'entry_id' => $schema->integer()->min(1)->required()->description('The entry to correct (list_entries / get_entry).'),
            'line_id' => $schema->integer()->min(1)->description('The line to change, when the entry has more than one account line.'),
            'account_id' => $schema->integer()->min(1)->description('New account (খাত) for the line (list_accounts, same kind: expense or income).'),
            'cost_center_id' => $schema->integer()->min(1)->description('New category for the line (list_cost_centers).'),
            'amount' => $schema->number()->min(0.01)->description('New amount for the line, in taka. The money side follows.'),
            'memo' => $schema->string()->max(255)->description('New memo for the line (empty string clears it).'),
            'description' => $schema->string()->max(255)->description('New description for the voucher.'),
            'reason' => $schema->string()->min(3)->max(200)->required()->description('Why it is corrected, in a few words (kept on the reversal).'),
            'date' => $schema->string()->format('date')->description('Day for the reversal and the corrected copy. Default: the original entry\'s day.'),
            'new_date' => $schema->string()->format('date')->description('The right day for the voucher (YYYY-MM-DD), when it was booked on the wrong one: the corrected copy is booked on new_date, the reversal stays on the old day.'),
        ];
    }

    protected function run(Request $request, User $owner): array
    {
        $data = $request->validate([
            'entry_id' => ['required', 'integer'],
            'line_id' => ['nullable', 'integer'],
            'account_id' => ['nullable', 'integer'],
            'cost_center_id' => ['nullable', 'integer'],
            'amount' => ['nullable', 'numeric', 'min:0.01', 'max:999999999'],
            'memo' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:255'],
            'reason' => ['required', 'string', 'min:3', 'max:200'],
            'date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'new_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
        ]);

        $entry = JournalEntry::query()->with('lines.account')->find((int) $data['entry_id']);

        if ($entry === null) {
            throw new KlokToolError('No such entry. Look it up with list_entries.');
        }

        $type = $entry->type;

        if (! in_array($type, ['expense', 'income'], true)) {
            throw new KlokToolError("{$entry->number} is a \"{$type}\" entry; only expense and income entries are corrected here. Correct it in the app: ".route('entries.show', $entry->id));
        }

        if ($entry->reversed_by_id !== null) {
            throw new KlokToolError("{$entry->number} is already cancelled; nothing to correct.");
        }

        $accountLines = $entry->lines->filter(fn (JournalLine $line) => $line->account->type === $type)->values();
        $counterLines = $entry->lines->reject(fn (JournalLine $line) => $line->account->type === $type)->values();
        $counter = $counterLines->first();

        if ($accountLines->isEmpty() || $counterLines->count() !== 1 || $counter === null) {
            throw new KlokToolError("{$entry->number} was not made by the {$type} form, so it is corrected in the app: ".route('entries.show', $entry->id));
        }

        $lineChange = array_filter(array_intersect_key($data, array_flip(['account_id', 'cost_center_id', 'amount'])), fn ($v) => $v !== null) + (array_key_exists('memo', $request->all()) ? ['memo' => $data['memo'] ?? ''] : []);
        $newDescription = isset($data['description']) && $data['description'] !== $entry->description ? $data['description'] : null;

        $newDate = isset($data['new_date']) && $data['new_date'] !== $entry->date->toDateString() ? $data['new_date'] : null;

        if ($lineChange === [] && $newDescription === null && $newDate === null) {
            throw new KlokToolError('Nothing to change: give account_id, cost_center_id, amount, memo, description or new_date.');
        }

        $target = null;

        if ($lineChange !== []) {
            if (isset($data['line_id'])) {
                $target = $accountLines->firstWhere('id', (int) $data['line_id']);

                if ($target === null) {
                    throw new KlokToolError("Line {$data['line_id']} is not one of {$entry->number}'s {$type} lines. See get_entry.");
                }
            } elseif ($accountLines->count() === 1) {
                $target = $accountLines->first();
            } else {
                throw new KlokToolError("{$entry->number} has {$accountLines->count()} {$type} lines; say which one with line_id (get_entry).");
            }
        }

        $changes = [];
        $lines = $accountLines->map(function (JournalLine $line) use ($target, $lineChange, &$changes) {
            $row = [
                'account_id' => $line->account_id,
                'cost_center_id' => (int) $line->cost_center_id,
                'amount' => round(($line->debit + $line->credit) / 100, 2),
                'memo' => $line->memo,
                'animal_id' => $line->animal_id,
                'budget_head_id' => $line->budget_head_id,
            ];

            if ($target !== null && $line->id === $target->id) {
                foreach ($lineChange as $field => $value) {
                    $value = match ($field) {
                        'amount' => round((float) $value, 2),
                        'memo' => $value === '' ? null : (string) $value,
                        default => (int) $value,
                    };

                    if ($row[$field] !== $value) {
                        $changes[] = ['line_id' => $line->id, 'field' => $field, 'from' => $this->label($field, $row[$field]), 'to' => $this->label($field, $value)];
                        $row[$field] = $value;
                    }
                }
            }

            return array_filter($row, fn ($v) => $v !== null);
        })->all();

        if ($newDescription !== null) {
            $changes[] = ['field' => 'description', 'from' => $entry->description, 'to' => $newDescription];
        }

        if ($newDate !== null) {
            $changes[] = ['field' => 'date', 'from' => $entry->date->toDateString(), 'to' => $newDate];
        }

        if ($changes === []) {
            throw new KlokToolError('Nothing to change: the entry already says that.');
        }

        $moneySide = in_array($counter->account->subtype, Account::MONEY_SUBTYPES, true);

        if (! $moneySide && ! in_array($counter->account->code, [AccountCodes::PAYABLE, AccountCodes::RECEIVABLE], true)) {
            throw new KlokToolError("{$entry->number} was not made by the {$type} form, so it is corrected in the app: ".route('entries.show', $entry->id));
        }

        $form = [
            'settle' => $moneySide ? 'money' : 'credit',
            'money_account_id' => $moneySide ? $counter->account_id : null,
            'party_id' => $entry->party_id,
            'lines' => $lines,
        ];
        $form = Validator::make($form, SplitEntry::rules($type), SplitEntry::messages())->validate();

        if ($target !== null) {
            $this->assertOffered($type, $lineChange);
        }

        $date = $data['date'] ?? $entry->date->toDateString();

        [$reversal, $corrected] = DB::transaction(function () use ($entry, $type, $date, $newDate, $data, $form, $newDescription) {
            $reversal = app(Ledger::class)->reverse($entry, $date, 'সংশোধন (Klok): '.$data['reason']);
            $corrected = app(SplitEntry::class)->post($type, $newDate ?? $date, $newDescription ?? $entry->description, $form, [
                'party_id' => $entry->party_id,
                'reference' => $entry->reference,
            ]);

            // The vouchers belong to the corrected copy too (the files are shared, never copied or removed).
            foreach (Attachment::query()->where('journal_entry_id', $entry->id)->get() as $file) {
                $corrected->attachments()->create([
                    'path' => $file->path,
                    'original_name' => $file->original_name,
                    'mime' => $file->mime,
                    'size' => $file->size,
                    'uploaded_by' => $file->uploaded_by,
                ]);
            }

            return [$reversal, $corrected];
        });

        return [
            'corrected' => true,
            'changes' => $changes,
            'cancelled' => ['number' => $entry->number, 'link' => route('entries.show', $entry->id)],
            'reversal' => ['number' => $reversal->number, 'link' => route('entries.show', $reversal->id)],
            'entry' => $this->presentEntry($corrected->fresh() ?? $corrected),
            'next' => "{$entry->number} cancelled by {$reversal->number}; corrected copy is {$corrected->number}. Tell the owner and give the link.",
        ];
    }

    /**
     * @param  array<string, mixed>  $change
     *
     * @throws ValidationException
     */
    private function assertOffered(string $type, array $change): void
    {
        $errors = [];

        if (isset($change['account_id']) && ! in_array((int) $change['account_id'], array_map(fn ($a) => $a->id, Lookups::accounts($type)), true)) {
            $errors['account_id'] = "Account {$change['account_id']} is not one the {$type} form offers. Pick one from list_accounts kind={$type}.";
        }

        if (isset($change['cost_center_id']) && ! in_array((int) $change['cost_center_id'], CostCenter::runningIds(), true)) {
            $errors['cost_center_id'] = "Category {$change['cost_center_id']} is switched off (or a project above it is). Pick a usable one from list_cost_centers.";
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** A readable value for the change list: names for accounts and categories. */
    private function label(string $field, mixed $value): mixed
    {
        return match ($field) {
            'account_id' => ($a = Account::query()->whereKey($value)->first()) ? "{$a->code} · {$a->name}" : $value,
            'cost_center_id' => CostCenter::query()->whereKey($value)->value('name') ?? $value,
            default => $value,
        };
    }
}
