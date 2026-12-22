<?php

use App\Enums\Role;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\CostCenter;
use App\Models\Item;
use App\Models\JournalEntry;
use App\Models\KlokToken;
use App\Models\Party;
use App\Models\PeriodLock;
use App\Models\User;
use App\Services\ReportService;
use Database\Seeders\KhamarSetupSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    Date::setTestNow('2026-11-20 10:00:00');
    $this->seed(KhamarSetupSeeder::class);

    $this->owner = User::factory()->create(['role' => Role::Admin, 'email' => 'owner@example.com']);
    $this->owner->forceFill(['is_super' => true])->save();
    [, $this->token] = KlokToken::issue($this->owner);

    $this->center = fn (string $code) => CostCenter::query()->where('code', $code)->firstOrFail();
    $this->account = fn (string $code) => Account::byCode($code);
    $this->item = fn (string $name) => Item::query()->where('name', $name)->firstOrFail();

    $this->call = function (string $tool, array $arguments = [], ?string $token = null): TestResponse {
        return $this->withToken($token ?? $this->token)->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => $tool, 'arguments' => (object) $arguments],
        ]);
    };

    // The structured result of a tool call that worked.
    $this->ok = function (string $tool, array $arguments = []): array {
        $response = ($this->call)($tool, $arguments)->assertOk();
        expect($response->json('result.isError'))->not->toBeTrue(json_encode($response->json('result.content')));

        return $response->json('result.structuredContent');
    };

    // The text of a tool call that was refused.
    $this->refused = function (string $tool, array $arguments = []): string {
        $response = ($this->call)($tool, $arguments)->assertOk();
        expect($response->json('result.isError'))->toBeTrue();

        return (string) $response->json('result.content.0.text');
    };

    $this->expense = fn (array $overrides = []) => [
        'form' => 'expense',
        'date' => '2026-11-18',
        'settle' => 'money',
        'money_account_id' => ($this->account)('1100')->id,
        'description' => 'বিদ্যুৎ বিল',
        'lines' => [['account_id' => ($this->account)('5400')->id, 'cost_center_id' => ($this->center)('SHADHARON')->id, 'amount' => 1250]],
        ...$overrides,
    ];
});

// --- Authentication ---------------------------------------------------------------------

it('refuses a missing, wrong or revoked token', function () {
    $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertStatus(401);
    $this->withToken('klok_wrong')->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertStatus(401);

    KlokToken::query()->update(['revoked_at' => now()]);
    $this->withToken($this->token)->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertStatus(401);
});

it('answers the MCP handshake with the farm instructions', function () {
    $this->withToken($this->token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize',
        'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'klok', 'version' => '1']],
    ])->assertOk()
        ->assertJsonPath('result.serverInfo.name', 'Matir Khamar')
        ->assertJsonPath('result.protocolVersion', '2025-06-18');
});

it('stops working when the owner is switched off', function () {
    $this->owner->update(['is_active' => false]);

    $this->withToken($this->token)->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertStatus(403);
});

it('stores only a hash of the token', function () {
    expect(KlokToken::query()->first()->token_hash)->toBe(hash('sha256', $this->token))
        ->and(KlokToken::query()->where('token_hash', $this->token)->exists())->toBeFalse();
});

it('lists the tools, reads marked read-only, and no delete tool', function () {
    $tools = collect($this->withToken($this->token)->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertOk()->json('result.tools'))->keyBy('name');

    expect($tools->keys()->sort()->values()->all())->toBe([
        'add_entry', 'add_stock_movement', 'app_action', 'correct_entry', 'dues_and_debts', 'end_session', 'farm_watch',
        'find_records', 'get_entry', 'list_accounts', 'list_app_actions', 'list_cost_centers', 'list_entries',
        'list_parties', 'period_summary', 'report_problem', 'stock_on_hand', 'team_and_security',
    ]);

    foreach (['list_cost_centers', 'list_accounts', 'list_parties', 'list_entries', 'get_entry', 'stock_on_hand', 'period_summary', 'dues_and_debts', 'farm_watch', 'find_records', 'list_app_actions', 'team_and_security'] as $read) {
        expect($tools[$read]['annotations']['readOnlyHint'] ?? false)->toBeTrue($read);
    }

    foreach (['add_entry', 'add_stock_movement', 'correct_entry', 'app_action', 'end_session', 'report_problem'] as $write) {
        expect($tools[$write]['annotations']['readOnlyHint'] ?? false)->toBeFalse($write)
            ->and($tools[$write]['inputSchema']['properties'])->toHaveKey('request_id');
    }
});

