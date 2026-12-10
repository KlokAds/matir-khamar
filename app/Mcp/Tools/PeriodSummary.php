<?php

namespace App\Mcp\Tools;

use App\Models\CostCenter;
use App\Models\User;
use App\Services\ReportService;
use App\Services\SummaryBook;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description(<<<'TXT'
The farm's result for a stretch of time, from the same books as the app's Summary page (হিসাব সারাংশ): income, expense and profit or loss (internal moves such as own grass fed to the cows are left out of the farm total, since no money left the farm); each project and its categories (these do include internal moves, so a category shows whether growing beats buying); spending and earning by account; money that came in and went out by kind; and money in each place at the end. With cost_center_id: that category (and those under it) by account instead.
Periods: month (this month), last (last month), 6m, year, all (since the first entry), custom (from/to).
TXT)]
class PeriodSummary extends KlokTool
{
    protected string $name = 'period_summary';

    protected function fields(JsonSchema $schema): array
    {
        return [
            'period' => $schema->string()->enum(array_keys(SummaryBook::PERIODS))->default('month')->description('Which stretch of time. custom needs from and to.'),
            'from' => $schema->string()->format('date')->description('First day (YYYY-MM-DD), with period=custom.'),
            'to' => $schema->string()->format('date')->description('Last day (YYYY-MM-DD), with period=custom.'),
            'cost_center_id' => $schema->integer()->min(1)->description('Only this category (and every category under it).'),
        ];
    }

    protected function run(Request $request, User $owner): array
    {
        $data = $request->validate([
            'period' => ['nullable', Rule::in(array_keys(SummaryBook::PERIODS))],
            'from' => ['nullable', 'required_if:period,custom', 'date_format:Y-m-d'],
            'to' => ['nullable', 'required_if:period,custom', 'date_format:Y-m-d', 'after_or_equal:from'],
            'cost_center_id' => ['nullable', 'integer', 'exists:cost_centers,id'],
        ]);
        $book = app(SummaryBook::class);
        $period = $data['period'] ?? 'month';
        [$from, $to] = $book->range($period, $data['from'] ?? null, $data['to'] ?? null);
        $range = ['period' => $period, 'from' => $from->toDateString(), 'to' => $to->toDateString()];

        if (isset($data['cost_center_id'])) {
            $center = CostCenter::query()->findOrFail((int) $data['cost_center_id']);
            $totals = app(ReportService::class)->accountTotals($from, $to, $center->descendantIds());

            return [
                ...$range,
                'cost_center' => $center->name,
                'income' => $this->taka($totals['income']),
                'expense' => $this->taka($totals['expense']),
                'profit' => $this->taka($totals['income'] - $totals['expense']),
                'by_account' => array_map(fn (array $a) => [
                    'account' => $a['code'].' · '.$a['name'],
                    'type' => $a['type'],
                    'internal' => $a['internal'],
                    'amount' => $this->taka($a['amount']),
                ], $totals['accounts']),
                'link' => route('centers.show', ['center' => $center->id, 'from' => $range['from'], 'to' => $range['to']]),
            ];
        }

        $result = app(ReportService::class)->farmTotals($from, $to);
        $flows = $book->flows($from, $to);
        $position = $book->position($to);
        $named = fn (array $rows) => array_map(fn (array $row) => ['name' => $row['name'] ?? $row['label'], 'amount' => $this->taka($row['amount'] ?? $row['balance'])], $rows);

        return [
            ...$range,
            'income' => $this->taka($result['income']),
            'expense' => $this->taka($result['expense']),
            'profit' => $this->taka($result['profit']),
            'by_project' => array_map(fn (array $p) => [
                'cost_center_id' => $p['id'],
                'name' => $p['name'],
                'income' => $this->taka($p['income']),
                'expense' => $this->taka($p['expense']),
                'profit' => $this->taka($p['profit']),
                'categories' => array_map(fn (array $c) => [
                    'cost_center_id' => $c['id'],
                    'name' => $c['name'],
                    'income' => $this->taka($c['income']),
                    'expense' => $this->taka($c['expense']),
                    'profit' => $this->taka($c['profit']),
                ], $p['children']),
            ], $book->projects($from, $to)),
            'spending_by_account' => $named($book->byAccount($from, $to, 'expense')),
            'earning_by_account' => $named($book->byAccount($from, $to, 'income')),
            'money_in' => $named($flows['in']),
            'money_out' => $named($flows['out']),
            'money_in_total' => $this->taka($flows['in_total']),
            'money_out_total' => $this->taka($flows['out_total']),
            'money_at_end' => $named($position['money_places']),
            'link' => route('summary.index', $range),
        ];
    }
}
