<?php

use App\Agent\KlokHub;
use App\Enums\Role;
use App\Models\Account;
use App\Models\AgentDraft;
use App\Models\AgentMessage;
use App\Models\AgentProblem;
use App\Models\AgentTurn;
use App\Models\AppNotification;
use App\Models\AuditLog;
use App\Models\CostCenter;
use App\Models\Item;
use App\Models\JournalEntry;
use App\Models\KlokToken;
use App\Models\Reminder;
use App\Models\User;
use Database\Seeders\KhamarSetupSeeder;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Date::setTestNow('2026-12-10 10:00:00');
    $this->seed(KhamarSetupSeeder::class);
    Storage::fake('local');

    config([
        'khamar.agent.url' => 'https://hub.test',
        'khamar.agent.key' => 'klokapp_testkey',
        'khamar.require_two_factor' => false,
    ]);

    $this->owner = User::factory()->create(['role' => Role::Admin]);
    $this->owner->forceFill(['is_super' => true])->save();
    $this->manager = User::factory()->create(['role' => Role::Manager]);

    $this->center = fn (string $code) => CostCenter::query()->where('code', $code)->firstOrFail();
    $this->account = fn (string $code) => Account::byCode($code);

    // The hub takes every question; what it was sent is kept for the checks.
    $this->sent = [];
    Http::fake(['hub.test/*' => function (HttpRequest $request) {
        if (str_ends_with($request->url(), '/api/app-agent/problems')) {
            return Http::response(['problem_id' => 42], 202);
        }

        $this->sent[] = $request->data();

        return Http::response(['turn_id' => $request->data()['turn_id'] ?? null, 'status' => 'queued'], 202);
    }]);

    // Asks a question as a user and returns the turn and its key, as the hub would get them.
    $this->ask = function (User $user, string $text = 'aj biddut bill 1250 dilam nogod') {
        $this->actingAs($user)->postJson('/agent/messages', ['text' => $text, 'page' => '/dashboard'])->assertOk();

        return [AgentTurn::query()->latest('created_at')->firstOrFail(), end($this->sent)['mcp']['token']];
    };

    // The hub's AI calling a tool with the turn's key.
    $this->tool = function (string $token, string $name, array $arguments = []): TestResponse {
        return $this->withToken($token)->postJson('/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => $name, 'arguments' => (object) $arguments],
        ]);
    };

    $this->expense = fn () => [
        'form' => 'expense',
        'date' => '2026-12-10',
        'settle' => 'money',
        'money_account_id' => ($this->account)('1100')->id,
        'description' => 'বিদ্যুৎ বিল',
        'lines' => [['account_id' => ($this->account)('5400')->id, 'cost_center_id' => ($this->center)('SHADHARON')->id, 'amount' => 1250]],
    ];

    // The hub's signed answer.
    $this->answer = function (AgentTurn $turn, array $body): TestResponse {
        $json = json_encode(['turn_id' => $turn->id, 'status' => 'done', ...$body]);

        return $this->call('POST', '/agent/callback', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_KLOK_SIGNATURE' => 'sha256='.hash_hmac('sha256', $json, 'klokapp_testkey'),
        ], $json);
    };
});

it('sends the question to the hub with the person, a one-turn key and the farm instructions', function () {
    [$turn] = ($this->ask)($this->manager);

    $body = end($this->sent);
    expect($body['scope'])->toBe('khamar')
        ->and($body['user']['id'])->toBe((string) $this->manager->id)
        ->and($body['user']['kind'])->toBe('team')
        ->and($body['messages'][0])->toBe(['role' => 'user', 'text' => 'aj biddut bill 1250 dilam nogod'])
        ->and($body['mcp']['token'])->toStartWith('kagent_')
        ->and($body['mcp']['url'])->toEndWith('/mcp')
        ->and($body['callback'])->toEndWith('/agent/callback')
        ->and($body['instructions'])->toContain('DRAFT')->toContain($this->manager->name)->toContain('মোমো');

    // Only the hash of the key is kept.
    expect($turn->token_hash)->toBe(hash('sha256', $body['mcp']['token']));
    Http::assertSent(fn (HttpRequest $r) => $r->hasHeader('Authorization', 'Bearer klokapp_testkey'));
});