it('makes a token with klok:token, shown once, and stops the old one', function () {
    Artisan::call('klok:token');
    preg_match('/klok_[A-Za-z0-9]{48}/', Artisan::output(), $match);
    $new = $match[0];

    expect(KlokToken::query()->whereNull('revoked_at')->count())->toBe(1);
    $this->withToken($new)->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertOk();
    $this->withToken($this->token)->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertStatus(401);

    Artisan::call('klok:token', ['--revoke' => true]);
    $this->withToken($new)->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertStatus(401);
});

it('refuses a change the owner may not make', function () {
    $viewer = User::factory()->create(['role' => Role::Viewer]);
    [, $token] = KlokToken::issue($viewer);

    ($this->call)('list_cost_centers', [], $token)->assertOk()->assertJsonPath('result.isError', false);

    $response = ($this->call)('add_entry', ($this->expense)(), $token)->assertOk();
    expect($response->json('result.isError'))->toBeTrue()
        ->and($response->json('result.content.0.text'))->toContain('post-entries')
        ->and(JournalEntry::query()->count())->toBe(0);
});

// --- Read tools ---------------------------------------------------------------------------

it('lists cost centers, accounts and parties', function () {
    Party::query()->create(['type' => 'customer', 'name' => 'রহিম দুধওয়ালা', 'phone' => '01700000000']);

    $centers = collect(($this->ok)('list_cost_centers')['cost_centers']);
    expect($centers->pluck('code'))->toContain('SHADHARON', 'GAVI', 'BOKNA')
        ->and($centers->firstWhere('code', 'GAVI')['usable'])->toBeTrue();

    $accounts = ($this->ok)('list_accounts');
    expect(collect($accounts['expense'])->pluck('code'))->toContain('5400')->not->toContain('5125', '5850')
        ->and(collect($accounts['income'])->pluck('code'))->toContain('4100')->not->toContain('4950')
        ->and(collect($accounts['money'])->firstWhere('code', '1100'))->toHaveKey('balance');

    expect(($this->ok)('list_parties', ['q' => 'রহিম'])['parties'][0]['name'])->toBe('রহিম দুধওয়ালা');
});
it('gives a money place its balance with the right sign, as the money page and period_summary show it', function () {
    // Owner 22 Dec, bug report #1: Momo said cash was -৳22,982 when the money page shows ৳22,982.
    $cashId = ($this->account)('1100')->id;
    ($this->ok)('add_entry', [
        'form' => 'income', 'date' => '2026-11-17', 'settle' => 'money', 'money_account_id' => $cashId,
        'lines' => [['account_id' => ($this->account)('4100')->id, 'cost_center_id' => ($this->center)('GAVI')->id, 'amount' => 5000]],
    ]);
    ($this->ok)('add_entry', ($this->expense)());

    $cash = collect(($this->ok)('list_accounts', ['kind' => 'money'])['money'])->firstWhere('id', $cashId);
    expect($cash['balance'])->toEqual(3750);

    $page = collect($this->actingAs($this->owner)->get('/money')->assertOk()->inertiaProps('places'))->firstWhere('id', $cashId);
    expect($page['balance'] / 100)->toEqual($cash['balance']);

    $atEnd = collect(($this->ok)('period_summary', ['period' => 'all'])['money_at_end'])->firstWhere('name', $cash['name']);
    expect($atEnd['amount'])->toEqual($cash['balance']);

    // Cash spent beyond what came in shows below zero, as on the money page.
    ($this->ok)('add_entry', ($this->expense)(['lines' => [['account_id' => ($this->account)('5400')->id, 'cost_center_id' => ($this->center)('SHADHARON')->id, 'amount' => 6000]]]));
    expect(collect(($this->ok)('list_accounts', ['kind' => 'all'])['money'])->firstWhere('id', $cashId)['balance'])->toEqual(-2250);
});

