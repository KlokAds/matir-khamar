<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\PresentsEntries;
use App\Models\Account;
use App\Models\CostCenter;
use App\Models\Item;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\AccountCodes;
use App\Services\StockService;
use App\Support\Money;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;

#[Description(<<<'TXT'
Move stock in or out by quantity (mostly kg), exactly as the app's stock page does. Items and their units come from stock_on_hand.
- mode=purchase (in, bought): qty and the total paid (amount) or the rate per unit (rate; amount = qty × rate); paid from money_account_id (settle=money) or on credit with a supplier (settle=credit, party_id). Books "মাল ক্রয় (স্টকে)": the value goes into stock, not yet into any category's cost.
- mode=produce (in, own production, e.g. grass cut from the lease land): qty, rate per unit the owner sets, and the producing category (cost_center_id); land_decimals (শতাংশ) optional.
- mode=use (out, fed or used): splits, one per category with its qty (and land in শতাংশ for fertiliser); session morning/noon/evening/night optional. The cost leaves stock at the weighted average rate and lands in each category by its kilos. More than is in stock is refused.
Returns the voucher, stock before and after, and the link.
TXT)]
class AddStockMovement extends KlokTool
{
    use PresentsEntries;

    protected string $name = 'add_stock_movement';

    protected array $abilities = ['view-reports'];

    protected bool $writes = true;

    protected bool $attachesPhotos = true;

    protected function fields(JsonSchema $schema): array
    {
        return [
            'mode' => $schema->string()->enum(['purchase', 'produce', 'use'])->required()->description('purchase or produce (stock in), use (stock out).'),
            'item_id' => $schema->integer()->min(1)->required()->description('The item (stock_on_hand).'),
            'date' => $schema->string()->format('date')->description('The day (YYYY-MM-DD), today or earlier. Default today.'),
            'qty' => $schema->number()->min(0.001)->description('purchase / produce: quantity in the item\'s unit.'),
            'amount' => $schema->number()->min(0.01)->description('purchase: total taka paid (or give rate).'),
            'rate' => $schema->number()->min(0.01)->description('purchase: taka per unit instead of amount. produce: taka per unit the produce is worth (required).'),
            'settle' => $schema->string()->enum(['money', 'credit'])->description('purchase: paid now (money) or on credit (credit).'),
            'money_account_id' => $schema->integer()->min(1)->description('purchase with settle=money: where the money came from (list_accounts kind=money).'),
            'party_id' => $schema->integer()->min(1)->description('purchase: the supplier (needed with settle=credit).'),
            'budget_head_id' => $schema->integer()->min(1)->description('purchase: Udyog budget head, once approved.'),
            'description' => $schema->string()->max(255)->description('purchase: what was bought, if more than the item name.'),
            'cost_center_id' => $schema->integer()->min(1)->description('produce: the category that produced it (e.g. ঘাস জমি).'),
            'land_decimals' => $schema->number()->min(0)->description('produce: land it was cut from, in শতাংশ.'),
            'splits' => $schema->array()->min(1)->max(20)->items($schema->object([
                'cost_center_id' => $schema->integer()->min(1)->required()->description('The category it was used for.'),
                'qty' => $schema->number()->min(0)->required()->description('Quantity used there.'),
                'land' => $schema->number()->min(0)->description('Fertiliser or seed: land it went on, in শতাংশ.'),
            ])->withoutAdditionalProperties())->description('use: one row per category.'),
            'session' => $schema->string()->enum(array_keys(StockMovement::SESSIONS))->description('use: when it was fed.'),
            'note' => $schema->string()->max(255)->description('produce / use: a note.'),
        ];
    }

