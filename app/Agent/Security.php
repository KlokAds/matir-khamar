<?php

namespace App\Agent;

use App\Models\AuditLog;
use App\Models\KlokToken;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/**
 * Who is in the app and whether anyone looks like a stranger (the owner, 10 Dec 2026: "kotojon team member kew hacker
 * kina, log session"): the team, the logins open now, recent sign-ins, failed tries, and warnings worked out from
 * them. A session is named by a short fingerprint, never by its id (the id is as good as a password).
 */
class Security
{
    /** Failed sign-ins from one address in a week that look like someone guessing. */
    private const GUESSING = 5;

    /** @return array<string, mixed> */
    public function overview(): array
    {
        $since = CarbonImmutable::now()->subDays(7);
        $users = User::query()->where('email', '!=', KlokToken::ASSISTANT_EMAIL)->get()->keyBy('id');

        $sessions = DB::table('sessions')->whereNotNull('user_id')
            ->where('last_activity', '>', now()->subHours(24)->getTimestamp())
            ->orderByDesc('last_activity')->limit(50)->get(['id', 'user_id', 'ip_address', 'user_agent', 'last_activity']);

        $logins = AuditLog::query()->whereIn('action', ['login', 'logout'])->where('created_at', '>=', $since)
            ->latest('id')->limit(30)->get();
        $failed = AuditLog::query()->where('action', 'login_failed')->where('created_at', '>=', $since)->latest('id')->get();

        return [
            'team' => $users->values()->map(fn (User $u) => [
                'name' => $u->name,
                'email' => $u->email,
                'role' => $u->roleLabel(),
                'active' => $u->is_active,
                'two_step_login' => $u->two_factor_confirmed_at !== null,
                'last_login' => $u->last_login_at?->toDateTimeString(),
                'last_login_ip' => $u->last_login_ip,
            ])->all(),
            'open_sessions' => $sessions->map(fn (object $s) => [
                'session' => self::fingerprint((string) $s->id),
                'person' => $users->get($s->user_id)->name ?? '?',
                'ip' => $s->ip_address,
                'device' => self::device((string) $s->user_agent),
                'last_active' => CarbonImmutable::createFromTimestamp((int) $s->last_activity, config('app.timezone'))->toDateTimeString(),
            ])->values()->all(),
            'recent_sign_ins' => $logins->map(fn (AuditLog $l) => [
                'what' => $l->action,
                'person' => $users->get($l->user_id ?? $l->auditable_id)->name ?? '?',
                'ip' => $l->ip,
                'device' => self::device((string) $l->user_agent),
                'at' => $l->created_at->toDateTimeString(),
            ])->all(),
            'failed_sign_ins_7_days' => $failed->count(),
            'failed_by_address' => $failed->groupBy(fn (AuditLog $l) => (string) $l->ip)->map(fn (Collection $g, string $ip) => [
                'ip' => $ip,
                'tries' => $g->count(),
                'emails_tried' => $g->map(fn (AuditLog $l) => (string) ($l->new_values['email'] ?? ''))->filter()->unique()->values()->all(),
                'last' => $g->first()?->created_at->toDateTimeString(),
            ])->sortByDesc('tries')->values()->all(),
            'warnings' => $this->warnings($users, $sessions, $logins, $failed),
        ];
    }

    /**
     * @param  Collection<int, User>  $users
     * @param  Collection<int, stdClass>  $sessions
     * @param  Collection<int, AuditLog>  $logins
     * @param  Collection<int, AuditLog>  $failed
     * @return list<string>
     */
    private function warnings(Collection $users, Collection $sessions, Collection $logins, Collection $failed): array
    {
        $warnings = [];

        foreach ($failed->groupBy(fn (AuditLog $l) => (string) $l->ip) as $ip => $tries) {
            if ($tries->count() >= self::GUESSING) {
                $warnings[] = "{$tries->count()} failed sign-ins from {$ip} this week: someone may be guessing a password.";
            }
        }

        // A sign-in from an address that person never used in the month before.
        foreach ($logins->where('action', 'login') as $login) {
            $userId = $login->user_id ?? $login->auditable_id;
            $seen = AuditLog::query()->where('action', 'login')->where('id', '<', $login->id)
                ->where(fn ($q) => $q->where('user_id', $userId)->orWhere('auditable_id', $userId))
                ->where('created_at', '>=', $login->created_at->subDays(30))->pluck('ip')->unique();

            if ($seen->isNotEmpty() && ! $seen->contains($login->ip)) {
                $name = $users->get($userId)->name ?? '?';
                $warnings[] = "{$name} signed in from a new address {$login->ip} at {$login->created_at->toDateTimeString()}: check it was them.";
            }
        }

        foreach ($sessions->groupBy('user_id') as $userId => $open) {
            $ips = $open->pluck('ip_address')->unique()->filter();

            if ($ips->count() > 2) {
                $warnings[] = ($users->get($userId)->name ?? '?')." is signed in from {$ips->count()} addresses at once: check each device.";
            }
        }

        foreach ($users as $user) {
            if ($user->is_active && $user->mustUseTwoFactor() && $user->two_factor_confirmed_at === null) {
                $warnings[] = "{$user->name} should have two-step login but has not set it up.";
            }
        }

        return array_values(array_unique($warnings));
    }

    /** A short name for a session that cannot be used to sign in. */
    public static function fingerprint(string $id): string
    {
        return substr(hash('sha256', $id), 0, 12);
    }

    /** "Android phone, Matir Khamar app", "Windows, Chrome" ... from a browser's user agent. */
    public static function device(string $agent): string
    {
        if ($agent === '') {
            return '?';
        }

        $system = match (true) {
            Str::contains($agent, 'Android') => 'Android',
            Str::contains($agent, ['iPhone', 'iPad']) => 'iPhone/iPad',
            Str::contains($agent, 'Windows') => 'Windows',
            Str::contains($agent, 'Mac OS') => 'Mac',
            Str::contains($agent, 'Linux') => 'Linux',
            default => 'other',
        };
        $browser = match (true) {
            Str::contains($agent, ['wv)', '; wv', 'MatirKhamar']) => 'Matir Khamar app',
            Str::contains($agent, 'Edg/') => 'Edge',
            Str::contains($agent, ['Chrome/', 'CriOS']) => 'Chrome',
            Str::contains($agent, 'Firefox') => 'Firefox',
            Str::contains($agent, 'Safari') => 'Safari',
            Str::contains($agent, ['curl', 'python', 'bot', 'Bot']) => 'a script or bot',
            default => 'browser',
        };

        return "{$system}, {$browser}";
    }
}