it('lists and finds entries by date, category and text', function () {
    ($this->ok)('add_entry', ($this->expense)());
    ($this->ok)('add_entry', ($this->expense)([
        'date' => '2026-11-01',
        'description' => 'ভুসি পরিবহন',
        'lines' => [['account_id' => ($this->account)('5500')->id, 'cost_center_id' => ($this->center)('BOKNA')->id, 'amount' => 300, 'memo' => 'ভ্যান ভাড়া']],
    ]));

    expect(($this->ok)('list_entries')['total'])->toBe(2)
        ->and(($this->ok)('list_entries', ['from' => '2026-11-10'])['entries'][0]['description'])->toBe('বিদ্যুৎ বিল')
        ->and(($this->ok)('list_entries', ['q' => 'ভ্যান'])['entries'][0]['description'])->toBe('ভুসি পরিবহন')
        // A project includes its categories: Bokna is under the cattle project.
        ->and(($this->ok)('list_entries', ['cost_center_id' => ($this->center)('GORU')->id])['total'])->toBe(1);

    $one = ($this->ok)('get_entry', ['number' => 'MK-2026-00001']);
    expect($one['description'])->toBe('বিদ্যুৎ বিল')
        ->and($one['can_correct'])->toBeTrue()
        ->and($one['link'])->toEndWith('/entries/'.$one['id']);
});

it('reads stock on hand by kg', function () {
    ($this->ok)('add_stock_movement', ['mode' => 'purchase', 'item_id' => ($this->item)('ভুসি')->id, 'qty' => 200, 'amount' => 3000, 'settle' => 'money', 'money_account_id' => ($this->account)('1100')->id]);

    $stock = ($this->ok)('stock_on_hand', ['item_id' => ($this->item)('ভুসি')->id]);

    expect($stock['items'][0])->toMatchArray(['name' => 'ভুসি', 'unit' => 'kg', 'qty_on_hand' => 200, 'average_rate' => 15, 'value' => 3000])
        ->and($stock['movements'][0]['direction'])->toBe('in');
});

it('sums a period: income, expense by category, profit', function () {
    ($this->ok)('add_entry', ($this->expense)());
    ($this->ok)('add_entry', [
        'form' => 'income', 'date' => '2026-11-19', 'settle' => 'money', 'money_account_id' => ($this->account)('1120')->id,
        'lines' => [['account_id' => ($this->account)('4100')->id, 'cost_center_id' => ($this->center)('GAVI')->id, 'amount' => 4000, 'memo' => '৫০ লিটার × ৮০']],
    ]);

    $summary = ($this->ok)('period_summary', ['period' => 'month']);
    expect($summary)->toMatchArray(['from' => '2026-11-01', 'income' => 4000, 'expense' => 1250, 'profit' => 2750])
        ->and(collect($summary['spending_by_account'])->firstWhere('name', 'বিদ্যুৎ')['amount'])->toEqual(1250)
        ->and(collect($summary['money_at_end'])->firstWhere('name', 'বিকাশ')['amount'])->toEqual(4000);

    $gavi = ($this->ok)('period_summary', ['period' => 'custom', 'from' => '2026-11-01', 'to' => '2026-11-30', 'cost_center_id' => ($this->center)('GAVI')->id]);
    expect($gavi)->toMatchArray(['income' => 4000, 'expense' => 0, 'profit' => 4000]);
});

it('shows who owes and is owed', function () {
    $customer = Party::query()->create(['type' => 'customer', 'name' => 'করিম']);
    $supplier = Party::query()->create(['type' => 'supplier', 'name' => 'খাদ্য ঘর']);

    ($this->ok)('add_entry', ['form' => 'income', 'date' => '2026-11-10', 'settle' => 'credit', 'party_id' => $customer->id,
        'lines' => [['account_id' => ($this->account)('4100')->id, 'cost_center_id' => ($this->center)('GAVI')->id, 'amount' => 900]]]);
    ($this->ok)('add_stock_movement', ['mode' => 'purchase', 'item_id' => ($this->item)('খৈল')->id, 'qty' => 50, 'rate' => 40, 'settle' => 'credit', 'party_id' => $supplier->id]);

    $dues = ($this->ok)('dues_and_debts');

    expect($dues['receivable'][0])->toMatchArray(['name' => 'করিম', 'balance' => 900])
        ->and($dues['payable'][0])->toMatchArray(['name' => 'খাদ্য ঘর', 'balance' => 2000])
        ->and($dues['receivable_total'])->toEqual(900);
});

// --- add_entry ---------------------------------------------------------------------------------

