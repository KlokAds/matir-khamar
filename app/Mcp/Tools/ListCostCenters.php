<?php

namespace App\Mcp\Tools;

use App\Models\CostCenter;
use App\Models\User;
use App\Support\Lookups;
use App\Support\Tr;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description(<<<'TXT'
The farm's projects and categories (cost centers, "ক্যাটাগরি"): e.g. গরু প্রজেক্ট with গাভী, বকনা, মোটাতাজা, বাছুর under it; ঘাস জমি; সাধারণ (general overhead, shared out later). Every income or expense line belongs to one. They nest: a report on a project includes every category under it; depth shows the tree (0 = top). Only "usable" ones (switched on, and every project above them on) take new entries, as in the app's forms. When the owner names no category for a cost of the whole farm, use সাধারণ (code SHADHARON).
TXT)]
class ListCostCenters extends KlokTool
{
    protected string $name = 'list_cost_centers';

    protected function fields(JsonSchema $schema): array
    {
        return [
            'include_off' => $schema->boolean()->default(false)->description('Also list categories that are switched off (their books stay; they take no new entries).'),
        ];
    }

    protected function run(Request $request, User $owner): array
    {
        $all = (bool) ($request->validate(['include_off' => ['nullable', 'boolean']])['include_off'] ?? false);
        $running = CostCenter::runningIds();
        $parents = CostCenter::query()->pluck('parent_id', 'id');

        return [
            'cost_centers' => array_map(fn (array $center) => [
                'id' => $center['id'],
                'code' => $center['code'],
                'name' => $center['name'],
                'parent_id' => $parents[$center['id']] ?? null,
                'depth' => $center['depth'],
                'kind' => $center['kind'],
                'kind_label' => Tr::get(CostCenter::KINDS[$center['kind']] ?? $center['kind']),
                'holds_animals' => $center['holds_animals'],
                'usable' => in_array($center['id'], $running, true),
            ], Lookups::centers(! $all)),
            'link' => route('centers.index'),
        ];
    }
}
