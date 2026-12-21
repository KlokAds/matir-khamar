<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A line in a user's assistant chat: what the user wrote (with photos), the assistant's answer,
 * or a note the app itself adds (saved, undone, could not reach Klok).
 *
 * @property int $id
 * @property int $user_id
 * @property int $conversation
 * @property string|null $turn_id
 * @property string $role user, assistant or note
 * @property string $text
 * @property list<string>|null $images stored paths (local disk)
 * @property list<string>|null $drafts draft ids shown under this message
 * @property string|null $page
 * @property array{id: int, mine: bool, text: string}|null $reply_to the earlier message this one answers (swipe to reply)
 * @property CarbonImmutable|null $created_at
 */
#[Fillable(['user_id', 'conversation', 'turn_id', 'role', 'text', 'images', 'drafts', 'page', 'reply_to'])]
class AgentMessage extends Model
{
    protected function casts(): array
    {
        return ['images' => 'array', 'drafts' => 'array', 'reply_to' => 'array'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The memo photos a question is about: its own, or else the latest ones sent earlier in this chat (at most four),
     * so a follow-up ("ha, nogode") still sees the memo and the slip it books still gets it attached (owner 21 Dec:
     * "memo to attached rakhte hobe", "amake bar bar hat e likhe dite hobe?").
     *
     * @return list<string> stored paths, oldest first
     */
    public static function photosFor(self $question, int $max = 4): array
    {
        if ($question->images) {
            return array_slice($question->images, 0, $max);
        }

        $earlier = static::query()->where('user_id', $question->user_id)->where('conversation', $question->conversation)
            ->where('role', 'user')->where('id', '<', $question->id)->whereNotNull('images')
            ->where('created_at', '>=', now()->subDay())->latest('id')->first();

        return $earlier ? array_slice($earlier->images ?? [], 0, $max) : [];
    }

    /** The conversation the user is in now (a new one starts with "নতুন কথা"). */
    public static function currentConversation(User $user): int
    {
        return (int) (static::query()->where('user_id', $user->id)->max('conversation') ?? 1);
    }
}