it('calls the owner "owner" and his team "team"', function () {
    ($this->ask)($this->owner);
    expect(end($this->sent)['user']['kind'])->toBe('owner');
});

it('makes a draft, never an entry, when the AI asks to book', function () {
    [, $token] = ($this->ask)($this->manager);
    $before = JournalEntry::query()->count();

    $result = ($this->tool)($token, 'add_entry', ($this->expense)())->assertOk()->json('result.structuredContent');

    expect($result['saved'])->toBeFalse()
        ->and($result['preview']['amount'])->toEqual(1250)
        ->and($result['preview']['type'])->toBe('expense')
        ->and(JournalEntry::query()->count())->toBe($before);

    $draft = AgentDraft::query()->findOrFail($result['draft_id']);
    expect($draft->status)->toBe('pending')->and($draft->user_id)->toBe($this->manager->id);
});

it('refuses in the draft what the form would refuse', function () {
    [, $token] = ($this->ask)($this->manager);
    $bad = ($this->expense)();
    $bad['lines'][0]['account_id'] = ($this->account)('1100')->id; // a money place, not an expense

    $response = ($this->tool)($token, 'add_entry', $bad)->assertOk();
    expect($response->json('result.isError'))->toBeTrue();
    expect(AgentDraft::query()->count())->toBe(0);
});

it('lets the AI do only what the person may: a daily-entry login cannot draft money entries', function () {
    $daily = User::factory()->create(['role' => Role::Entry]);
    [, $token] = ($this->ask)($daily);

    $response = ($this->tool)($token, 'add_entry', ($this->expense)())->assertOk();
    expect($response->json('result.isError'))->toBeTrue()
        ->and($response->json('result.content.0.text'))->toContain('post-entries');
});

it('books the draft only on the person\'s tap, marked as made by the assistant', function () {
    [$turn, $token] = ($this->ask)($this->manager);
    $draftId = ($this->tool)($token, 'add_entry', ($this->expense)())->json('result.structuredContent.draft_id');
    ($this->answer)($turn, ['reply' => 'একটি খরচের স্লিপ বানালাম, দেখে রাখুন।', 'drafts' => [$draftId]])->assertOk();

    $this->actingAs($this->manager)->postJson("/agent/drafts/{$draftId}/confirm")->assertOk();

    $entry = JournalEntry::query()->latest('id')->firstOrFail();
    expect($entry->via)->toBe('agent')
        ->and($entry->agent_draft_id)->toBe($draftId)
        ->and($entry->created_by)->toBe($this->manager->id)
        ->and($entry->lines->sum('debit'))->toBe(125000);

    // The entry's page says it came from the assistant.
    $this->actingAs($this->manager)->get("/entries/{$entry->id}")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('entry.via', 'agent'));

    // A second tap books nothing more.
    $this->actingAs($this->manager)->postJson("/agent/drafts/{$draftId}/confirm")->assertStatus(422);
    expect(JournalEntry::query()->where('agent_draft_id', $draftId)->count())->toBe(1);
});

it('never lets someone else confirm a person\'s slip', function () {
    [, $token] = ($this->ask)($this->manager);
    $draftId = ($this->tool)($token, 'add_entry', ($this->expense)())->json('result.structuredContent.draft_id');

    $this->actingAs($this->owner)->postJson("/agent/drafts/{$draftId}/confirm")->assertNotFound();
    expect(JournalEntry::query()->where('agent_draft_id', $draftId)->exists())->toBeFalse();
});

