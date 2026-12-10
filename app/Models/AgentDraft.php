<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Something the assistant wants to book, shown to the user as a slip. Its arguments were checked
 * exactly as the real save would check them (the save was run and rolled back), and it is booked
 * only when the same user taps confirm. A saved draft remembers its entry, for undo.
 *
 * @property string $id
 * @property int $user_id
 * @property string $turn_id
 * @property string $tool
 * @property array<string, mixed> $args
 * @property array<string, mixed> $preview
 * @property string $status pending, saved, discarded, undone
 * @property array<string, mixed>|null $result
 * @property int|null $journal_entry_id
 * @property CarbonImmutable|null $saved_at
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $created_at
 * @property-read JournalEntry|null $entry
 */
#[Fillable(['user_id', 'turn_id', 'tool', 'args', 'preview', 'status', 'result', 'journal_entry_id', 'saved_at', 'expires_at'])]
class AgentDraft extends Model
{
    use HasUlids;

    /** A slip waits this long for its tap. */
    public const HOURS = 24;

    /** The person who saved it may take it back this long without the reverse-entries right. */
    public const UNDO_MINUTES = 30;

    protected function casts(): array
    {
        return [
            'args' => 'array',
            'preview' => 'array',
            'result' => 'array',
            'saved_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<JournalEntry, $this> */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }

    public function isPending(): bool
    {
        return $this->status === 'pending' && $this->expires_at->isFuture();
    }
}
