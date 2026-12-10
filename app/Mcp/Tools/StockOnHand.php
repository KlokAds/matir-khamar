<?php

namespace App\Mcp\Tools;

use App\Models\Item;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\Tr;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description(<<<'TXT'
Stock on hand now, item by item (ভুসি, দানাদার, খড়, কাঁচা ঘাস, medicine ...): quantity in its unit (mostly kg), the weighted average rate per unit in taka, the value, and whether it is at or below its reorder level. With item_id, also that item's last 20 movements (in: bought or own production; out: used, by category).
TXT)]
class StockOnHand extends KlokTool
{
    protected string $name = 'stock_on_hand';

    protected function fields(JsonSchema $schema): array
    {
        return [
            'item_id' => $schema->integer()->min(1)->description('One item, with its recent movements.'),
            'include_empty' => $schema->boolean()->default(true)->description('Also list items with nothing in stock.'),
        ];
    }

    protected function run(Request $request, User $owner): array
    {
        $data = $request->validate([
            'item_id' => ['nullable', 'integer', 'exists:items,id'],
            'include_empty' => ['nullable', 'boolean'],
        ]);

        $items = Item::query()
            ->where('is_active', true)
            ->when($data['item_id'] ?? null, fn ($query, $id) => $query->whereKey($id))
            ->when(($data['include_empty'] ?? true) === false, fn ($query) => $query->where('qty_on_hand', '>', 0))
            ->orderBy('kind')->orderBy('name')
            ->get();

        $result = [
            'items' => $items->map(fn (Item $item) => array_filter([
                'item_id' => $item->id,
                'name' => $item->name,
                'kind' => Tr::get(Item::KINDS[$item->kind] ?? $item->kind),
                'unit' => $item->unit,
                'qty_on_hand' => round($item->qty_on_hand, 3),
                'average_rate' => round($item->averageCost() / 100, 2),
                'value' => $this->taka($item->value_on_hand),
                'reorder_level' => $item->reorder_level,
                'low' => $item->reorder_level !== null && $item->qty_on_hand <= $item->reorder_level,
            ], fn ($v) => $v !== null))->all(),
            'total_value' => $this->taka((int) $items->sum('value_on_hand')),
            'link' => route('stock.index'),
        ];

        if (isset($data['item_id'])) {
            $result['movements'] = StockMovement::query()
                ->with(['costCenter:id,name', 'entry:id,number'])
                ->where('item_id', $data['item_id'])
                ->orderByDesc('date')->orderByDesc('id')
                ->limit(20)
                ->get()
                ->map(fn (StockMovement $move) => array_filter([
                    'date' => $move->date->toDateString(),
                    'direction' => $move->direction,
                    'qty' => $move->qty,
                    'value' => $this->taka($move->value),
                    'cost_center' => $move->costCenter?->name,
                    'session' => $move->session,
                    'entry_number' => $move->entry->number,
                    'entry_id' => $move->journal_entry_id,
                ], fn ($v) => $v !== null))->all();
        }

        return $result;
    }
}
