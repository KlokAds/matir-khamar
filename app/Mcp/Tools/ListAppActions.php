<?php

namespace App\Mcp\Tools;

use App\Agent\FormAction;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description(<<<'TXT'
Every other form of the app this person may use, besides the money, stock and correction tools: milk, feed rations, animals (add, buy, sell, death, transfer, weight, health, breeding), labour (work days, paying a worker), loans and deposits (instalments), land and crop seasons and harvests, reminders, diary notes and goals, market prices, cancelling an entry (reversal), and setup (accounts/khat, categories, parties, stock items, budget) for those allowed. Each has its fields with required ones, allowed values and what it does. Look up the ids a form needs with find_records, then send it with app_action. Filter by a word to keep it short.
TXT)]
class ListAppActions extends KlokTool
{
    protected string $name = 'list_app_actions';

    protected function fields(JsonSchema $schema): array
    {
        return [
            'search' => $schema->string()->max(60)->description('Only actions whose name, label or purpose has this word (e.g. milk, worker, reminder, loan).'),
        ];
    }

    protected function run(Request $request, User $owner): array
    {
        $search = mb_strtolower(trim((string) ($request->validate(['search' => ['nullable', 'string', 'max:60']])['search'] ?? '')));
        $actions = [];

        foreach (FormAction::catalog() as $name => $spec) {
            $text = mb_strtolower($name.' '.($spec['label'] ?? '').' '.($spec['does'] ?? ''));

            if ($search !== '' && ! str_contains($text, $search)) {
                continue;
            }

            if (! FormAction::allowed($owner, $name)) {
                continue;
            }

            $actions[] = [
                'action' => $name,
                'label' => $spec['label'] ?? $name,
                'does' => $spec['does'] ?? '',
                'params' => $spec['params'] ?? [],
                'fields' => $spec['fields'] ?? [],
            ];
        }

        return [
            'actions' => $actions,
            'note' => $actions === [] ? 'Nothing matches that this person may do. Try another word, or no word.' : 'Send one with app_action {action, params, fields}.',
        ];
    }
}