it('books an expense like the form, entered by Klok, with the page link', function () {
    $result = ($this->ok)('add_entry', ($this->expense)());

    $entry = JournalEntry::query()->with('lines')->sole();
    expect($result['booked'])->toBeTrue()
        ->and($result['entry']['number'])->toBe('MK-2026-00001')
        ->and($result['entry']['entered_by'])->toBe('Klok')
        ->and($result['entry']['link'])->toBe(route('entries.show', $entry->id))
        ->and($entry->type)->toBe('expense')
        ->and($entry->creator->email)->toBe(KlokToken::ASSISTANT_EMAIL)
        ->and($entry->lines->sum('debit'))->toBe(125000)
        ->and($entry->lines->firstWhere('debit', 125000)->cost_center_id)->toBe(($this->center)('SHADHARON')->id)
        ->and($entry->lines->firstWhere('credit', 125000)->account_id)->toBe(($this->account)('1100')->id);

    // The audit log says Klok made it.
    expect(AuditLog::query()->where('auditable_type', 'JournalEntry')->where('auditable_id', $entry->id)->value('user_id'))->toBe($entry->created_by);
});

it('books an income split over two categories on credit', function () {
    $customer = Party::query()->create(['type' => 'customer', 'name' => 'করিম']);

    ($this->ok)('add_entry', ['form' => 'income', 'settle' => 'credit', 'party_id' => $customer->id, 'lines' => [
        ['account_id' => ($this->account)('4100')->id, 'cost_center_id' => ($this->center)('GAVI')->id, 'amount' => 600],
        ['account_id' => ($this->account)('4300')->id, 'cost_center_id' => ($this->center)('SHADHARON')->id, 'amount' => 150.5],
    ]]);

    $entry = JournalEntry::query()->with('lines')->sole();
    expect($entry->date->toDateString())->toBe('2026-11-20') // today by default
        ->and($entry->description)->toBe('আয়')
        ->and($entry->party_id)->toBe($customer->id)
        ->and($entry->lines->firstWhere('account_id', ($this->account)('1200')->id)->debit)->toBe(75050);
});

it('refuses what the form refuses', function () {
    expect(($this->refused)('add_entry', ($this->expense)(['money_account_id' => null])))->toContain('money_account_id: Choose where the money')
        ->and(($this->refused)('add_entry', ($this->expense)(['settle' => 'credit'])))->toContain('party_id:')
        ->and(($this->refused)('add_entry', ($this->expense)(['date' => '2026-11-25'])))->toContain('date')
        // An income account on an expense, or an account the form does not offer.
        ->and(($this->refused)('add_entry', ($this->expense)(['lines' => [['account_id' => ($this->account)('4100')->id, 'cost_center_id' => ($this->center)('GAVI')->id, 'amount' => 5]]])))->toContain('account_id')
        ->and(($this->refused)('add_entry', ($this->expense)(['lines' => [['account_id' => ($this->account)('5125')->id, 'cost_center_id' => ($this->center)('GAVI')->id, 'amount' => 5]]])))->toContain('not one the expense form offers');

    ($this->center)('BACHUR')->update(['is_active' => false]);
    expect(($this->refused)('add_entry', ($this->expense)(['lines' => [['account_id' => ($this->account)('5400')->id, 'cost_center_id' => ($this->center)('BACHUR')->id, 'amount' => 5]]])))->toContain('switched off');

    PeriodLock::query()->create(['month' => '2026-11-01', 'locked_by' => $this->owner->id]);
    expect(($this->refused)('add_entry', ($this->expense)()))->toContain('locked');

    expect(JournalEntry::query()->count())->toBe(0);
});

it('books a retried call only once with the same request_id', function () {
    $id = (string) Str::uuid();

    $first = ($this->ok)('add_entry', ($this->expense)(['request_id' => $id]));
    $again = ($this->ok)('add_entry', ($this->expense)(['request_id' => $id]));

    expect(JournalEntry::query()->count())->toBe(1)
        ->and($again['duplicate'])->toBeTrue()
        ->and($again['entry']['number'])->toBe($first['entry']['number']);

    ($this->ok)('add_entry', ($this->expense)(['request_id' => (string) Str::uuid()]));
    expect(JournalEntry::query()->count())->toBe(2);
});

// --- add_stock_movement ------------------------------------------------------------------------

