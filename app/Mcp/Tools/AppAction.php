<?php

namespace App\Mcp\Tools;

use App\Agent\FormAction;
use App\Mcp\Tools\Concerns\PresentsEntries;
use App\Models\JournalEntry;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;

#[Description(<<<'TXT'
Do one of the app's own forms (from list_app_actions) as this person: the same checks, validation and result as the page. action = its name; params = the ids its address needs; fields = the form's fields exactly as listed. In the in-app assistant it is a draft the person confirms; a refusal says which field is wrong and why, so fix it or ask the person.
TXT)]
class AppAction extends KlokTool
{
    use PresentsEntries;

    protected string $name = 'app_action';

    protected bool $writes = true;

    protected function fields(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->max(60)->required()->description('The action name from list_app_actions.'),
            'params' => $schema->object()->description('Route parameters the action lists (e.g. {"animal": 12}).'),
            'fields' => $schema->object()->description('The form fields, as list_app_actions gives them.'),
        ];
    }

    protected function run(Request $request, User $owner): array
    {
        $data = $request->validate([
            'action' => ['required', 'string', 'max:60'],
            'params' => ['nullable', 'array'],
            'fields' => ['nullable', 'array'],
        ]);
        $spec = FormAction::catalog()[$data['action']] ?? null;

        try {
            $done = app(FormAction::class)->run($owner, $data['action'], (array) ($data['params'] ?? []), (array) ($data['fields'] ?? []));
        } catch (ValidationException $e) {
            // The form's own words, each with the field it is about.
            throw ValidationException::withMessages(collect($e->errors())->mapWithKeys(fn (array $m, string $f) => ["fields.{$f}" => $m])->all());
        }

        /** @var list<JournalEntry> $entries */
        $entries = $done['entries'];
        $main = collect($entries)->first(fn (JournalEntry $e) => $e->type !== 'reversal') ?? ($entries[0] ?? null);

        return array_filter([
            'done' => true,
            'action' => $data['action'],
            'label' => $spec['label'] ?? $data['action'],
            'message' => $done['message'],
            'fields' => $data['fields'] ?? [],
            'entry' => $main ? $this->presentEntry($main) : null,
            'entries' => count($entries) > 1 ? array_map(fn (JournalEntry $e) => ['number' => $e->number, 'type' => $e->type], $entries) : null,
        ], fn ($v) => $v !== null);
    }

    /**
     * The slip: what the form is, what it sends, what the page said it would do, and any voucher it books.
     *
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    protected function preview(array $result): array
    {
        return array_filter([
            ...parent::preview($result),
            'label' => $result['label'] ?? null,
            'action' => $result['action'] ?? null,
            'message' => $result['message'] ?? null,
            'fields' => $result['fields'] ?? null,
        ], fn ($v) => $v !== null && $v !== []);
    }
}
