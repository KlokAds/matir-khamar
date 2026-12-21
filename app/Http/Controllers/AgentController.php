<?php

namespace App\Http\Controllers;

use App\Agent\DraftFailed;
use App\Agent\EntrySource;
use App\Agent\KlokHub;
use App\Mcp\Servers\KlokServer;
use App\Mcp\Tools\KlokTool;
use App\Mcp\Tools\KlokToolError;
use App\Models\AgentDraft;
use App\Models\AgentMessage;
use App\Models\AgentProblem;
use App\Models\AgentTurn;
use App\Models\Attachment;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\Ledger;
use App\Services\PushSender;
use App\Support\Tr;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * The assistant chat behind the AI button. The person writes or sends photos; the question goes
 * to Klok's hub with a key for this turn only; the answer comes back on callback() with the
 * drafts the AI made. Nothing is booked until the person taps confirm on a slip, and what is
 * booked can be taken back (a reversal, never a delete).
 */
class AgentController extends Controller
{
    private const VIEWING = 'agent-viewing:';

    /** Who gets the chat: anyone who keeps or reads the books; not an investor-only login. */
    public static function allowed(?User $user): bool
    {
        return $user !== null && ($user->hasAbility('view-reports') || $user->hasAbility('post-daily') || $user->hasAbility('post-entries'));
    }

    public function show(Request $request, KlokHub $hub): JsonResponse
    {
        $user = $this->user($request);
        $this->settleLateTurn($user, $hub);

        // The chat is open on a screen the person is looking at: its answers need no notification.
        if ($request->boolean('open')) {
            Cache::put(self::VIEWING.$user->id, true, now()->addSeconds(12));
        }

        return response()->json($this->state($user));
    }

    public function send(Request $request, KlokHub $hub): JsonResponse
    {
        $user = $this->user($request);
        $data = $request->validate([
            'text' => ['nullable', 'string', 'max:2000'],
            'images' => ['nullable', 'array', 'max:4'],
            'images.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:8192'],
            'page' => ['nullable', 'string', 'max:255'],
            'reply_to' => ['nullable', 'integer'],
        ]);
        $text = trim((string) ($data['text'] ?? ''));
        $replyTo = $this->replyTo($user, $data['reply_to'] ?? null);

        if ($text === '' && empty($data['images'])) {
            throw ValidationException::withMessages(['text' => __('কিছু লিখুন বা ছবি দিন।')]);
        }

        $this->settleLateTurn($user, $hub);

        if (AgentTurn::query()->where('user_id', $user->id)->where('status', 'queued')->exists()) {
            return response()->json(['error' => [
                'why' => __('আগের প্রশ্নের উত্তর এখনো আসছে।'),
                'fix' => __('উত্তর এলে আবার লিখুন।'),
            ]], 409);
        }

        /** @var list<UploadedFile> $files */
        $files = $data['images'] ?? [];
        $images = array_map(
            fn (UploadedFile $file) => $file->storeAs('agent/'.now()->format('Y/m'), Str::random(40).'.'.$file->extension(), 'local'),
            $files,
        );

        [$turn, $plain] = AgentTurn::start($user);

        $question = AgentMessage::query()->create([
            'user_id' => $user->id,
            'conversation' => AgentMessage::currentConversation($user),
            'turn_id' => $turn->id,
            'role' => 'user',
            'text' => $text,
            'images' => $images ?: null,
            'page' => $data['page'] ?? null,
            'reply_to' => $replyTo,
        ]);

        if (($error = $hub->send($turn, $plain, $user, $question)) !== null) {
            $turn->finish('failed', $error);
            $this->note($user, $turn->id, $error['why'].' '.$error['fix']);
        }

