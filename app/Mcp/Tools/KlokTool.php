<?php

namespace App\Mcp\Tools;

use App\Agent\EntrySource;
use App\Models\AgentDraft;
use App\Models\AgentTurn;
use App\Models\OfflineSubmission;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;

/**
 * A tool Klok uses on the farm's books. Every call is checked against the permissions of the
 * owner who holds the token (the same abilities as in Setup → Roles). Changes are made by the
 * "Klok" user, are rate limited, and can carry a request_id so a retried call never books the
 * same thing twice. Nothing is ever deleted: a wrong entry is cancelled by a reversal, as in
 * the app.
 *
 * In the in-app assistant (a chat turn's key, App\Models\AgentTurn) a change is never made here:
 * the tool runs as the asking user, the result is rolled back, and what it would book is kept as
 * a draft (App\Models\AgentDraft). The user confirms the draft in the app, which then calls
 * perform() as that user.
 *
 * Results are JSON objects. Money is in taka (BDT); dates are YYYY-MM-DD in Bangladesh time.
 */
abstract class KlokTool extends Tool
{
    /**
     * Abilities the owner needs for this tool (App\Enums\Role::ABILITIES).
     *
     * @var list<string>
     */
    protected array $abilities = ['view-reports'];

    /** Whether the tool changes the books. */
    protected bool $writes = false;

    /** Whether what it books can carry the memo photos sent in the in-app chat. */
    protected bool $attachesPhotos = false;

    /**
     * The tool's own arguments.
     *
     * @return array<string, mixed>
     */
    abstract protected function fields(JsonSchema $schema): array;