it('buys, produces and uses stock by kg like the stock page', function () {
    $vushi = ($this->item)('ভুসি');

    $in = ($this->ok)('add_stock_movement', ['mode' => 'purchase', 'item_id' => $vushi->id, 'qty' => 400, 'amount' => 6000, 'settle' => 'money', 'money_account_id' => ($this->account)('1100')->id, 'date' => '2026-11-01']);
    expect($in['stock_after'])->toMatchArray(['qty' => 400, 'value' => 6000, 'average_rate' => 15])
        ->and($in['entry']['type'])->toBe('stock_purchase')
        ->and($in['entry']['entered_by'])->toBe('Klok');

    $use = ($this->ok)('add_stock_movement', ['mode' => 'use', 'item_id' => $vushi->id, 'date' => '2026-11-07', 'session' => 'morning', 'splits' => [
        ['cost_center_id' => ($this->center)('BOKNA')->id, 'qty' => 250],
        ['cost_center_id' => ($this->center)('MOTATAJA')->id, 'qty' => 150],
    ]]);
    expect($use['stock_before']['qty'])->toEqual(400)
        ->and($use['stock_after']['qty'])->toEqual(0);

    $totals = app(ReportService::class)->centerTotals(Date::parse('2026-11-01'), Date::parse('2026-11-30'));
    expect($totals[($this->center)('BOKNA')->id]['expense'])->toBe(375000)
        ->and($totals[($this->center)('MOTATAJA')->id]['expense'])->toBe(225000);

    $grass = ($this->item)('কাঁচা ঘাস (নিজের জমির)');
    $made = ($this->ok)('add_stock_movement', ['mode' => 'produce', 'item_id' => $grass->id, 'qty' => 500, 'rate' => 2, 'cost_center_id' => ($this->center)('GHAS')->id, 'land_decimals' => 10]);
    expect($made['stock_after'])->toMatchArray(['qty' => 500, 'value' => 1000])
        ->and($made['entry']['type'])->toBe('production');
});

it('refuses to use more than is in stock', function () {
    expect(($this->refused)('add_stock_movement', ['mode' => 'use', 'item_id' => ($this->item)('ভুসি')->id, 'splits' => [['cost_center_id' => ($this->center)('BOKNA')->id, 'qty' => 5]]]))->toContain('stock')
        ->and(JournalEntry::query()->count())->toBe(0);
});

// --- correct_entry -----------------------------------------------------------------------------

it('corrects a category by reversal and a corrected copy, never by editing', function () {
    $booked = ($this->ok)('add_entry', ($this->expense)());

    $result = ($this->ok)('correct_entry', ['entry_id' => $booked['entry']['id'], 'cost_center_id' => ($this->center)('GAVI')->id, 'amount' => 1300, 'memo' => 'নভেম্বর', 'reason' => 'গাভীর শেডের বিল']);

    $original = JournalEntry::query()->findOrFail($booked['entry']['id']);
    $corrected = JournalEntry::query()->with('lines')->findOrFail($result['entry']['id']);

    expect($result['corrected'])->toBeTrue()
        ->and(collect($result['changes'])->pluck('field')->all())->toBe(['cost_center_id', 'amount', 'memo'])
        ->and(collect($result['changes'])->firstWhere('field', 'cost_center_id')['to'])->toBe(($this->center)('GAVI')->name)
        ->and($original->reversed_by_id)->not->toBeNull()
        ->and($original->description)->toBe('বিদ্যুৎ বিল')
        ->and(JournalEntry::query()->count())->toBe(3)
        ->and($result['reversal']['number'])->toBe('MK-2026-00002')
        ->and(JournalEntry::query()->findOrFail($original->reversed_by_id)->description)->toContain('গাভীর শেডের বিল')
        ->and($corrected->date->toDateString())->toBe('2026-11-18')
        ->and($corrected->description)->toBe('বিদ্যুৎ বিল')
        ->and($corrected->lines->firstWhere('debit', 130000)->cost_center_id)->toBe(($this->center)('GAVI')->id)
        ->and($corrected->lines->firstWhere('debit', 130000)->memo)->toBe('নভেম্বর')
        ->and($corrected->lines->firstWhere('credit', 130000)->account_id)->toBe(($this->account)('1100')->id);

    $totals = app(ReportService::class)->centerTotals(Date::parse('2026-11-01'), Date::parse('2026-11-30'));
    expect($totals[($this->center)('SHADHARON')->id]['expense'] ?? 0)->toBe(0)
        ->and($totals[($this->center)('GAVI')->id]['expense'])->toBe(130000);

    expect(($this->refused)('correct_entry', ['entry_id' => $original->id, 'description' => 'x', 'reason' => 'again']))->toContain('already cancelled');
});