        return response()->json($this->state($user));
    }

    /**
     * The earlier message a swipe picked (owner 10 Dec: "ze message ke ami reply kore ok ba oi change message ba
     * instruction dibo otai kaj korbe"). Only this person's own chat; its words come from here, not the phone.
     *
     * @return array{id: int, mine: bool, text: string}|null
     */
    private function replyTo(User $user, mixed $id): ?array
    {
        if ($id === null) {
            return null;
        }

        $message = AgentMessage::query()->where('user_id', $user->id)
            ->whereIn('role', ['user', 'assistant', 'watch'])->whereKey((int) $id)->first();

        if ($message === null) {
            throw ValidationException::withMessages(['reply_to' => __('যে কথার উত্তর দিচ্ছেন সেটি আর নেই। উত্তর বাদ দিয়ে আবার লিখুন।')]);
        }

        return [
            'id' => $message->id,
            'mine' => $message->role === 'user',
            'text' => mb_substr($this->choices($message)[0], 0, 2000),
        ];
    }

    /** Klok's hub answers a turn (signed with this app's key). */
    public function callback(Request $request, KlokHub $hub): JsonResponse
    {
        if (! $hub->signedBy($request->getContent(), $request->header('X-Klok-Signature'))) {
            return response()->json(['error' => 'bad signature'], 401);
        }

        $data = $request->validate([
            'turn_id' => ['required', 'uuid'],
            'status' => ['required', 'in:done,failed,busy'],
            'reply' => ['nullable', 'string', 'max:20000'],
            'drafts' => ['nullable', 'array', 'max:20'],
            'drafts.*' => ['string', 'max:40'],
            'engine' => ['nullable', 'array'],
            'error' => ['nullable', 'array'],
        ]);

        $turn = AgentTurn::query()->whereKey((string) $data['turn_id'])->first();

        if ($turn === null) {
            return response()->json(['error' => 'unknown turn'], 404);
        }

        $this->applyAnswer($turn, $data);

        return response()->json(['ok' => true]);
    }

    /** Klok's answer on a reported problem (signed with this app's key): the person hears it in the chat and the bell. */
    public function problem(Request $request, KlokHub $hub): JsonResponse
    {
        if (! $hub->signedBy($request->getContent(), $request->header('X-Klok-Signature'))) {
            return response()->json(['error' => 'bad signature'], 401);
        }

        $data = $request->validate([
            'ref' => ['required', 'string', 'max:40'],
            'status' => ['required', 'in:fixed,wont_fix,needs_owner'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);
        $problem = AgentProblem::query()->with('user')->whereKey((string) $data['ref'])->first();

        if ($problem === null) {
            return response()->json(['error' => 'unknown report'], 404);
        }

        if ($problem->status === $data['status'] && $problem->note === ($data['note'] ?? null)) {
            return response()->json(['ok' => true]);    // told already
        }

        $problem->forceFill(['status' => $data['status'], 'note' => $data['note'] ?? null])->save();
        $user = $problem->user;
        $locale = app()->getLocale();
        app()->setLocale($user->locale === 'en' ? 'en' : 'bn');

        try {
            $title = match ($data['status']) {
                'fixed' => __('আপনার জানানো সমস্যা ঠিক হয়েছে: “:title”', ['title' => $problem->title]),
                'wont_fix' => __('আপনার জানানো সমস্যা নিয়ে Klok-এর উত্তর: “:title”', ['title' => $problem->title]),
                default => __('আপনার জানানো সমস্যাটি মালিক দেখবেন: “:title”', ['title' => $problem->title]),
            };
            $this->note($user, null, trim($title.' '.($data['note'] ?? '')));
            app(PushSender::class)->toUsers([$user], ['title' => __('মোমো').': '.$title, 'body' => (string) ($data['note'] ?? ''), 'url' => '/dashboard?agent=1', 'tag' => 'agent-problem-'.$problem->id]);
        } catch (Throwable $e) {
            report($e);
        } finally {
            app()->setLocale($locale);
        }

        return response()->json(['ok' => true]);
    }

    /** "নতুন কথা": the next question starts without the earlier lines. */
    public function fresh(Request $request): JsonResponse
    {
        $user = $this->user($request);

        AgentMessage::query()->create([
            'user_id' => $user->id,
            'conversation' => AgentMessage::currentConversation($user) + 1,
            'role' => 'note',
            'text' => __('নতুন কথা শুরু হলো।'),
        ]);

        return response()->json($this->state($user));
    }

    public function confirm(Request $request, AgentDraft $draft): JsonResponse
    {
        $user = $this->user($request);
        $this->ownDraft($user, $draft);

        try {
            $result = $this->book($user, $draft);
        } catch (DraftFailed $e) {
            // Nothing was booked; the slip keeps why, so the next answer knows it failed (and the person can try again).
            $draft->forceFill(['result' => ['error' => $e->getMessage()]])->save();

            throw ValidationException::withMessages(['draft' => $e->getMessage()]);
        }

        $number = $result['entry']['number'] ?? '';
        $this->note($user, $draft->turn_id, is_string($result['message'] ?? null) && $result['message'] !== '' && $number === ''
            ? __('হয়ে গেছে (মোমো দিয়ে): :message', ['message' => $result['message']])
            : __('রাখা হয়েছে :number (মোমো দিয়ে)।', ['number' => $number]));

        return response()->json($this->state($user));
    }

    /**
     * Books one pending slip as the person, in one transaction.
     *
     * @return array<string, mixed>
     */
    private function book(User $user, AgentDraft $draft): array
    {
        return DB::transaction(function () use ($user, $draft) {
            $draft = AgentDraft::query()->lockForUpdate()->findOrFail($draft->id);

            if (! $draft->isPending()) {
                throw ValidationException::withMessages(['draft' => $draft->status === 'pending'
                    ? __('এই স্লিপের সময় পার হয়ে গেছে (২৪ ঘণ্টা)। মোমোকে আবার বলুন।')
                    : __('এই স্লিপ আগেই :status।', ['status' => $this->statusLabel($draft->status)])]);
            }

            $tool = $this->tool($draft->tool);

            try {
                $result = $tool->perform($draft->args, $user, $draft->id);
            } catch (KlokToolError $e) {
                throw new DraftFailed($e->getMessage());
            }

            $entryId = $result['entry']['id'] ?? null;
            $draft->forceFill([
                'status' => 'saved',
                'result' => array_filter([
                    'number' => $result['entry']['number'] ?? null,
                    'link' => $result['entry']['link'] ?? null,
                    'cancelled' => $result['cancelled']['number'] ?? null,
                    // the page's own message ("saved, but ..."), so Momo and the person see what really happened
                    'message' => is_string($result['message'] ?? null) && $result['message'] !== '' ? $result['message'] : null,
                ]),
                'journal_entry_id' => $entryId,
                'saved_at' => now(),
            ])->save();

            if ($entryId !== null) {
                $this->attachPhotos($draft, (int) $entryId, $user);
            }

            return $result;
        });
    }

    public function discard(Request $request, AgentDraft $draft): JsonResponse
    {
        $user = $this->user($request);
        $this->ownDraft($user, $draft);

        if ($draft->status === 'pending') {
            $draft->forceFill(['status' => 'discarded'])->save();
        }

        return response()->json($this->state($user));
    }

    /** Takes a saved slip back: its entry is cancelled by a reversal (never deleted). */
    public function undo(Request $request, AgentDraft $draft, Ledger $ledger): JsonResponse
    {
        $user = $this->user($request);
        $this->ownDraft($user, $draft);

        $entry = $draft->entry;

        if ($draft->status !== 'saved' || $entry === null || ! $this->undoable($draft)) {
            throw ValidationException::withMessages(['draft' => __('এই স্লিপ ফিরিয়ে নেওয়া যায় না। ঠিক করতে মোমোকে বলুন কী বদলাতে হবে।')]);
        }

        if (! $this->canUndo($user, $draft)) {
            throw ValidationException::withMessages(['draft' => __(':minutes মিনিট পার হয়ে গেছে। এখন বাতিল করতে পারবেন যার "ভুল এন্ট্রি বাতিল" অনুমতি আছে (অ্যাডমিন), খাতা থেকে।', ['minutes' => AgentDraft::UNDO_MINUTES])]);
        }

        $reversal = DB::transaction(function () use ($draft, $entry, $ledger) {
            $reversal = EntrySource::as('agent', $draft->id, fn () => $ledger->reverse(
                $entry->load('lines'),
                $entry->date->toDateString(),
                __('মোমো দিয়ে রাখা এন্ট্রি ফিরিয়ে নেওয়া'),
            ));
            $draft->forceFill(['status' => 'undone'])->save();

            return $reversal;
        });

        $this->note($user, $draft->turn_id, __(':number ফিরিয়ে নেওয়া হয়েছে (উল্টো এন্ট্রি :reversal)।', ['number' => $entry->number, 'reversal' => $reversal->number]));

        return response()->json($this->state($user));
    }

    /** A photo the person sent, for their own chat only. */
    public function image(Request $request, AgentMessage $message, int $index): StreamedResponse
    {
        $user = $this->user($request);
        abort_unless($message->user_id === $user->id, 404);
        $path = $message->images[$index] ?? null;
        abort_unless(is_string($path) && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path);
    }

    // ---------------------------------------------------------------------------------------

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && self::allowed($user), 403);

        return $user;
    }

    private function ownDraft(User $user, AgentDraft $draft): void
    {
        abort_unless($draft->user_id === $user->id, 404);
    }

    private function tool(string $name): KlokTool
    {
        foreach (KlokServer::TOOLS as $class) {
            $tool = app($class);

            if ($tool->name() === $name) {
                return $tool;
            }
        }

        throw ValidationException::withMessages(['draft' => __('এই স্লিপের কাজটি অ্যাপে আর নেই। মোমোকে আবার বলুন।')]);
    }

    /** Slips that made one new entry can be taken back from the chat (a form without a voucher is changed in the app). */
    private function undoable(AgentDraft $draft): bool
    {
        return in_array($draft->tool, ['add_entry', 'add_stock_movement', 'app_action'], true)
            && $draft->entry !== null && $draft->entry->reversed_by_id === null;
    }

    private function canUndo(User $user, AgentDraft $draft): bool
    {
        if ($user->hasAbility('reverse-entries')) {
            return true;
        }

        return $draft->user_id === $user->id && $draft->saved_at !== null
            && $draft->saved_at->gt(now()->subMinutes(AgentDraft::UNDO_MINUTES));
    }

    /**
     * Puts the answer for a turn into the chat once, however often it arrives.
     *
     * @param  array<string, mixed>  $data
     */
    private function applyAnswer(AgentTurn $turn, array $data): void
    {
        $answer = DB::transaction(function () use ($turn, $data) {
            $turn = AgentTurn::query()->lockForUpdate()->findOrFail($turn->id);

            if (! $turn->isOpen()) {
                return null;
            }

            $error = is_array($data['error'] ?? null) ? array_filter([
                'why' => (string) ($data['error']['why'] ?? ''),
                'fix' => (string) ($data['error']['fix'] ?? ''),
            ]) : null;
            $turn->finish((string) $data['status'], $error ?: null, is_array($data['engine'] ?? null) ? $data['engine'] : null);

            // Only drafts this turn made, for this person.
            $drafts = AgentDraft::query()->where('turn_id', $turn->id)->where('user_id', $turn->user_id)
                ->whereIn('id', (array) ($data['drafts'] ?? []))->pluck('id')->all();
            $made = AgentDraft::query()->where('turn_id', $turn->id)->where('user_id', $turn->user_id)->pluck('id')->all();
            $drafts = $drafts ?: $made;

            $reply = trim((string) ($data['reply'] ?? ''));

            if ($reply === '' && $data['status'] !== 'done') {
                $reply = trim(($error['why'] ?? __('উত্তর আসেনি।')).' '.($error['fix'] ?? __('একটু পরে আবার লিখুন।')));
            }

            return AgentMessage::query()->create([
                'user_id' => $turn->user_id,
                'conversation' => AgentMessage::query()->where('turn_id', $turn->id)->value('conversation') ?? AgentMessage::currentConversation($turn->user),
                'turn_id' => $turn->id,
                'role' => $data['status'] === 'done' ? 'assistant' : 'note',
                'text' => $reply !== '' ? $reply : '…',
                'drafts' => $drafts ?: null,
            ]);
        });

        if ($answer instanceof AgentMessage) {
            $this->notify($answer);
        }
    }

    /**
     * The answer on the phone's notification bar and the bell (the owner, 10 Dec: "ai reply korle upore notification
     * asbe"), unless the person is looking at the chat right now.
     */
    private function notify(AgentMessage $answer): void
    {
        $user = $answer->user;

        if (Cache::has(self::VIEWING.$user->id)) {
            return;
        }

        $locale = app()->getLocale();
        app()->setLocale($user->locale === 'en' ? 'en' : 'bn');

        try {
            [$text] = $this->choices($answer);
            $drafts = count($answer->drafts ?? []);

            app(PushSender::class)->toUsers([$user], [
                'title' => $answer->role === 'assistant'
                    ? ($drafts > 0 ? __('মোমো :count টি স্লিপ বানিয়েছে: দেখে রাখুন', ['count' => $drafts]) : __('মোমো উত্তর দিয়েছে'))
                    : __('মোমো উত্তর দিতে পারেনি'),
                'body' => Str::limit(preg_replace('/\s+/u', ' ', $text) ?? $text, 140),
                'url' => '/dashboard?agent=1',
                'tag' => 'agent-'.$answer->turn_id,
            ]);
        } catch (Throwable $e) {
            report($e);         // a notification that could not go never loses the answer: it is in the chat
        } finally {
            app()->setLocale($locale);
        }
    }

    /** A question with no answer for too long: ask the hub, else tell why and what to do. */
    private function settleLateTurn(User $user, KlokHub $hub): void
    {
        $late = AgentTurn::query()->where('user_id', $user->id)->where('status', 'queued')
            ->where('created_at', '<', now()->subSeconds((int) config('khamar.agent.answer_seconds', 360)))
            ->get();

        foreach ($late as $turn) {
            $status = $hub->status($turn);

            if (is_array($status) && in_array($status['status'] ?? null, ['done', 'failed', 'busy'], true)) {
                $this->applyAnswer($turn, $status);

                continue;
            }

            $this->applyAnswer($turn, ['status' => 'failed', 'error' => [
                'why' => __('মোমো সময়মতো উত্তর দিতে পারেনি।'),
                'fix' => __('প্রশ্নটি আবার পাঠান। অনেক ছবি বা লম্বা তালিকা হলে কয়েক ভাগে পাঠান।'),
            ]]);
        }
    }

    private function note(User $user, ?string $turnId, string $text): void
    {
        AgentMessage::query()->create([
            'user_id' => $user->id,
            'conversation' => AgentMessage::currentConversation($user),
            'turn_id' => $turnId,
            'role' => 'note',
            'text' => $text,
        ]);
    }

    /** The turn's photos go onto the entry the slip booked, as its vouchers. */
    private function attachPhotos(AgentDraft $draft, int $entryId, User $user): void
    {
        $question = AgentMessage::query()->where('turn_id', $draft->turn_id)->where('role', 'user')->first();

        $photos = $question ? AgentMessage::photosFor($question) : [];
        // Only the memo this slip is about when Momo named it (owner 21 Dec: four memos, every slip got all four).
        $chosen = KlokTool::photoNumbers($draft->args);

        foreach ($photos as $i => $path) {
            if (($chosen !== [] && ! in_array($i + 1, $chosen, true)) || ! Storage::disk('local')->exists($path)) {
                continue;
            }

            $copy = 'vouchers/'.now()->format('Y/m').'/'.Str::random(40).'.'.pathinfo($path, PATHINFO_EXTENSION);
            Storage::disk('local')->copy($path, $copy);

            Attachment::query()->create([
                'journal_entry_id' => $entryId,
                'path' => $copy,
                'original_name' => 'chat-photo-'.($i + 1).'.'.pathinfo($path, PATHINFO_EXTENSION),
                'mime' => Storage::disk('local')->mimeType($copy) ?: 'image/jpeg',
                'size' => Storage::disk('local')->size($copy),
                'uploaded_by' => $user->id,
            ]);
        }
    }

    private function statusLabel(string $status): string
    {
        return match ($status) {
            'saved' => __('রাখা হয়েছে'),
            'discarded' => __('বাদ দেওয়া হয়েছে'),
            'undone' => __('ফিরিয়ে নেওয়া হয়েছে'),
            default => $status,
        };
    }

    /** @return array<string, mixed> */
    private function state(User $user): array
    {
        $conversation = AgentMessage::currentConversation($user);
        $messages = AgentMessage::query()->where('user_id', $user->id)->where('conversation', $conversation)
            ->latest('id')->limit(60)->get()->reverse()->values();

        $draftIds = $messages->pluck('drafts')->filter()->flatten()->all();
        $drafts = AgentDraft::query()->whereIn('id', $draftIds)->with('entry:id,reversed_by_id,number')->get()->keyBy('id');

        return [
            'connected' => app(KlokHub::class)->configured(),
            'waiting' => AgentTurn::query()->where('user_id', $user->id)->where('status', 'queued')->exists(),
            'messages' => $messages->map(function (AgentMessage $m) {
                [$text, $choices] = $this->choices($m);

                return [
                    'id' => $m->id,
                    'role' => $m->role,
                    'text' => $text,
                    'choices' => $choices,
                    'images' => collect($m->images ?? [])->keys()->map(fn (int $i) => route('agent.image', [$m->id, $i]))->all(),
                    'drafts' => $m->drafts ?? [],
                    'reply_to' => $m->reply_to,
                    'at' => $m->created_at?->toIso8601String(),
                ];
            })->all(),
            'drafts' => $drafts->map(fn (AgentDraft $d) => [
                'id' => $d->id,
                'tool' => $d->tool,
                'status' => $d->isPending() || $d->status !== 'pending' ? $d->status : 'expired',
                'preview' => $d->preview,
                // The slip's heading in the person's own language (the AI saw it in English).
                'title' => isset($d->preview['label']) ? Tr::get((string) $d->preview['label'])
                    : (isset($d->preview['type']) ? Tr::get(JournalEntry::TYPES[$d->preview['type']] ?? (string) $d->preview['type']) : null),
                'result' => $d->result,
                'link' => $d->journal_entry_id ? route('entries.show', $d->journal_entry_id) : null,
                'can_undo' => $d->status === 'saved' && $this->undoable($d) && $this->canUndo($user, $d),
            ])->all(),
        ];
    }

    /**
     * The tap buttons an answer ends with ("CHOICES: a | b | c"), taken off its text.
     *
     * @return array{0: string, 1: list<string>}
     */
    private function choices(AgentMessage $message): array
    {
        if ($message->role !== 'assistant' || ! preg_match('/\n?\s*CHOICES:\s*(.+)\s*$/u', $message->text, $m)) {
            return [$message->text, []];
        }

        $choices = array_values(array_filter(array_map('trim', explode('|', $m[1]))));

        return [rtrim(mb_substr($message->text, 0, mb_strlen($message->text) - mb_strlen($m[0]))), array_slice($choices, 0, 4)];
    }
}
