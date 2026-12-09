<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * One question sent from the assistant chat to Klok's hub. It carries a key for this turn only
 * (kagent_…, only its hash kept) with which the AI reads the books on /mcp as the user who
 * asked, with that user's rights, and makes drafts instead of entries. The key stops working
 * when the answer comes back or after ten minutes.
 *
 * @property string $id
 * @property int $user_id
 * @property string $status queued, done, failed, busy
 * @property string $token_hash
 * @property CarbonImmutable $token_expires_at
 * @property array<string, mixed>|null $engine
 * @property array{why?: string, fix?: string}|null $error
 * @property CarbonImmutable|null $finished_at
 * @property CarbonImmutable|null $created_at
 * @property-read User $user
 */
#[Fillable(['user_id', 'status', 'token_hash', 'token_expires_at', 'engine', 'error', 'finished_at'])]
class AgentTurn extends Model
{
    use HasUuids;

    public const TOKEN_MINUTES = 10;

    protected function casts(): array
    {
        return [
            'token_expires_at' => 'datetime',
            'finished_at' => 'datetime',
            'engine' => 'array',
            'error' => 'array',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * A new turn for the user and its key in plain text, which is never stored.
     *
     * @return array{0: self, 1: string}
     */
    public static function start(User $user): array
    {
        $plain = 'kagent_'.Str::random(48);
        $turn = static::query()->create([
            'user_id' => $user->id,
            'status' => 'queued',
            'token_hash' => hash('sha256', $plain),
            'token_expires_at' => now()->addMinutes(self::TOKEN_MINUTES),
        ]);

        return [$turn, $plain];
    }

    /** The turn a kagent_ key belongs to, while it may still be used. */
    public static function findByToken(string $plain): ?self
    {
        if (! str_starts_with($plain, 'kagent_')) {
            return null;
        }

        return static::query()
            ->where('token_hash', hash('sha256', $plain))
            ->where('status', 'queued')
            ->where('token_expires_at', '>', now())
            ->with('user')
            ->first();
    }

    public function isOpen(): bool
    {
        return $this->status === 'queued';
    }

    /**
     * @param  array{why?: string, fix?: string}|null  $error
     * @param  array<string, mixed>|null  $engine
     */
    public function finish(string $status, ?array $error = null, ?array $engine = null): void
    {
        $this->forceFill([
            'status' => $status,
            'error' => $error,
            'engine' => $engine ?? $this->engine,
            'finished_at' => now(),
            // The key dies with the turn.
            'token_expires_at' => now(),
        ])->save();
    }
}
