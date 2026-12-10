<?php

use App\Agent\FarmWatch;
use App\Agent\FormAction;
use App\Enums\Role;
use App\Models\Account;
use App\Models\AgentMessage;
use App\Models\AgentTurn;
use App\Models\AppNotification;
use App\Models\CostCenter;
use App\Models\Item;
use App\Models\User;
use App\Services\SplitEntry;
use Database\Seeders\KhamarSetupSeeder;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    Date::setTestNow('2026-12-10 09:00:00');
    $this->seed(KhamarSetupSeeder::class);
    config(['khamar.require_two_factor' => false, 'khamar.agent.url' => 'https://hub.test', 'khamar.agent.key' => 'klokapp_testkey']);

    $this->owner = User::factory()->create(['role' => Role::Admin]);
    $this->owner->forceFill(['is_super' => true])->save();
    $this->daily = User::factory()->create(['role' => Role::Entry]);
    $this->investor = User::factory()->create(['role' => Role::Investor]);

    $this->expense = function (float $taka, string $date = '2026-12-09') {
        $this->actingAs($this->owner);

        return app(SplitEntry::class)->post('expense', $date, 'বিদ্যুৎ বিল', [
            'settle' => 'money',
            'money_account_id' => Account::byCode('1100')->id,
            'lines' => [['account_id' => Account::byCode('5400')->id, 'cost_center_id' => CostCenter::query()->where('code', 'SHADHARON')->value('id'), 'amount' => $taka]],
        ]);
    };
});

it('has a real route and method for every form in the catalog', function () {
    foreach (FormAction::catalog() as $name => $spec) {
        $route = Route::getRoutes()->getByName($spec['route']);
        expect($route)->not->toBeNull("{$name}: no route {$spec['route']}")
            ->and($route->methods())->toContain($spec['method'])
            ->and($spec['label'] ?? '')->not->toBe('')
            ->and($spec['fields'] ?? null)->toBeArray();
    }

    expect(FormAction::catalog())->not->toHaveKey('user_add')->not->toHaveKey('period_lock');
});

it('tells the books people about an entry booked twice, but not the daily-work login', function () {
    ($this->expense)(1250);
    ($this->expense)(1250);

    $titles = collect(app(FarmWatch::class)->for($this->owner))->where('kind', 'twice')->pluck('title');
    expect($titles)->toHaveCount(1)->and($titles[0])->toContain('দুবার');

    expect(collect(app(FarmWatch::class)->for($this->daily))->where('kind', 'twice'))->toBeEmpty();
});

it('tells when feed is running out', function () {
    Item::query()->firstOrFail()->forceFill(['qty_on_hand' => 5, 'reorder_level' => 50])->save();

    $kinds = collect(app(FarmWatch::class)->for($this->daily))->pluck('kind');
    expect($kinds)->toContain('stock_low');
});

it('tells when a cost runs well above the last three months', function () {
    foreach ([9, 10, 11] as $month) {
        ($this->expense)(1000, "2026-{$month}-05");
    }
    ($this->expense)(5000, '2026-12-05');

    $rising = collect(app(FarmWatch::class)->for($this->owner))->firstWhere('kind', 'cost_rising');
    expect($rising)->not->toBeNull()->and($rising['detail'])->toContain('400%');
});

it('puts the morning list into each person\'s chat once, with a notification, and none for an investor', function () {
    ($this->expense)(1250);
    ($this->expense)(1250);

    expect(app(FarmWatch::class)->sendMorning())->toBeGreaterThan(0);
    expect(app(FarmWatch::class)->sendMorning())->toBe(0);

    $watch = AgentMessage::query()->where('user_id', $this->owner->id)->where('role', 'watch')->sole();
    expect($watch->text)->toContain('দুবার');
    expect(AppNotification::query()->where('user_id', $this->owner->id)->where('url', '/dashboard?agent=1')->exists())->toBeTrue();
    expect(AgentMessage::query()->where('user_id', $this->investor->id)->exists())->toBeFalse();
});

it('lets the AI find the ids a form needs, and the watch list, as the person', function () {
    Http::fake(['hub.test/*' => Http::response([], 202)]);
    $this->actingAs($this->owner)->postJson('/agent/messages', ['text' => 'ki kheyal rakhbo'])->assertOk();
    $token = null;
    Http::assertSent(function (HttpRequest $r) use (&$token) {
        $token = $r->data()['mcp']['token'] ?? null;

        return true;
    });

    $call = fn (string $tool, array $args = []) => $this->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => (object) $args],
    ])->assertOk()->json('result.structuredContent');

    expect($call('find_records', ['kind' => 'item'])['count'])->toBeGreaterThan(0)
        ->and($call('find_records', ['kind' => 'account', 'search' => 'নগদ'])['records'])->not->toBeEmpty()
        ->and($call('farm_watch'))->toHaveKey('items');

    expect(AgentTurn::query()->count())->toBe(1);
});

it('sends each new thing to the phone once a day through the day; the tap opens its page, nothing asked', function () {
    ($this->expense)(1250);
    ($this->expense)(1250);

    expect(app(FarmWatch::class)->sendNew())->toBeGreaterThan(0);
    $note = AppNotification::query()->where('user_id', $this->owner->id)->where('title', 'like', 'মোমো · %')->firstOrFail();
    // The tap opens the page the thing is about, not the chat.
    expect($note->url)->toStartWith('/')->not->toContain('agent=1');

    // The thing waits in the chat as a card; no question goes to Klok by itself.
    expect(AgentMessage::query()->where('user_id', $this->owner->id)->where('role', 'watch')->sole()->text)->toContain('দুবার')
        ->and(AgentMessage::query()->where('role', 'user')->exists())->toBeFalse()
        ->and(AgentTurn::query()->exists())->toBeFalse();

    $count = AppNotification::query()->count();
    expect(app(FarmWatch::class)->sendNew())->toBe(0)
        ->and(AppNotification::query()->count())->toBe($count)
        ->and(AgentMessage::query()->where('role', 'watch')->count())->toBe(1);
});

it('does not send again through the day what the morning list already told', function () {
    ($this->expense)(1250);
    ($this->expense)(1250);
    app(FarmWatch::class)->sendMorning();

    expect(AppNotification::query()->where('user_id', $this->owner->id)->where('title', 'like', 'মোমো · %')->exists())->toBeFalse();
    app(FarmWatch::class)->sendNew();
    expect(AppNotification::query()->where('user_id', $this->owner->id)->where('title', 'like', 'মোমো · %')->exists())->toBeFalse();
});
