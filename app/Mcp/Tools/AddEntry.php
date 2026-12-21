<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\PresentsEntries;
use App\Models\CostCenter;
use App\Models\User;
use App\Services\SplitEntry;
use App\Support\Lookups;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;

#[Description(<<<'TXT'
Book an expense (খরচ) or an income / sale (আয় / বিক্রি) exactly as the app's entry form does: one voucher split over one or more lines, each with its account (খাত, from list_accounts), its category (cost center, from list_cost_centers) and its amount in taka, an optional memo per line; paid from or into a money place (settle=money with money_account_id), or left on credit with a party (settle=credit with party_id: a supplier the farm owes, or a customer who owes the farm). The voucher is booked as entered by Klok and gets the next number (MK-YYYY-NNNNN).
Feed, medicine or seed bought into stock is not an expense here: use add_stock_movement (mode=purchase) so the kilos go into stock. A month the owner has locked takes no new entries. Read back what was booked and give the owner the link; if anything was unclear (which account, which category, paid or credit), ask before booking.
TXT)]
class AddEntry extends KlokTool
{
    use PresentsEntries;

    protected string $name = 'add_entry';

    protected array $abilities = ['post-entries'];

    protected bool $writes = true;

    protected bool $attachesPhotos = true;

    protected function fields(JsonSchema $schema): array
    {
        return [
            'form' => $schema->string()->enum(['expense', 'income'])->required()->description('expense (money out / cost) or income (sale, money in).'),
            'date' => $schema->string()->format('date')->description('The day it happened (YYYY-MM-DD), today or earlier. Default today.'),
            'settle' => $schema->string()->enum(['money', 'credit'])->required()->description('money: paid now from / into money_account_id. credit: on credit (বাকি) with party_id.'),
            'money_account_id' => $schema->integer()->min(1)->description('The money place (cash, bank, bKash ...) from list_accounts kind=money. Needed with settle=money.'),
            'party_id' => $schema->integer()->min(1)->description('Supplier, customer or person (list_parties). Needed with settle=credit.'),
            'description' => $schema->string()->max(255)->description('What it was, in the owner\'s words (Bangla is fine). Default "খরচ" / "আয়".'),
            'reference' => $schema->string()->max(60)->description('Memo or receipt number, if any.'),
            'lines' => $schema->array()->min(1)->max(30)->required()->items($schema->object([
                'account_id' => $schema->integer()->min(1)->required()->description('Expense or income account (খাত) from list_accounts.'),
                'cost_center_id' => $schema->integer()->min(1)->required()->description('The category it belongs to (list_cost_centers, usable ones only).'),
                'amount' => $schema->number()->min(0.01)->required()->description('Taka.'),
                'memo' => $schema->string()->max(255)->description('Detail for this line, e.g. "২ জন দিনমজুর" or "৫০ লিটার × ৬০".'),
                'animal_id' => $schema->integer()->min(1)->description('An animal this line is for, if any.'),
                'budget_head_id' => $schema->integer()->min(1)->description('Udyog budget head (expense only, once the programme is approved).'),
            ])->withoutAdditionalProperties())->description('One line per account and category. The voucher total is their sum.'),
        ];
    }

    protected function run(Request $request, User $owner): array
    {
        $type = $request->validate(['form' => ['required', Rule::in(['expense', 'income'])]])['form'];
        $request->merge(['date' => $request->get('date') ?: now()->toDateString()]);
        $common = $request->validate(SplitEntry::commonRules());
        $data = $request->validate(SplitEntry::rules($type), SplitEntry::messages());
        $this->assertOffered($type, $data);

        $entry = app(SplitEntry::class)->post(
            $type,
            $common['date'],
            ($common['description'] ?? null) ?: ($type === 'expense' ? 'খরচ' : 'আয়'),
            $data,
            ['party_id' => $common['party_id'] ?? null, 'reference' => $common['reference'] ?? null],
        );

        return [
            'booked' => true,
            'entry' => $this->presentEntry($entry->fresh() ?? $entry),
            'next' => "Booked {$entry->number}. Tell the owner and give the link.",
        ];
    }

    /**
     * Only what the app's form offers: accounts open for hand entry and categories that are
     * running. The web form's lists keep the others out; here the rule says so.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    protected function assertOffered(string $type, array $data): void
    {
        $accounts = array_map(fn ($a) => $a->id, Lookups::accounts($type));
        $running = CostCenter::runningIds();
        $errors = [];

        /** @var list<array<string, mixed>> $lines */
        $lines = $data['lines'];

        foreach ($lines as $i => $line) {
            if (! in_array((int) $line['account_id'], $accounts, true)) {
                $errors["lines.{$i}.account_id"] = "Account {$line['account_id']} is not one the {$type} form offers. Pick one from list_accounts kind={$type}.";
            }

            if (! in_array((int) $line['cost_center_id'], $running, true)) {
                $errors["lines.{$i}.cost_center_id"] = "Category {$line['cost_center_id']} is switched off (or a project above it is). Pick a usable one from list_cost_centers.";
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
