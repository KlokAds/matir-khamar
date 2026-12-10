<?php

namespace App\Mcp\Tools;

use App\Models\Party;
use App\Models\User;
use App\Support\Tr;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description(<<<'TXT'
People and businesses the farm deals with (parties): customers, suppliers, investors, lenders, workers. An entry left on credit ("বাকি") needs a party_id; give one also when money went to or came from a known person.
TXT)]
class ListParties extends KlokTool
{
    protected string $name = 'list_parties';

    protected function fields(JsonSchema $schema): array
    {
        return [
            'type' => $schema->string()->enum(array_keys(Party::TYPES))->description('Only this kind of party.'),
            'q' => $schema->string()->max(100)->description('Part of the name or phone number.'),
        ];
    }

    protected function run(Request $request, User $owner): array
    {
        $data = $request->validate([
            'type' => ['nullable', Rule::in(array_keys(Party::TYPES))],
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        $parties = Party::query()
            ->where('is_active', true)
            ->when($data['type'] ?? null, fn ($query, $type) => $query->where('type', $type))
            ->when($data['q'] ?? null, fn ($query, $q) => $query->where(fn ($inner) => $inner->where('name', 'like', "%{$q}%")->orWhere('phone', 'like', "%{$q}%")))
            ->orderBy('name')
            ->limit(200)
            ->get();

        return [
            'parties' => $parties->map(fn (Party $party) => array_filter([
                'id' => $party->id,
                'name' => $party->name,
                'type' => $party->type,
                'type_label' => Tr::get(Party::TYPES[$party->type] ?? $party->type),
                'phone' => $party->phone,
            ], fn ($v) => $v !== null))->all(),
        ];
    }
}
