<?php

namespace App\Mcp\Tools;

use App\Models\Account;
use App\Models\Animal;
use App\Models\Batch;
use App\Models\Breeding;
use App\Models\BudgetHead;
use App\Models\CropSeason;
use App\Models\Debt;
use App\Models\FarmNote;
use App\Models\Goal;
use App\Models\HealthEvent;
use App\Models\Item;
use App\Models\MarketPrice;
use App\Models\Plot;
use App\Models\Reminder;
use App\Models\User;
use App\Models\Worker;
use App\Models\WorkLog;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description(<<<'TXT'
Find the ids app_action needs: animals (by tag or name), workers, plots, crop seasons, fattening batches, breedings, health records, labour work logs, loans and deposits (debts), goals, diary notes, reminders, market prices, budget heads, stock items, and every account (including stock/inventory and other accounts list_accounts does not offer). Give a kind and, if you like, a word to search; newest first, at most 30.
TXT)]
class FindRecords extends KlokTool
{
    protected string $name = 'find_records';

    private const KINDS = ['animal', 'worker', 'plot', 'season', 'batch', 'breeding', 'health', 'work_log', 'debt', 'goal', 'note', 'reminder', 'price', 'budget_head', 'item', 'account'];

    protected function fields(JsonSchema $schema): array
    {
        return [
            'kind' => $schema->string()->enum(self::KINDS)->required()->description('What to find.'),
            'search' => $schema->string()->max(60)->description('A word in its tag, name, title or person (optional).'),
            'include_closed' => $schema->boolean()->default(false)->description('Also sold/dead animals, closed loans, seasons and batches, done notes and reminders.'),
        ];
    }

