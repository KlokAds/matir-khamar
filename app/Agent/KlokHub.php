<?php

namespace App\Agent;

use App\Models\AgentDraft;
use App\Models\AgentMessage;
use App\Models\AgentProblem;
use App\Models\AgentTurn;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * Sends a chat turn to Klok's hub, which runs the AI the owner logged in there (one connection
 * for all his apps) and answers on /agent/callback. The hub gets the person's words, this turn's
 * photos and a key for this turn only, never a password or the app's own secrets.
 * Spec: klok-app-gateway (hub side: klok-assistant, `klok app ...`).
 */
class KlokHub
{
    /** Earlier lines sent with a question, for context. */
    /** The whole working chat goes with each question, so Momo never asks again what was already said. */
    private const HISTORY = 60;

    public function configured(): bool
    {
        return filled(config('khamar.agent.url')) && filled(config('khamar.agent.key'));
    }

    /**
     * Hands the turn to the hub. Returns null when it was taken, otherwise why and how to fix.
     *
     * @return array{why: string, fix: string}|null
     */
    public function send(AgentTurn $turn, string $plainToken, User $user, AgentMessage $question): ?array
    {
        if (! $this->configured()) {
            return [
                'why' => __('মোমো এখনো Klok-এর সাথে যুক্ত হয়নি।'),
                'fix' => __('অ্যাডমিন: Klok-এ `klok app key add khamar` চালিয়ে পাওয়া চাবি সার্ভারের .env-এ KLOK_APP_KEY ও KLOK_APP_URL=https://hub.klokads.com হিসেবে দিন।'),
            ];
        }

        try {
            $response = Http::withToken((string) config('khamar.agent.key'))
                ->acceptJson()
                ->timeout(15)
                ->post(rtrim((string) config('khamar.agent.url'), '/').'/api/app-agent/turns', $this->body($turn, $plainToken, $user, $question));
        } catch (ConnectionException) {
            return [
                'why' => __('মোমোর সার্ভারে পৌঁছানো গেল না।'),
                'fix' => __('একটু পরে আবার পাঠান। বারবার হলে অ্যাডমিনকে জানান।'),
            ];
        }

        if ($response->successful()) {
            return null;
        }

        $error = $response->json('error');

        return [
            'why' => is_array($error) && isset($error['why']) ? (string) $error['why'] : __('মোমো প্রশ্নটি নিতে পারল না (:status)।', ['status' => $response->status()]),
            'fix' => is_array($error) && isset($error['fix']) ? (string) $error['fix'] : __('একটু পরে আবার পাঠান। বারবার হলে অ্যাডমিনকে জানান।'),
        ];
    }

    /**
     * A message that answers an earlier one (swipe to reply) goes to the AI with that message quoted, so an OK or a
     * change is about that very thing and nothing else.
     */
    public static function withReply(AgentMessage $message): string
    {
        $reply = $message->reply_to;

        if ($reply === null || $reply['text'] === '') {
            return $message->text;
        }

        $who = $reply['mine'] ? 'their own earlier message' : 'your earlier message';

        return "(They are replying to {$who}: <<<{$reply['text']}>>> Their words below are about THAT message only: "
            .'an OK means do exactly what it proposed; a change changes that very thing. Do not touch other work. '
            ."Nothing is saved until they tap the slip, as always.)\n\n".$message->text;
    }

