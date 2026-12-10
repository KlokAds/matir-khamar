<?php

namespace App\Models;

use App\Enums\Role;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A bearer token for Klok on /mcp. Only the SHA-256 of the token is stored.
 *
 * @property int $id
 * @property int $user_id the owner whose permissions the token carries
 * @property string $name
 * @property string $token_hash
 * @property CarbonImmutable|null $last_used_at
 * @property string|null $last_used_ip
 * @property CarbonImmutable|null $revoked_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read User $user
 */
#[Fillable(['user_id', 'name', 'token_hash', 'last_used_at', 'last_used_ip', 'revoked_at'])]
class KlokToken extends Model
{
    /** The user Klok's entries are booked by. It cannot log in (switched off, unknown password). */
    public const ASSISTANT_EMAIL = 'klok@assistant.invalid';

    protected function casts(): array
    {
        return [
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Makes a token for the owner and returns it with the plain text, which is never stored.
     *
     * @return array{0: self, 1: string}
     */
    public static function issue(User $owner, string $name = 'Klok'): array
    {
        $plain = 'klok_'.Str::random(48);
        $token = static::query()->create([
            'user_id' => $owner->id,
            'name' => $name,
            'token_hash' => hash('sha256', $plain),
        ]);

        return [$token, $plain];
    }

    public static function findActive(string $plain): ?self
    {
        if (! str_starts_with($plain, 'klok_')) {
            return null;
        }

        return static::query()
            ->where('token_hash', hash('sha256', $plain))
            ->whereNull('revoked_at')
            ->with('user')
            ->first();
    }

    /** The "Klok" user that entries made over /mcp are booked by. */
    public static function assistant(): User
    {
        $user = User::query()->where('email', self::ASSISTANT_EMAIL)->first();

        if ($user !== null) {
            return $user;
        }

        $user = new User;
        $user->forceFill([
            'name' => 'Klok',
            'email' => self::ASSISTANT_EMAIL,
            'password' => Str::random(64),
            'role' => Role::Viewer->value,
            'is_active' => false,
        ])->save();

        return $user;
    }
}
