<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A problem reported through Momo and sent to Klok, who fixes it; Klok's answer comes back on /agent/problem.
 *
 * @property string $id
 * @property int $user_id
 * @property string $title
 * @property string $text
 * @property string|null $page
 * @property int|null $problem_id Klok's number for it
 * @property string $status sending, sent, failed, fixed, wont_fix, needs_owner
 * @property string|null $note
 * @property CarbonImmutable|null $created_at
 * @property-read User $user
 */
#[Fillable(['user_id', 'title', 'text', 'page', 'problem_id', 'status', 'note'])]
class AgentProblem extends Model
{
    use HasUlids;

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