    protected function run(Request $request, User $owner): array
    {
        $mode = $request->validate(['mode' => ['required', Rule::in(['purchase', 'produce', 'use'])]])['mode'];
        $needs = $mode === 'use' ? 'post-daily' : 'post-entries';

        if (! $owner->hasAbility($needs)) {
            throw new KlokToolError("The account this token belongs to may not do this (needs: {$needs}).");
        }

        $request->merge(['date' => $request->get('date') ?: now()->toDateString()]);
        $base = $request->validate([
            'item_id' => ['required', Rule::exists('items', 'id')->where('is_active', true)],
            'date' => ['required', 'date', 'before_or_equal:today'],
        ]);
        $item = Item::query()->findOrFail((int) $base['item_id']);
        $before = ['qty' => round($item->qty_on_hand, 3), 'value' => $this->taka($item->value_on_hand)];
        $stock = app(StockService::class);

        $entry = match ($mode) {
            'purchase' => (function () use ($request, $stock, $item, $base) {
                if ($request->get('amount') === null && $request->get('rate') !== null && is_numeric($request->get('qty'))) {
                    $request->merge(['amount' => round((float) $request->get('qty') * (float) $request->get('rate'), 2)]);
                }

                // The same rules as the stock page's purchase form.
                $data = $request->validate([
                    'qty' => ['required', 'numeric', 'min:0.001', 'max:9999999'],
                    'amount' => Money::rule(),
                    'settle' => ['required', Rule::in(['money', 'credit'])],
                    'money_account_id' => ['required_if:settle,money', 'nullable', Rule::exists('accounts', 'id')->whereIn('subtype', Account::MONEY_SUBTYPES)],
                    'party_id' => ['required_if:settle,credit', 'nullable', 'exists:parties,id'],
                    'budget_head_id' => ['nullable', 'exists:budget_heads,id'],
                    'description' => ['nullable', 'string', 'max:255'],
                ]);

                return $stock->purchase($item, $base['date'], (float) $data['qty'], Money::toPoisha($data['amount']), [
                    'credit_account_id' => $data['settle'] === 'money' ? (int) $data['money_account_id'] : Account::byCode(AccountCodes::PAYABLE)->id,
                    'party_id' => $data['party_id'] ?? null,
                    'budget_head_id' => $data['budget_head_id'] ?? null,
                    'description' => $data['description'] ?? null,
                ]);
            })(),

            'produce' => (function () use ($request, $stock, $item, $base) {
                $data = $request->validate([
                    'qty' => ['required', 'numeric', 'min:0.001', 'max:9999999'],
                    'rate' => Money::rule(),
                    'cost_center_id' => ['required', 'exists:cost_centers,id'],
                    'land_decimals' => ['nullable', 'numeric', 'min:0', 'max:100000'],
                    'note' => ['nullable', 'string', 'max:255'],
                ]);
                $this->assertRunning([(int) $data['cost_center_id']]);

                return $stock->produce($item, $base['date'], (float) $data['qty'], Money::toPoisha($data['rate']), (int) $data['cost_center_id'], $data['note'] ?? null, isset($data['land_decimals']) ? (float) $data['land_decimals'] : null);
            })(),

            default => (function () use ($request, $stock, $item, $base) {
                $data = $request->validate([
                    'splits' => ['required', 'array', 'min:1', 'max:20'],
                    'splits.*.cost_center_id' => ['required', 'exists:cost_centers,id'],
                    'splits.*.qty' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
                    'splits.*.land' => ['nullable', 'numeric', 'min:0', 'max:100000'],
                    'note' => ['nullable', 'string', 'max:255'],
                    'session' => ['nullable', Rule::in(array_keys(StockMovement::SESSIONS))],
                ]);
                /** @var list<array{cost_center_id:int, qty:float, land?:float|string|null}> $splits */
                $splits = $data['splits'];
                $this->assertRunning(array_map(fn (array $split) => (int) $split['cost_center_id'], $splits));

                return $stock->issue($item, $base['date'], $splits, $data['note'] ?? null, $data['session'] ?? null);
            })(),
        };

        $item->refresh();

        return [
            'booked' => true,
            'mode' => $mode,
            'item' => $item->name,
            'unit' => $item->unit,
            'stock_before' => $before,
            'stock_after' => ['qty' => round($item->qty_on_hand, 3), 'value' => $this->taka($item->value_on_hand), 'average_rate' => round($item->averageCost() / 100, 2)],
            'entry' => $this->presentEntry($entry->fresh() ?? $entry),
            'stock_link' => route('stock.index'),
            'next' => "Booked {$entry->number}. Tell the owner and give the link.",
        ];
    }

    /**
     * @param  list<int>  $ids
     *
     * @throws ValidationException
     */
    private function assertRunning(array $ids): void
    {
        $off = array_diff($ids, CostCenter::runningIds());

        if ($off !== []) {
            throw ValidationException::withMessages(['cost_center_id' => 'Category '.implode(', ', $off).' is switched off (or a project above it is). Pick a usable one from list_cost_centers.']);
        }
    }
}