    /**
     * What became of an earlier answer's slips, so the next answer never says a booked slip still waits (owner 11 Dec,
     * from KlokOne: "erokom ki sob agent e kore rakhco na ki?").
     *
     * @param  list<string>  $ids
     * @param  Collection<string, AgentDraft>  $drafts
     */
    public static function slipsNote(array $ids, Collection $drafts): string
    {
        $lines = collect($ids)->map(fn (string $id) => $drafts->get($id))->filter()->map(function (AgentDraft $d) {
            $what = $d->tool.(isset($d->preview['label']) ? ' ('.$d->preview['label'].')' : '')
                .(isset($d->preview['description']) ? ' "'.$d->preview['description'].'"' : '');
            $result = collect($d->result ?? [])->except('link')->map(fn ($v, $k) => "{$k} {$v}")->implode(', ');

            return "- {$what}: ".match (true) {
                $d->status === 'saved' => 'DONE, confirmed by the person'.($result !== '' ? ": {$result}" : ''),
                $d->status === 'discarded' => 'the person said no: not done',
                $d->status === 'undone' => 'done, then taken back by the person: not in the books now',
                isset($d->result['error']) => 'FAILED when tapped: '.$d->result['error'],
                ! $d->isPending() => 'ran out unconfirmed: not done',
                default => 'waiting for the person to tap it',
            };
        });

        return $lines->isEmpty() ? '' : "\n\n[What became of this answer's slips:\n".$lines->implode("\n").']';
    }

    /** @return array<string, mixed> */
    public function body(AgentTurn $turn, string $plainToken, User $user, AgentMessage $question): array
    {
        $earlier = AgentMessage::query()
            ->where('user_id', $user->id)
            ->where('conversation', $question->conversation)
            ->where('id', '<', $question->id)
            ->latest('id')
            ->limit(self::HISTORY)
            ->get()
            ->reverse();
        $drafts = AgentDraft::query()->whereIn('id', $earlier->pluck('drafts')->filter()->flatten()->all())->get()->keyBy('id');

        $history = $earlier
            ->map(fn (AgentMessage $m) => [
                'role' => $m->role === 'user' ? 'user' : 'assistant',
                'text' => match (true) {
                    $m->role === 'note' => "[app] {$m->text}",
                    $m->role === 'assistant' && $m->drafts => $m->text.self::slipsNote($m->drafts, $drafts),
                    default => self::withReply($m),
                },
            ])
            ->values()
            ->all();

        $photos = AgentMessage::photosFor($question);

        return [
            'turn_id' => $turn->id,
            'scope' => 'khamar',
            'user' => [
                'id' => (string) $user->id,
                'name' => $user->name,
                'role' => $user->role,
                // The owner (super admin) or his farm team; this app has no outside clients.
                'kind' => $user->is_super ? 'owner' : 'team',
                'locale' => $user->locale === 'en' ? 'en' : 'bn',
            ],
            'page' => ['path' => $question->page],
            'instructions' => Instructions::for($user, $question->page),
            'messages' => [...$history, ['role' => 'user', 'text' => ($photos && ! $question->images
                ? '(The attached photos are the ones they sent earlier in this chat; read them again for this answer.) '
                : '').(count($photos) > 1
                ? '('.count($photos).' photos, numbered 1 to '.count($photos).' in the order attached. Each slip\'s photos field names only its own memo.) '
                : '').self::withReply($question)]],
            'images' => collect($photos)->map(fn (string $path) => [
                'mime' => Storage::disk('local')->mimeType($path) ?: 'image/jpeg',
                'b64' => base64_encode((string) Storage::disk('local')->get($path)),
            ])->all(),
            'mcp' => [
                'url' => config('khamar.agent.mcp_url') ?: url('/mcp'),
                'token' => $plainToken,
                'expires_at' => $turn->token_expires_at->toIso8601String(),
            ],
            'callback' => route('agent.callback'),
        ];
    }

