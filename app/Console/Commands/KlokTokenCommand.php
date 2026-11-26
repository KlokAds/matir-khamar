<?php

namespace App\Console\Commands;

use App\Models\KlokToken;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Makes the token Klok (the owner's PC assistant) uses on /mcp, and prints it once. Only its
 * hash is kept. Older tokens stop working unless --keep is given; --revoke only stops them.
 */
#[Signature('klok:token {--owner= : Email of the owner the token works for (default: the super admin)} {--name=Klok : A label for the token} {--keep : Keep older tokens working} {--revoke : Only revoke every token, make none}')]
#[Description('Make a new token for Klok on /mcp (shown once)')]
class KlokTokenCommand extends Command
{
    public function handle(): int
    {
        if ($this->option('revoke')) {
            $count = KlokToken::query()->whereNull('revoked_at')->update(['revoked_at' => now()]);
            $this->info("Revoked {$count} Klok token(s).");

            return self::SUCCESS;
        }

        $email = $this->option('owner');
        $owner = User::query()
            ->where('is_active', true)
            ->where('email', '!=', KlokToken::ASSISTANT_EMAIL)
            ->when(is_string($email) && $email !== '', fn ($query) => $query->where('email', $email), fn ($query) => $query->where('is_super', true))
            ->orderBy('id')
            ->first();

        if ($owner === null) {
            $this->error(is_string($email) && $email !== '' ? "No active user with the email {$email}." : 'No active super admin. Give the owner with --owner=email.');

            return self::FAILURE;
        }

        if (! $owner->hasAbility('view-reports')) {
            $this->error("{$owner->email} may not see the accounts, so a token would not work.");

            return self::FAILURE;
        }

        if (! $this->option('keep')) {
            KlokToken::query()->whereNull('revoked_at')->update(['revoked_at' => now()]);
        }

        KlokToken::assistant();
        $name = $this->option('name');
        [, $plain] = KlokToken::issue($owner, is_string($name) && $name !== '' ? mb_substr($name, 0, 80) : 'Klok');

        $this->line('');
        $this->info("Klok token for {$owner->name} ({$owner->email}). It is shown only now; keep it safe:");
        $this->line('');
        $this->line($plain);
        $this->line('');
        $this->line('Endpoint: '.rtrim((string) config('app.url'), '/').'/mcp');
        $this->line('Header:   Authorization: Bearer <token>');
        $this->line('Entries Klok makes are booked by the user "Klok" and carry the owner\'s permissions.');

        return self::SUCCESS;
    }
}
