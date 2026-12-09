<?php

namespace App\Agent;

use App\Models\AgentMessage;
use App\Models\AgentTurn;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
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
    private const HISTORY = 12;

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
                'why' => __('সহকারী এখনো Klok-এর সাথে যুক্ত হয়নি।'),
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
                'why' => __('Klok-এর সার্ভারে পৌঁছানো গেল না।'),
                'fix' => __('একটু পরে আবার পাঠান। বারবার হলে Klok চালু আছে কি না দেখুন (hub.klokads.com)।'),
            ];
        }

        if ($response->successful()) {
            return null;
        }

        $error = $response->json('error');

        return [
            'why' => is_array($error) && isset($error['why']) ? (string) $error['why'] : __('Klok প্রশ্নটি নিল না (:status)।', ['status' => $response->status()]),
            'fix' => is_array($error) && isset($error['fix']) ? (string) $error['fix'] : __('একটু পরে আবার পাঠান। বারবার হলে অ্যাডমিনকে জানান।'),
        ];
    }

    /** @return array<string, mixed> */
    public function body(AgentTurn $turn, string $plainToken, User $user, AgentMessage $question): array
    {
        $history = AgentMessage::query()
            ->where('user_id', $user->id)
            ->where('conversation', $question->conversation)
            ->where('id', '<', $question->id)
            ->latest('id')
            ->limit(self::HISTORY)
            ->get()
            ->reverse()
            ->map(fn (AgentMessage $m) => [
                'role' => $m->role === 'user' ? 'user' : 'assistant',
                'text' => $m->role === 'note' ? "[app] {$m->text}" : $m->text,
            ])
            ->values()
            ->all();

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
            'messages' => [...$history, ['role' => 'user', 'text' => $question->text]],
            'images' => collect($question->images ?? [])->map(fn (string $path) => [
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