    /**
     * Do the work and return what Klok reads.
     *
     * @return array<string, mixed>
     *
     * @throws KlokToolError
     * @throws ValidationException
     */
    abstract protected function run(Request $request, User $owner): array;

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->fields($schema),
            // Owner 21 Dec 2026: four memos in one message, and every slip got all four photos.
            ...($this->attachesPhotos ? ['photos' => $schema->array()->max(10)->items($schema->integer()->min(1)->max(10))->description('In-app chat only: which of the photos sent in the chat are THIS voucher\'s memo, by number (1 = the first photo). Only those are attached when the person confirms. Give it whenever more than one photo was sent; one slip per memo. Ignored over /mcp.')] : []),
            ...($this->writes ? ['request_id' => $schema->string()->format('uuid')->description('A new UUID for this change. If the call is sent again with the same request_id, nothing is booked twice and the first result comes back.')] : []),
        ];
    }

    /**
     * Strict input schemas: unknown arguments are not part of the contract.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $array = parent::toArray();
        $array['inputSchema']['additionalProperties'] = false;

        return $array;
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $owner = request()->attributes->get('klokOwner');

        if (! $owner instanceof User) {
            return Response::error('Not signed in with a Klok token.');
        }

        $missing = array_values(array_filter($this->abilities, fn (string $ability) => ! $owner->hasAbility($ability)));

        if ($missing !== []) {
            return Response::error('The account this token belongs to may not do this (needs: '.implode(', ', $missing).').');
        }

        try {
            if (! $this->writes) {
                return Response::structured($this->run($request, $owner));
            }

            $turn = request()->attributes->get('agentTurn');

            if ($turn instanceof AgentTurn) {
                return Response::structured($this->draft($request, $owner, $turn));
            }

            $key = 'klok-mcp-write:'.$owner->id;

            if (RateLimiter::tooManyAttempts($key, 30)) {
                throw new KlokToolError('Too many changes in a minute. Wait a minute and try again.');
            }

            RateLimiter::hit($key, 60);

            $requestId = $request->validate(['request_id' => ['nullable', 'uuid']])['request_id'] ?? null;

            if ($requestId !== null && ($earlier = OfflineSubmission::query()->where('uuid', $requestId)->first()) !== null) {
                if ($earlier->user_id !== Auth::id() || $earlier->kind !== 'klok') {
                    throw new KlokToolError('This request_id was already used for something else. Send a new UUID.');
                }

                return Response::structured([...(array) ($earlier->payload['result'] ?? []), 'duplicate' => true, 'note' => 'This request_id was booked before; nothing new was booked. This is the first result.']);
            }

            $result = $this->run($request, $owner);

            if ($requestId !== null) {
                OfflineSubmission::query()->create([
                    'uuid' => $requestId,
                    'user_id' => (int) Auth::id(),
                    'kind' => 'klok',
                    'payload' => ['tool' => $this->name(), 'result' => $result],
                    'status' => 'done',
                    'journal_entry_id' => $result['entry']['id'] ?? null,
                    'recorded_at' => now(),
                ]);
            }

            return Response::structured($result);
        } catch (KlokToolError $e) {
            return Response::error($e->getMessage());
        } catch (ValidationException $e) {
            // Each refusal with the argument it is about, so Klok knows what to fix.
            return Response::error('Not booked: '.collect($e->errors())->map(fn (array $messages, string $field) => "{$field}: ".implode(' ', $messages))->implode(' | '));
        }
    }

    /**
     * The assistant's change, checked by running it and rolling it back, kept as a draft.
     *
     * @return array<string, mixed>
     *
     * @throws KlokToolError
     * @throws ValidationException
     */
    protected function draft(Request $request, User $user, AgentTurn $turn): array
    {
        if (AgentDraft::query()->where('turn_id', $turn->id)->count() >= 10) {
            throw new KlokToolError('Ten drafts for one message is the most. Show the user these first.');
        }

        // The check runs in the person's language, so the slip reads as the app does; the AI reads either.
        $locale = app()->getLocale();
        app()->setLocale($user->locale === 'en' ? 'en' : 'bn');
        DB::beginTransaction();

        try {
            $result = $this->run($request, $user);
            $args = Arr::except($request->all(), ['request_id']);
        } finally {
            DB::rollBack();
            app()->setLocale($locale);
        }

        $draft = AgentDraft::query()->create([
            'user_id' => $user->id,
            'turn_id' => $turn->id,
            'tool' => $this->name(),
            'args' => $args,
            'preview' => [...$this->preview($result), ...(self::photoNumbers($args) !== [] ? ['photos' => self::photoNumbers($args)] : [])],
            'status' => 'pending',
            'expires_at' => now()->addHours(AgentDraft::HOURS),
        ]);

        return [
            'saved' => false,
            'draft_id' => $draft->id,
            'preview' => $draft->preview,
            'next' => 'NOT saved yet. The app shows the user this draft as a slip with a confirm button; it is booked only when the user taps it. Tell the user in one or two lines what the slip will book and ask them to check it. Never say it is saved.',
        ];
    }

    /**
     * The chat photos a draft says are its memo (1 = the first), or none when it names none.
     *
     * @param  array<string, mixed>  $args
     * @return list<int>
     */
    public static function photoNumbers(array $args): array
    {
        $photos = $args['photos'] ?? null;

        if (! is_array($photos)) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map(fn ($n) => is_numeric($n) ? (int) $n : 0, $photos), fn (int $n) => $n >= 1 && $n <= 10)));
    }

    /**
     * What the user sees on the slip: the would-be voucher without the number, ids and links a
     * rolled-back booking leaves behind.
     *
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    protected function preview(array $result): array
    {
        /** @var array<string, mixed> $entry */
        $entry = $result['entry'] ?? [];

        /** @var list<array<string, mixed>> $lines */
        $lines = $entry['lines'] ?? [];

        return array_filter([
            'tool' => $this->name(),
            'type' => $entry['type'] ?? null,
            'title' => $entry['type_label'] ?? null,
            'date' => $entry['date'] ?? null,
            'description' => $entry['description'] ?? null,
            'reference' => $entry['reference'] ?? null,
            'party' => $entry['party'] ?? null,
            'amount' => $entry['amount'] ?? null,
            'lines' => array_map(fn (array $line) => Arr::only($line, ['account', 'account_type', 'cost_center', 'animal', 'debit', 'credit', 'memo']), $lines),
            'item' => isset($result['item']) ? array_filter([
                'name' => $result['item'],
                'unit' => $result['unit'] ?? null,
                'mode' => $result['mode'] ?? null,
                'before' => $result['stock_before'] ?? null,
                'after' => $result['stock_after'] ?? null,
            ]) : null,
            'cancels' => $result['cancelled']['number'] ?? null,
            'changes' => $result['changes'] ?? null,
        ], fn ($v) => $v !== null && $v !== []);
    }

    /**
     * Books a confirmed draft as the user, through the same checks as the tool itself.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     *
     * @throws KlokToolError
     * @throws ValidationException
     */
    public function perform(array $args, User $user, string $draftId): array
    {
        $missing = array_values(array_filter($this->abilities, fn (string $ability) => ! $user->hasAbility($ability)));

        if ($missing !== []) {
            throw new KlokToolError(__('আপনার রোলে এই কাজের অনুমতি নেই। যার অনুমতি আছে (অ্যাডমিন) তাকে বলুন।'));
        }

        return EntrySource::as('agent', $draftId, fn () => $this->run(new Request($args), $user));
    }

    /**
     * Taka from poisha, for reading.
     */
    protected function taka(int|float|null $poisha): float
    {
        return round(((float) $poisha) / 100, 2);
    }

    /**
     * @return array<string, mixed>
     */
    protected function pageFields(JsonSchema $schema, int $default = 20): array
    {
        return [
            'page' => $schema->integer()->min(1)->default(1)->description('Page number, starting at 1.'),
            'limit' => $schema->integer()->min(1)->max(100)->default($default)->description("Rows per page (1-100, default {$default})."),
        ];
    }

    /**
     * @return array{0: int, 1: int}
     */
    protected function paging(Request $request, int $default = 20): array
    {
        $data = $request->validate([
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return [(int) ($data['page'] ?? 1), (int) ($data['limit'] ?? $default)];
    }
}