it('takes a saved slip back by a reversal within 30 minutes, then only with the reverse right', function () {
    [, $token] = ($this->ask)($this->manager);
    $draftId = ($this->tool)($token, 'add_entry', ($this->expense)())->json('result.structuredContent.draft_id');
    $this->actingAs($this->manager)->postJson("/agent/drafts/{$draftId}/confirm")->assertOk();
    $entry = JournalEntry::query()->where('agent_draft_id', $draftId)->firstOrFail();

    Date::setTestNow(now()->addMinutes(31));
    $this->actingAs($this->manager)->postJson("/agent/drafts/{$draftId}/undo")->assertStatus(422);

    Date::setTestNow(now()->subMinutes(10));
    $this->actingAs($this->manager)->postJson("/agent/drafts/{$draftId}/undo")->assertOk();

    expect($entry->fresh()->reversed_by_id)->not->toBeNull()
        ->and(JournalEntry::query()->whereKey($entry->id)->exists())->toBeTrue()
        ->and(AgentDraft::query()->find($draftId)->status)->toBe('undone');
});

it('puts a discarded slip aside without booking', function () {
    [, $token] = ($this->ask)($this->manager);
    $draftId = ($this->tool)($token, 'add_entry', ($this->expense)())->json('result.structuredContent.draft_id');

    $this->actingAs($this->manager)->postJson("/agent/drafts/{$draftId}/discard")->assertOk();
    $this->actingAs($this->manager)->postJson("/agent/drafts/{$draftId}/confirm")->assertStatus(422);
    expect(JournalEntry::query()->where('agent_draft_id', $draftId)->exists())->toBeFalse();
});

it('drafts stock bought by kg and books it into stock on the tap', function () {
    $item = Item::query()->firstOrFail();
    [, $token] = ($this->ask)($this->manager, '3 bosta vushi 4200 nogod');
    $qty = (float) $item->qty_on_hand;

    $draftId = ($this->tool)($token, 'add_stock_movement', [
        'mode' => 'purchase', 'item_id' => $item->id, 'qty' => 150, 'amount' => 4200,
        'settle' => 'money', 'money_account_id' => ($this->account)('1100')->id,
    ])->json('result.structuredContent.draft_id');

    expect((float) $item->fresh()->qty_on_hand)->toBe($qty);

    $this->actingAs($this->manager)->postJson("/agent/drafts/{$draftId}/confirm")->assertOk();
    expect((float) $item->fresh()->qty_on_hand)->toBe($qty + 150);
});

