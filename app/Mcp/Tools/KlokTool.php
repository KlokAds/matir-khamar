<?php

namespace App\Mcp\Tools;

use App\Models\OfflineSubmission;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;

/**
 * A tool Klok uses on the farm's books. Every call is checked against the permissions of the
 * owner who holds the token (the same abilities as in Setup → Roles). Changes are made by the
 * "Klok" user, are rate limited, and can carry a request_id so a retried call never books the
 * same thing twice. Nothing is ever deleted: a wrong entry is cancelled by a reversal, as in
 * the app.
 *
 * Results are JSON objects. Money is in taka (BDT); dates are YYYY-MM-DD in Bangladesh time.
 */
abstract class KlokTool extends Tool
{
    /**
     * Abilities the owner needs for this tool (App\Enums\Role::ABILITIES).
     *
     * @var list<string>
     */
    protected array $abilities = ['view-reports'];

    /** Whether the tool changes the books. */
    protected bool $writes = false;

    /**
     * The tool's own arguments.
     *
     * @return array<string, mixed>
     */
    abstract protected function fields(JsonSchema $schema): array;

    /**
     * Do the work and return what Klok reads.
     *
     * @return array<string, mixed>
     *
     * @throws KlokToolError
     * @throws ValidationException
     */
    abstract protected function run(Request $request, User $owner): array;

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->fields($schema),
            ...($this->writes ? ['request_id' => $schema->string()->format('uuid')->description('A new UUID for this change. If the call is sent again with the same request_id, nothing is booked twice and the first result comes back.')] : []),
        ];
    }

    /**
     * Strict input schemas: unknown arguments are not part of the contract.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $array = parent::toArray();
        $array['inputSchema']['additionalProperties'] = false;

        return $array;
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $owner = request()->attributes->get('klokOwner');

        if (! $owner instanceof User) {
            return Response::error('Not signed in with a Klok token.');
        }

        $missing = array_values(array_filter($this->abilities, fn (string $ability) => ! $owner->hasAbility($ability)));

        if ($missing !== []) {
            return Response::error('The account this token belongs to may not do this (needs: '.implode(', ', $missing).').');
        }

        try {
            if (! $this->writes) {
                return Response::structured($this->run($request, $owner));
            }

            $key = 'klok-mcp-write:'.$owner->id;

            if (RateLimiter::tooManyAttempts($key, 30)) {
                throw new KlokToolError('Too many changes in a minute. Wait a minute and try again.');
            }

            RateLimiter::hit($key, 60);

            $requestId = $request->validate(['request_id' => ['nullable', 'uuid']])['request_id'] ?? null;

            if ($requestId !== null && ($earlier = OfflineSubmission::query()->where('uuid', $requestId)->first()) !== null) {
                if ($earlier->user_id !== Auth::id() || $earlier->kind !== 'klok') {
                    throw new KlokToolError('This request_id was already used for something else. Send a new UUID.');
                }

                return Response::structured([...(array) ($earlier->payload['result'] ?? []), 'duplicate' => true, 'note' => 'This request_id was booked before; nothing new was booked. This is the first result.']);
            }

            $result = $this->run($request, $owner);

            if ($requestId !== null) {
                OfflineSubmission::query()->create([
                    'uuid' => $requestId,
                    'user_id' => (int) Auth::id(),
                    'kind' => 'klok',
                    'payload' => ['tool' => $this->name(), 'result' => $result],
                    'status' => 'done',
                    'journal_entry_id' => $result['entry']['id'] ?? null,
                    'recorded_at' => now(),
                ]);
            }

            return Response::structured($result);
        } catch (KlokToolError $e) {
            return Response::error($e->getMessage());
        } catch (ValidationException $e) {
            // Each refusal with the argument it is about, so Klok knows what to fix.
            return Response::error('Not booked: '.collect($e->errors())->map(fn (array $messages, string $field) => "{$field}: ".implode(' ', $messages))->implode(' | '));
        }
    }

    /**
     * Taka from poisha, for reading.
     */
    protected function taka(int|float|null $poisha): float
    {
        return round(((float) $poisha) / 100, 2);
    }

    /**
     * @return array<string, mixed>
     */
    protected function pageFields(JsonSchema $schema, int $default = 20): array
    {
        return [
            'page' => $schema->integer()->min(1)->default(1)->description('Page number, starting at 1.'),
            'limit' => $schema->integer()->min(1)->max(100)->default($default)->description("Rows per page (1-100, default {$default})."),
        ];
    }

    /**
     * @return array{0: int, 1: int}
     */
    protected function paging(Request $request, int $default = 20): array
    {
        $data = $request->validate([
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return [(int) ($data['page'] ?? 1), (int) ($data['limit'] ?? $default)];
    }
}