it('moves an entry booked on the wrong day to the memo\'s day, the reversal staying on the old one', function () {
    $booked = ($this->ok)('add_entry', ($this->expense)());

    $result = ($this->ok)('correct_entry', ['entry_id' => $booked['entry']['id'], 'new_date' => '2026-11-15', 'reason' => 'মেমোর তারিখ ১৫/১১']);

    $original = JournalEntry::query()->findOrFail($booked['entry']['id']);
    expect($result['changes'])->toBe([['field' => 'date', 'from' => '2026-11-18', 'to' => '2026-11-15']])
        ->and(JournalEntry::query()->findOrFail($original->reversed_by_id)->date->toDateString())->toBe('2026-11-18')
        ->and(JournalEntry::query()->findOrFail($result['entry']['id'])->date->toDateString())->toBe('2026-11-15');

    $booked = ($this->ok)('add_entry', ($this->expense)());
    expect(($this->refused)('correct_entry', ['entry_id' => $booked['entry']['id'], 'new_date' => '2026-11-18', 'reason' => 'same day']))->toContain('Nothing to change');
});

it('asks which line when an entry has several, and corrects the account', function () {
    $booked = ($this->ok)('add_entry', ($this->expense)(['lines' => [
        ['account_id' => ($this->account)('5400')->id, 'cost_center_id' => ($this->center)('SHADHARON')->id, 'amount' => 1000],
        ['account_id' => ($this->account)('5300')->id, 'cost_center_id' => ($this->center)('SHADHARON')->id, 'amount' => 500],
    ]]));

    expect(($this->refused)('correct_entry', ['entry_id' => $booked['entry']['id'], 'account_id' => ($this->account)('5990')->id, 'reason' => 'ভুল খাত']))->toContain('line_id');

    $line = collect($booked['entry']['lines'])->firstWhere('account_id', ($this->account)('5300')->id);
    $result = ($this->ok)('correct_entry', ['entry_id' => $booked['entry']['id'], 'line_id' => $line['line_id'], 'account_id' => ($this->account)('5990')->id, 'reason' => 'ভুল খাত']);

    $accounts = collect($result['entry']['lines'])->pluck('account_id');
    expect($accounts)->toContain(($this->account)('5990')->id, ($this->account)('5400')->id)->not->toContain(($this->account)('5300')->id)
        ->and($result['entry']['amount'])->toEqual(1500);
});

it('only corrects expense and income entries, and needs a change', function () {
    $stock = ($this->ok)('add_stock_movement', ['mode' => 'purchase', 'item_id' => ($this->item)('ভুসি')->id, 'qty' => 10, 'amount' => 150, 'settle' => 'money', 'money_account_id' => ($this->account)('1100')->id]);
    expect(($this->refused)('correct_entry', ['entry_id' => $stock['entry']['id'], 'description' => 'x', 'reason' => 'test']))->toContain('in the app');

    $booked = ($this->ok)('add_entry', ($this->expense)());
    expect(($this->refused)('correct_entry', ['entry_id' => $booked['entry']['id'], 'reason' => 'test']))->toContain('Nothing to change')
        ->and(($this->refused)('correct_entry', ['entry_id' => $booked['entry']['id'], 'amount' => 1250, 'reason' => 'test']))->toContain('already says');

    $manager = User::factory()->create(['role' => Role::Manager]);
    [, $token] = KlokToken::issue($manager);
    expect(($this->call)('correct_entry', ['entry_id' => $booked['entry']['id'], 'amount' => 5, 'reason' => 'test'], $token)->json('result.content.0.text'))->toContain('reverse-entries')
        ->and(JournalEntry::query()->count())->toBe(2);
});

it('keeps the web entry form working through the shared rules', function () {
    $this->actingAs($this->owner)->post('/entries', [
        'form' => 'expense',
        'date' => '2026-11-18',
        'settle' => 'money',
        'money_account_id' => ($this->account)('1100')->id,
        'lines' => [['account_id' => ($this->account)('5400')->id, 'cost_center_id' => ($this->center)('SHADHARON')->id, 'amount' => 99]],
    ])->assertRedirect();

    $entry = JournalEntry::query()->sole();
    expect($entry->created_by)->toBe($this->owner->id)
        ->and($entry->description)->toBe('খরচ');

    $this->actingAs($this->owner)->post('/entries', ['form' => 'expense', 'date' => '2026-11-18', 'settle' => 'money', 'lines' => [['account_id' => ($this->account)('5400')->id, 'cost_center_id' => ($this->center)('SHADHARON')->id, 'amount' => 5]]])
        ->assertSessionHasErrors('money_account_id');
});