it('stops the turn key once the answer arrives, and refuses a wrong signature', function () {
    [$turn, $token] = ($this->ask)($this->manager);

    $this->call('POST', '/agent/callback', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_KLOK_SIGNATURE' => 'sha256=wrong'], json_encode(['turn_id' => $turn->id, 'status' => 'done']))
        ->assertStatus(401);

    ($this->answer)($turn, ['reply' => "কোন খাতে?\nCHOICES: বিদ্যুৎ | মজুরি"])->assertOk();
    ($this->answer)($turn, ['reply' => 'twice'])->assertOk(); // the same answer twice is kept once

    ($this->tool)($token, 'list_accounts')->assertStatus(401);

    $state = $this->actingAs($this->manager)->getJson('/agent/chat')->assertOk()->json();
    $last = end($state['messages']);
    expect($last['text'])->toBe('কোন খাতে?')->and($last['choices'])->toBe(['বিদ্যুৎ', 'মজুরি'])
        ->and(AgentMessage::query()->where('role', 'assistant')->count())->toBe(1);
});

it('says why and what to do when Klok is not connected', function () {
    config(['khamar.agent.key' => null]);

    $state = $this->actingAs($this->manager)->postJson('/agent/messages', ['text' => 'hello'])->assertOk()->json();

    expect($state['connected'])->toBeFalse()
        ->and(end($state['messages'])['text'])->toContain('KLOK_APP_KEY');
    expect(AgentTurn::query()->firstOrFail()->status)->toBe('failed');
});

it('takes one question at a time per person', function () {
    ($this->ask)($this->manager);
    $this->actingAs($this->manager)->postJson('/agent/messages', ['text' => 'arekta'])->assertStatus(409);
});

it('tells a question with no answer as failed, with what to do', function () {
    Http::fake(['hub.test/api/app-agent/turns/*' => Http::response([], 404), 'hub.test/*' => Http::response([], 202)]);
    $this->actingAs($this->manager)->postJson('/agent/messages', ['text' => 'hello'])->assertOk();

    // Opus may take five minutes on a big job: still waiting then.
    Date::setTestNow(now()->addMinutes(5));
    expect($this->actingAs($this->manager)->getJson('/agent/chat')->assertOk()->json('waiting'))->toBeTrue();

    Date::setTestNow(now()->addMinutes(2));
    $state = $this->actingAs($this->manager)->getJson('/agent/chat')->assertOk()->json();

    expect($state['waiting'])->toBeFalse()->and(end($state['messages'])['text'])->toContain('মোমো সময়মতো উত্তর দিতে পারেনি')
        ->and(end($state['messages'])['text'])->not->toContain('Klok');
});

it('keeps a sent photo for the person and attaches it to the entry the slip books', function () {
    $this->actingAs($this->manager)->post('/agent/messages', [
        'text' => 'memo',
        'images' => [UploadedFile::fake()->image('memo.jpg', 800, 600)],
    ], ['Accept' => 'application/json'])->assertOk();
    $turn = AgentTurn::query()->firstOrFail();
    $body = end($this->sent);
    expect($body['images'])->toHaveCount(1)->and($body['images'][0]['b64'])->not->toBeEmpty();

    $draftId = ($this->tool)($body['mcp']['token'], 'add_entry', ($this->expense)())->json('result.structuredContent.draft_id');
    ($this->answer)($turn, ['reply' => 'স্লিপ', 'drafts' => [$draftId]]);
    $this->actingAs($this->manager)->postJson("/agent/drafts/{$draftId}/confirm")->assertOk();

    expect(JournalEntry::query()->where('agent_draft_id', $draftId)->firstOrFail()->attachments)->toHaveCount(1);

    $message = AgentMessage::query()->where('role', 'user')->firstOrFail();
    $this->actingAs($this->manager)->get("/agent/images/{$message->id}/0")->assertOk();
    $this->actingAs($this->owner)->get("/agent/images/{$message->id}/0")->assertNotFound();
});

it('shows the memo again on a follow-up and attaches it to the slip made then', function () {
    $this->actingAs($this->manager)->post('/agent/messages', [
        'text' => 'ei memo ta likho',
        'images' => [UploadedFile::fake()->image('memo.jpg', 800, 600), UploadedFile::fake()->image('memo2.jpg', 800, 600)],
    ], ['Accept' => 'application/json'])->assertOk();
    ($this->answer)(AgentTurn::query()->firstOrFail(), ['reply' => 'নগদে, না বাকিতে?'])->assertOk();

    // The follow-up has no photo of its own, yet Momo gets the memo again and is told so.
    [$turn, $token] = ($this->ask)($this->manager, 'nogode');
    $body = end($this->sent);
    expect($body['images'])->toHaveCount(2)
        ->and(collect($body['messages'])->last()['text'])->toStartWith('(The attached photos are the ones they sent earlier');

    $draftId = ($this->tool)($token, 'add_entry', ($this->expense)())->json('result.structuredContent.draft_id');
    ($this->answer)($turn, ['reply' => 'স্লিপ', 'drafts' => [$draftId]])->assertOk();
    $this->actingAs($this->manager)->postJson("/agent/drafts/{$draftId}/confirm")->assertOk();

    expect(JournalEntry::query()->where('agent_draft_id', $draftId)->firstOrFail()->attachments)->toHaveCount(2);
});

it('attaches to a slip only the memo photos it names, when several were sent', function () {
    $this->actingAs($this->manager)->post('/agent/messages', [
        'text' => 'ei 3 ta memo likho',
        'images' => [UploadedFile::fake()->image('a.jpg', 800, 600), UploadedFile::fake()->image('b.jpg', 800, 600), UploadedFile::fake()->image('c.jpg', 800, 600)],
    ], ['Accept' => 'application/json'])->assertOk();
    $turn = AgentTurn::query()->firstOrFail();
    $body = end($this->sent);
    expect(collect($body['messages'])->last()['text'])->toStartWith('(3 photos, numbered 1 to 3');

    $draftId = ($this->tool)($body['mcp']['token'], 'add_entry', ($this->expense)() + ['photos' => [2]])->json('result.structuredContent.draft_id');
    expect(AgentDraft::query()->findOrFail($draftId)->preview['photos'])->toBe([2]);
    ($this->answer)($turn, ['reply' => 'স্লিপ', 'drafts' => [$draftId]]);
    $this->actingAs($this->manager)->postJson("/agent/drafts/{$draftId}/confirm")->assertOk();

    $files = JournalEntry::query()->where('agent_draft_id', $draftId)->firstOrFail()->attachments;
    expect($files)->toHaveCount(1)->and($files->first()->original_name)->toBe('chat-photo-2.jpg');
});

it('gives no chat to an investor-only login', function () {
    $investor = User::factory()->create(['role' => Role::Investor]);
    $this->actingAs($investor)->getJson('/agent/chat')->assertForbidden();
});

it('still books Klok\'s own token calls directly, marked as Klok', function () {
    [, $plain] = KlokToken::issue($this->owner);
    $this->withToken($plain)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => 'add_entry', 'arguments' => ($this->expense)()],
    ])->assertOk();

    expect(JournalEntry::query()->latest('id')->firstOrFail()->via)->toBe('klok');
});

