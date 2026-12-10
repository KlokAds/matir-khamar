<?php

namespace App\Mcp\Tools;

use App\Agent\Security;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description(<<<'TXT'
The app's team and whether anyone looks like a stranger: everyone with a login (role, switched on or off, two-step login, last sign-in and address), the sign-ins open now (person, address, device, last active, a short session name), sign-ins and sign-outs of the last week, failed sign-ins by address with the emails tried, and warnings (someone guessing a password, a sign-in from a new address, one person on many addresses, two-step login missing). Only for those allowed to read the audit log. To throw a session out: end_session.
TXT)]
class TeamAndSecurity extends KlokTool
{
    protected string $name = 'team_and_security';

    protected array $abilities = ['view-audit'];

    protected function fields(JsonSchema $schema): array
    {
        return [];
    }

    protected function run(Request $request, User $owner): array
    {
        return [...app(Security::class)->overview(), 'link' => route('setup.audit')];
    }
}