    protected function run(Request $request, User $owner): array
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(self::KINDS)],
            'search' => ['nullable', 'string', 'max:60'],
            'include_closed' => ['nullable', 'boolean'],
        ]);
        $q = trim((string) ($data['search'] ?? ''));
        $all = (bool) ($data['include_closed'] ?? false);
        $records = match ((string) $data['kind']) {
            'animal' => $this->take($this->like(Animal::query()->when(! $all, fn ($x) => $x->where('status', 'active')), ['tag', 'name', 'breed'], $q))
                ->map(fn (Animal $a) => ['id' => $a->id, 'tag' => $a->tag, 'name' => $a->name, 'sex' => $a->sex, 'status' => $a->status, 'cost_center_id' => $a->cost_center_id, 'batch_id' => $a->batch_id]),
            'worker' => $this->take($this->like(Worker::query()->when(! $all, fn ($x) => $x->where('is_active', true)), ['name', 'phone'], $q))
                ->map(fn (Worker $w) => ['id' => $w->id, 'name' => $w->name, 'kind' => $w->kind, 'daily_rate' => $this->taka($w->daily_rate), 'monthly_salary' => $this->taka($w->monthly_salary)]),
            'plot' => $this->take($this->like(Plot::query()->when(! $all, fn ($x) => $x->where('is_active', true)), ['name', 'owner_name'], $q))
                ->map(fn (Plot $p) => ['id' => $p->id, 'name' => $p->name, 'area_decimals' => $p->area_decimals, 'tenure' => $p->tenure]),
            'season' => $this->take($this->like(CropSeason::query()->when(! $all, fn ($x) => $x->whereNull('closed_on')), ['name', 'crop', 'variety'], $q))
                ->map(fn (CropSeason $c) => ['id' => $c->id, 'name' => $c->name, 'crop' => $c->crop, 'started_on' => $c->started_on->toDateString(), 'harvested_on' => $c->harvested_on?->toDateString()]),
            'batch' => $this->take($this->like(Batch::query()->when(! $all, fn ($x) => $x->whereNull('closed_on')), ['name', 'number'], $q))
                ->map(fn (Batch $b) => ['id' => $b->id, 'number' => $b->number, 'name' => $b->name, 'started_on' => $b->started_on->toDateString()]),
            'breeding' => $this->take(Breeding::query()->with('animal:id,tag,name')->when(! $all, fn ($x) => $x->where('result', '!=', 'empty'))
                ->when($q !== '', fn ($x) => $x->whereHas('animal', fn ($a) => $a->where('tag', 'like', "%{$q}%")->orWhere('name', 'like', "%{$q}%"))))
                ->map(fn (Breeding $b) => ['id' => $b->id, 'animal' => $b->animal->tag, 'animal_id' => $b->animal_id, 'served_on' => $b->served_on->toDateString(), 'result' => $b->result, 'expected_on' => $b->expected_on->toDateString()]),
            'health' => $this->take($this->like(HealthEvent::query(), ['name', 'kind'], $q))
                ->map(fn (HealthEvent $h) => ['id' => $h->id, 'name' => $h->name, 'kind' => $h->kind, 'animal_id' => $h->animal_id, 'given_on' => $h->given_on->toDateString(), 'next_due_on' => $h->next_due_on?->toDateString()]),
            'work_log' => $this->take(WorkLog::query()->with('worker:id,name')->when($q !== '', fn ($x) => $x->whereHas('worker', fn ($w) => $w->where('name', 'like', "%{$q}%"))))
                ->map(fn (WorkLog $l) => ['id' => $l->id, 'date' => $l->date->toDateString(), 'worker' => $l->worker->name, 'worker_id' => $l->worker_id, 'days' => $l->days, 'amount' => $this->taka($l->amount), 'paid' => $l->paid_entry_id !== null]),
            'debt' => $this->take($this->like(Debt::query()->when(! $all, fn ($x) => $x->whereNull('closed_on')), ['person_name', 'purpose'], $q))
                ->map(fn (Debt $d) => ['id' => $d->id, 'person' => $d->person_name, 'direction' => $d->direction, 'purpose' => $d->purpose, 'due_on' => $d->due_on?->toDateString()]),
            'goal' => $this->take($this->like(Goal::query()->when(! $all, fn ($x) => $x->whereNull('achieved_at')), ['title'], $q))
                ->map(fn (Goal $g) => ['id' => $g->id, 'title' => $g->title, 'current' => $g->current_value, 'target' => $g->target_value, 'unit' => $g->unit]),
            'note' => $this->take($this->like(FarmNote::query()->when(! $all, fn ($x) => $x->whereNull('done_at')), ['title', 'body'], $q))
                ->map(fn (FarmNote $n) => ['id' => $n->id, 'date' => $n->date->toDateString(), 'kind' => $n->kind, 'title' => $n->title, 'follow_up_on' => $n->follow_up_on?->toDateString()]),
            'reminder' => $this->take($this->like(Reminder::query()->when($all,
                fn ($x) => $x->where(fn ($v) => $v->whereNull('for_user_id')->orWhere('for_user_id', $owner->id)->orWhere('created_by', $owner->id)),
                fn ($x) => $x->visibleTo($owner)), ['title', 'body'], $q))
                ->map(fn (Reminder $r) => ['id' => $r->id, 'title' => $r->title, 'due_at' => $r->due_at->toDateTimeString(), 'repeat' => $r->repeat, 'done' => $r->done_at !== null]),
            'price' => $this->take($this->like(MarketPrice::query(), ['commodity', 'place'], $q))
                ->map(fn (MarketPrice $p) => ['id' => $p->id, 'date' => $p->date->toDateString(), 'commodity' => $p->commodity, 'unit' => $p->unit, 'price' => $this->taka($p->price), 'place' => $p->place]),
            'budget_head' => $this->take($this->like(BudgetHead::query(), ['code', 'name'], $q))
                ->map(fn (BudgetHead $b) => ['id' => $b->id, 'code' => $b->code, 'name' => $b->name]),
            'item' => $this->take($this->like(Item::query()->when(! $all, fn ($x) => $x->where('is_active', true)), ['name'], $q))
                ->map(fn (Item $i) => ['id' => $i->id, 'name' => $i->name, 'unit' => $i->unit, 'kind' => $i->kind]),
            default => $this->take($this->like(Account::query()->when(! $all, fn ($x) => $x->where('is_active', true)), ['code', 'name'], $q))
                ->map(fn (Account $a) => ['id' => $a->id, 'code' => $a->code, 'name' => $a->name, 'type' => $a->type, 'subtype' => $a->subtype]),
        };

        return ['kind' => $data['kind'], 'count' => $records->count(), 'records' => $records->values()->all()];
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  list<string>  $columns
     * @return Builder<TModel>
     */
    private function like(Builder $query, array $columns, string $q): Builder
    {
        return $q === '' ? $query : $query->where(function (Builder $inner) use ($columns, $q) {
            foreach ($columns as $column) {
                $inner->orWhere($column, 'like', "%{$q}%");
            }
        });
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Collection<int, TModel>
     */
    private function take(Builder $query): Collection
    {
        return $query->latest('id')->limit(30)->get();
    }
}