// --- The app's other forms (app_action) ---------------------------------------------------

function formCatalog(): array
{
    return [
        'reminder_add' => [
            'method' => 'POST', 'route' => 'reminders.store', 'params' => [], 'label' => 'মনে করিয়ে দেওয়া',
            'does' => 'A reminder.', 'fields' => ['title' => 'required', 'due_at' => 'required', 'repeat' => 'required'],
        ],
        'entry_cancel' => [
            'method' => 'POST', 'route' => 'entries.reverse', 'params' => ['entry' => 'entry id'], 'label' => 'এন্ট্রি বাতিল',
            'does' => 'Cancels an entry by a reversal.', 'fields' => ['reason' => 'required', 'date' => 'required'],
        ],
    ];
}

it('does one of the app\'s own forms as a draft, and only on the tap', function () {
    config(['agent_actions' => formCatalog()]);
    [, $token] = ($this->ask)($this->manager, 'kal sokal 8 tay tika dite mone koriyo');

    $listed = ($this->tool)($token, 'list_app_actions')->json('result.structuredContent.actions');
    expect(collect($listed)->pluck('action')->all())->toBe(['reminder_add']); // a manager may not cancel entries

    $args = ['action' => 'reminder_add', 'fields' => ['title' => 'টিকা দেওয়া', 'due_at' => '2026-12-11 08:00', 'repeat' => 'none']];
    $result = ($this->tool)($token, 'app_action', $args)->json('result.structuredContent');

    expect($result['saved'])->toBeFalse()->and($result['preview']['label'])->toBe('মনে করিয়ে দেওয়া')
        ->and(Reminder::query()->count())->toBe(0);

    $this->actingAs($this->manager)->postJson("/agent/drafts/{$result['draft_id']}/confirm")->assertOk();
    $reminder = Reminder::query()->sole();
    expect($reminder->title)->toBe('টিকা দেওয়া')->and($reminder->created_by)->toBe($this->manager->id);
});

it('gives back the form\'s own refusal for a wrong field', function () {
    config(['agent_actions' => formCatalog()]);
    [, $token] = ($this->ask)($this->manager);

    $response = ($this->tool)($token, 'app_action', ['action' => 'reminder_add', 'fields' => ['title' => 'x']])->assertOk();
    expect($response->json('result.isError'))->toBeTrue()
        ->and($response->json('result.content.0.text'))->toContain('fields.due_at');
});

it('keeps a form the person\'s role may not use closed, even when asked by name', function () {
    config(['agent_actions' => formCatalog()]);
    [$turn, $token] = ($this->ask)($this->manager);
    $draftId = ($this->tool)($token, 'add_entry', ($this->expense)())->json('result.structuredContent.draft_id');
    $this->actingAs($this->manager)->postJson("/agent/drafts/{$draftId}/confirm")->assertOk();
    $entry = JournalEntry::query()->where('agent_draft_id', $draftId)->firstOrFail();

    $response = ($this->tool)($token, 'app_action', ['action' => 'entry_cancel', 'params' => ['entry' => $entry->id], 'fields' => ['reason' => 'duibar', 'date' => '2026-12-10']])->assertOk();
    expect($response->json('result.isError'))->toBeTrue()
        ->and($response->json('result.content.0.text'))->toContain('reverse-entries');
});