    /**
     * Sends a problem the person reported through Momo to Klok, who fixes it (the owner, 10 Dec 2026). With the
     * app's own recent error lines; Klok answers on /agent/problem when it is done.
     *
     * @return array{problem_id?: int, duplicate?: bool, error?: array{why: string, fix: string}}
     */
    public function reportProblem(AgentProblem $problem, ?string $expected, ?string $screenError): array
    {
        if (! $this->configured()) {
            return ['error' => ['why' => __('মোমো এখনো Klok-এর সাথে যুক্ত হয়নি।'), 'fix' => __('অ্যাডমিন: সার্ভারের .env-এ KLOK_APP_URL ও KLOK_APP_KEY দিন।')]];
        }

        $user = $problem->user;

        try {
            $response = Http::withToken((string) config('khamar.agent.key'))->acceptJson()->timeout(15)
                ->post(rtrim((string) config('khamar.agent.url'), '/').'/api/app-agent/problems', [
                    'scope' => 'khamar',
                    'title' => $problem->title,
                    'text' => $problem->text,
                    'page' => ['path' => $problem->page],
                    'expected' => $expected,
                    'errors' => array_values(array_filter([$screenError, ...self::recentErrors()])),
                    'images' => [],
                    'app' => ['name' => config('khamar.name')],
                    'reporter' => ['kind' => $user->is_super ? 'owner' : 'team', 'id' => (string) $user->id, 'name' => $user->name],
                    'hook' => route('agent.problem'),
                    'ref' => $problem->id,
                ]);
        } catch (ConnectionException) {
            return ['error' => ['why' => __('মোমোর সার্ভারে পৌঁছানো গেল না।'), 'fix' => __('একটু পরে মোমোকে আবার বলুন।')]];
        }

        if (! $response->successful()) {
            return ['error' => ['why' => (string) ($response->json('error.why') ?? __('Klok রিপোর্টটি নিল না (:status)।', ['status' => $response->status()])),
                'fix' => (string) ($response->json('error.fix') ?? __('একটু পরে মোমোকে আবার বলুন।'))]];
        }

        $id = $response->json('problem_id');

        if (! is_numeric($id)) {
            return ['error' => ['why' => __('Klok রিপোর্টটি নিল না (:status)।', ['status' => $response->status()]), 'fix' => __('একটু পরে মোমোকে আবার বলুন।')]];
        }

        return ['problem_id' => (int) $id, 'duplicate' => $response->json('duplicate_of') !== null];
    }

    /**
     * The app's own error lines of the last half hour (first line of each, at most 10), so Klok sees what broke.
     *
     * @return list<string>
     */
    public static function recentErrors(): array
    {
        $file = storage_path('logs/laravel.log');

        if (! is_file($file)) {
            return [];
        }

        $size = (int) filesize($file);
        $handle = fopen($file, 'r');

        if ($handle === false) {
            return [];
        }

        fseek($handle, max(0, $size - 200_000));
        $tail = (string) stream_get_contents($handle);
        fclose($handle);

        $since = now()->subMinutes(30)->format('Y-m-d H:i:s');
        preg_match_all('/^\[(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\] \w+\.(ERROR|CRITICAL|ALERT|EMERGENCY): (.{0,300})/m', $tail, $m, PREG_SET_ORDER);
        $lines = [];

        foreach ($m as $hit) {
            if ($hit[1] >= $since) {
                $lines[] = "[{$hit[1]}] {$hit[3]}";
            }
        }

        return array_slice(array_values(array_unique($lines)), -10);
    }

    /** Whether a callback body was signed with this app's key. */
    public function signedBy(string $body, ?string $signature): bool
    {
        $key = (string) config('khamar.agent.key');

        if ($key === '' || $signature === null) {
            return false;
        }

        return hash_equals('sha256='.hash_hmac('sha256', $body, $key), $signature);
    }

    /**
     * Asks the hub what happened to a turn whose answer never came (the callback was lost).
     *
     * @return array<string, mixed>|null
     */
    public function status(AgentTurn $turn): ?array
    {
        if (! $this->configured()) {
            return null;
        }

        try {
            $response = Http::withToken((string) config('khamar.agent.key'))->acceptJson()->timeout(8)
                ->get(rtrim((string) config('khamar.agent.url'), '/').'/api/app-agent/turns/'.$turn->id);
        } catch (ConnectionException) {
            return null;
        }

        return $response->successful() ? (array) $response->json() : null;
    }
}
