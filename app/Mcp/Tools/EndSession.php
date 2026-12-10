<?php

namespace App\Mcp\Tools;

use App\Agent\Security;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;

#[Description(<<<'TXT'
Throw one sign-in out of the app (a session from team_and_security, by its short name), for example one that looks like a stranger. With all_devices the person is signed out everywhere, "remember me" too. It does not change a password: if someone else knew it, tell the person to change it (Settings, Password) and an admin can switch the login off in Setup, Users. Only for those allowed to manage users; in the assistant it is a slip the person confirms.
TXT)]
class EndSession extends KlokTool
{
    protected string $name = 'end_session';

    protected array $abilities = ['manage-users'];

    protected bool $writes = true;

    protected function fields(JsonSchema $schema): array
    {
        return [
            'session' => $schema->string()->max(12)->required()->description('The short session name from team_and_security.'),
            'all_devices' => $schema->boolean()->default(false)->description('Also sign that person out on every other device.'),
            'reason' => $schema->string()->min(3)->max(200)->required()->description('Why, in a few words (kept in the audit log).'),
        ];
    }

    protected function run(Request $request, User $owner): array
    {
        $data = $request->validate([
            'session' => ['required', 'string', 'size:12'],
            'all_devices' => ['nullable', 'boolean'],
            'reason' => ['required', 'string', 'min:3', 'max:200'],
        ]);

        $row = DB::table('sessions')->whereNotNull('user_id')->get(['id', 'user_id', 'ip_address', 'user_agent'])
            ->first(fn (object $s) => Security::fingerprint((string) $s->id) === $data['session']);

        if ($row === null) {
            throw new KlokToolError('No open sign-in has that short name (it may have ended already). Look again with team_and_security.');
        }

        $person = User::query()->findOrFail((int) $row->user_id);
        $all = (bool) ($data['all_devices'] ?? false);

        $ended = $all
            ? DB::table('sessions')->where('user_id', $person->id)->delete()
            : DB::table('sessions')->where('id', $row->id)->delete();

        if ($all) {
            // "Remember me" on any device stops working too.
            $person->forceFill(['remember_token' => Str::random(60)])->saveQuietly();
        }

        AuditLog::record('session_ended', $person, null, ['session' => $data['session'], 'all_devices' => $all, 'reason' => $data['reason'], 'ip' => $row->ip_address]);

        return [
            'done' => true,
            'label' => $all ? __('সব ডিভাইস থেকে সাইন আউট') : __('একটি সাইন-ইন বন্ধ'),
            'message' => $all
                ? __(':name সব ডিভাইস থেকে বের হয়ে যাবেন (:count টি সাইন-ইন)।', ['name' => $person->name, 'count' => $ended])
                : __(':name-এর :device (:ip) সাইন-ইনটি বন্ধ হবে।', ['name' => $person->name, 'device' => Security::device((string) $row->user_agent), 'ip' => (string) $row->ip_address]),
        ];
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    protected function preview(array $result): array
    {
        return array_filter(['tool' => $this->name(), 'label' => $result['label'] ?? null, 'message' => $result['message'] ?? null]);
    }
}