it('cancels an entry for an admin by the app\'s own reversal, marked as the assistant\'s', function () {
    config(['agent_actions' => formCatalog()]);
    $this->owner->forceFill(['is_super' => false])->save(); // a plain admin: the role's own rights
    [$first, $token] = ($this->ask)($this->owner, 'biddut bill 1250 dilam');
    $draftId = ($this->tool)($token, 'add_entry', ($this->expense)())->json('result.structuredContent.draft_id');
    ($this->answer)($first, ['reply' => 'স্লিপ', 'drafts' => [$draftId]]);
    $this->actingAs($this->owner)->postJson("/agent/drafts/{$draftId}/confirm")->assertOk();
    $entry = JournalEntry::query()->where('agent_draft_id', $draftId)->firstOrFail();

    [, $token] = ($this->ask)($this->owner, 'oita batil koro');
    $cancel = ($this->tool)($token, 'app_action', ['action' => 'entry_cancel', 'params' => ['entry' => $entry->id], 'fields' => ['reason' => 'দুবার উঠেছিল', 'date' => '2026-12-10']])
        ->json('result.structuredContent');
    expect($entry->fresh()->reversed_by_id)->toBeNull();

    $this->actingAs($this->owner)->postJson("/agent/drafts/{$cancel['draft_id']}/confirm")->assertOk();
    $reversal = JournalEntry::query()->whereKey($entry->fresh()->reversed_by_id)->firstOrFail();
    expect($reversal->type)->toBe('reversal')->and($reversal->via)->toBe('agent');
});

// --- Notifications, team and safety (owner, 10 Dec) -----------------------------------------

it('puts the answer on the phone\'s notification bar, unless the person is looking at the chat', function () {
    [$turn] = ($this->ask)($this->manager);
    ($this->answer)($turn, ['reply' => "মাসে খরচ ৳১২,০০০\nCHOICES: খাতা | রিপোর্ট"])->assertOk();

    $note = AppNotification::query()->where('user_id', $this->manager->id)->sole();
    expect($note->title)->toBe('মোমো উত্তর দিয়েছে')
        ->and($note->body)->toBe('মাসে খরচ ৳১২,০০০')
        ->and($note->url)->toBe('/dashboard?agent=1');

    [$second] = ($this->ask)($this->manager, 'arekta');
    $this->actingAs($this->manager)->getJson('/agent/chat?open=1')->assertOk();
    ($this->answer)($second, ['reply' => 'ok'])->assertOk();
    expect(AppNotification::query()->where('user_id', $this->manager->id)->count())->toBe(1);
});

it('tells an admin who is signed in and who keeps failing to sign in, and throws a session out on the tap', function () {
    $this->owner->forceFill(['is_super' => false])->save();
    foreach (range(1, 5) as $i) {
        AuditLog::query()->create(['action' => 'login_failed', 'ip' => '203.0.113.9', 'new_values' => ['email' => 'owner@x.test'], 'created_at' => now()]);
    }
    DB::table('sessions')->insert([
        'id' => 'stranger-session-id', 'user_id' => $this->manager->id, 'ip_address' => '203.0.113.9',
        'user_agent' => 'python-requests/2.31', 'payload' => '', 'last_activity' => now()->getTimestamp(),
    ]);

    [, $token] = ($this->ask)($this->owner, 'keu hacker kina dekho');
    $seen = ($this->tool)($token, 'team_and_security')->json('result.structuredContent');

    expect(collect($seen['team'])->pluck('name'))->toContain($this->manager->name)
        ->and($seen['warnings'][0])->toContain('5 failed sign-ins from 203.0.113.9')
        ->and(json_encode($seen))->not->toContain('stranger-session-id');
    $open = collect($seen['open_sessions'])->firstWhere('ip', '203.0.113.9');
    expect($open['device'])->toBe('other, a script or bot');

    $draft = ($this->tool)($token, 'end_session', ['session' => $open['session'], 'reason' => 'অচেনা ডিভাইস'])->json('result.structuredContent');
    expect(DB::table('sessions')->where('id', 'stranger-session-id')->exists())->toBeTrue();

    $this->actingAs($this->owner)->postJson("/agent/drafts/{$draft['draft_id']}/confirm")->assertOk();
    expect(DB::table('sessions')->where('id', 'stranger-session-id')->exists())->toBeFalse()
        ->and(AuditLog::query()->where('action', 'session_ended')->exists())->toBeTrue();
});

it('keeps the team and sign-ins from a role that may not read the audit log', function () {
    [, $token] = ($this->ask)($this->manager);
    $response = ($this->tool)($token, 'team_and_security')->assertOk();
    expect($response->json('result.isError'))->toBeTrue();
});

// --- Problems reported to Klok (owner, 10 Dec: "bug ... chat e dile ... Klok ke janabe Klok seta fix korbe") ----------

it('reports a problem to Klok only on the tap, and tells the person when Klok has fixed it', function () {
    [$turn, $token] = ($this->ask)($this->manager, 'khoroch rakhte gele error ashe');

    $draft = ($this->tool)($token, 'report_problem', [
        'title' => 'খরচ রাখতে গেলে error', 'what_happened' => 'রাখুন চাপলে লাল error আসে',
        'page' => '/entries/create', 'error_text' => 'Server Error 500',
    ])->json('result.structuredContent');
    Http::assertNotSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/api/app-agent/problems'));
    expect(AgentProblem::query()->count())->toBe(0);

    ($this->answer)($turn, ['reply' => 'স্লিপ বানালাম', 'drafts' => [$draft['draft_id']]]);
    $this->actingAs($this->manager)->postJson("/agent/drafts/{$draft['draft_id']}/confirm")->assertOk();

    $problem = AgentProblem::query()->sole();
    expect($problem->status)->toBe('sent')->and($problem->problem_id)->toBe(42);
    Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/api/app-agent/problems')
        && $r['scope'] === 'khamar' && $r['ref'] === $problem->id && $r['errors'][0] === 'Server Error 500'
        && str_ends_with($r['hook'], '/agent/problem') && $r['reporter']['id'] === (string) $this->manager->id);

    $json = json_encode(['problem_id' => 42, 'status' => 'fixed', 'note' => 'রাখুন এখন কাজ করে', 'ref' => $problem->id]);
    $this->call('POST', '/agent/problem', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_KLOK_SIGNATURE' => 'sha256=wrong'], $json)->assertStatus(401);
    $this->call('POST', '/agent/problem', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_KLOK_SIGNATURE' => 'sha256='.hash_hmac('sha256', $json, 'klokapp_testkey')], $json)->assertOk();

    expect($problem->fresh()->status)->toBe('fixed');
    $note = AgentMessage::query()->where('user_id', $this->manager->id)->where('role', 'note')->latest('id')->first();
    expect($note->text)->toContain('ঠিক হয়েছে')->toContain('রাখুন এখন কাজ করে');
    expect(AppNotification::query()->where('user_id', $this->manager->id)->where('tag', 'agent-problem-'.$problem->id)->exists())->toBeTrue();
});

it('sends a swiped reply with the earlier message quoted, so the AI acts on that one only', function () {
    [$turn] = ($this->ask)($this->manager, 'aj 20 liter dudh becha holo');
    ($this->answer)($turn, ['reply' => "২০ লিটার দুধ বিক্রি, মোট ১,২০০ টাকা। নগদে, না বাকিতে?\nCHOICES: নগদে | বাকিতে"])->assertOk();
    $momo = AgentMessage::query()->where('role', 'assistant')->latest('id')->firstOrFail();

    $state = $this->actingAs($this->manager)->postJson('/agent/messages', ['text' => 'nogode', 'reply_to' => $momo->id])
        ->assertOk()->json();

    // The chat shows the quote over the person's words, with the choices taken off.
    expect(collect($state['messages'])->last()['reply_to'])->toBe(['id' => $momo->id, 'mine' => false, 'text' => '২০ লিটার দুধ বিক্রি, মোট ১,২০০ টাকা। নগদে, না বাকিতে?']);

    $last = collect(end($this->sent)['messages'])->last();
    expect($last['role'])->toBe('user')
        ->and($last['text'])->toStartWith('(They are replying to your earlier message: <<<২০ লিটার দুধ বিক্রি')
        ->and($last['text'])->toContain('about THAT message only')
        ->and($last['text'])->toEndWith("\n\nnogode");
});

it('takes a reply only to a message in the person\'s own chat', function () {
    $other = User::factory()->create(['role' => Role::Manager]);
    [$turn] = ($this->ask)($other, 'amar kotha');
    ($this->answer)($turn, ['reply' => 'onno kaj'])->assertOk();
    $theirs = AgentMessage::query()->where('user_id', $other->id)->where('role', 'assistant')->firstOrFail();

    $this->actingAs($this->manager)->postJson('/agent/messages', ['text' => 'ok', 'reply_to' => $theirs->id])
        ->assertUnprocessable()->assertJsonValidationErrors('reply_to');
    expect(AgentMessage::query()->where('user_id', $this->manager->id)->exists())->toBeFalse();
});

it('tells the AI what became of each earlier slip, and sends the whole working chat', function () {
    [$turn, $token] = ($this->ask)($this->manager);
    $booked = ($this->tool)($token, 'add_entry', ($this->expense)())->json('result.structuredContent.draft_id');
    $refused = ($this->tool)($token, 'add_entry', [...($this->expense)(), 'description' => 'আরেকটি বিল'])->json('result.structuredContent.draft_id');
    ($this->answer)($turn, ['reply' => 'দুটি স্লিপ বানালাম।', 'drafts' => [$booked, $refused]])->assertOk();

    $this->actingAs($this->manager)->postJson("/agent/drafts/{$booked}/confirm")->assertOk();
    $this->actingAs($this->manager)->postJson("/agent/drafts/{$refused}/discard")->assertOk();

    // A long chat: more than the old twelve lines go with the next question.
    foreach (range(1, 20) as $i) {
        AgentMessage::query()->create(['user_id' => $this->manager->id, 'conversation' => AgentMessage::currentConversation($this->manager), 'role' => 'note', 'text' => "line {$i}"]);
    }

    ($this->ask)($this->manager, 'bill ta ki rakha hoyeche?');
    $messages = collect(end($this->sent)['messages']);
    $momo = $messages->first(fn (array $m) => $m['role'] === 'assistant' && str_starts_with($m['text'], 'দুটি স্লিপ'));
    $number = JournalEntry::query()->where('agent_draft_id', $booked)->value('number');

    expect($messages->count())->toBeGreaterThan(20)
        ->and($momo['text'])->toContain("[What became of this answer's slips:")
        ->and($momo['text'])->toContain("DONE, confirmed by the person: number {$number}")
        ->and($momo['text'])->toContain('the person said no: not done')
        ->and(end($this->sent)['instructions'])->toContain('never say it still waits for a tap');
});

it('keeps the page\'s own message on a slip it books, and a refusal as FAILED', function () {
    config(['agent_actions' => formCatalog()]);
    [$turn, $token] = ($this->ask)($this->manager, 'kal sokal 8 tay tika dite mone koriyo');
    $id = ($this->tool)($token, 'app_action', ['action' => 'reminder_add', 'fields' => ['title' => 'টিকা দেওয়া', 'due_at' => '2026-12-11 08:00', 'repeat' => 'none']])
        ->json('result.structuredContent.draft_id');

    $this->actingAs($this->manager)->postJson("/agent/drafts/{$id}/confirm")->assertOk();
    expect(AgentDraft::query()->findOrFail($id)->result['message'] ?? null)->not->toBeNull();

    $failed = AgentDraft::query()->findOrFail($id)->replicate()->forceFill(['id' => (string) Str::ulid(), 'status' => 'pending', 'result' => ['error' => 'তারিখ ভুল']]);
    $failed->save();
    expect(KlokHub::slipsNote([$failed->id], collect([$failed->id => $failed])))->toContain('FAILED when tapped: তারিখ ভুল');
});
