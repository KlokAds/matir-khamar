<?php

namespace App\Mcp\Tools;

use App\Agent\FarmWatch;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description(<<<'TXT'
What needs an eye on the farm today, as far as this person may see: feed or medicine running out (with days left), the herd's reminders (heat, pregnancy check, calving, doses, weighing), milk going down, loan instalments due, dues left unpaid for long, expense heads running faster than the last three months, and entries that look booked twice. Urgent ones first, each with where to look in the app. The same list goes into each person's chat every morning.
TXT)]
class FarmWatchList extends KlokTool
{
    protected string $name = 'farm_watch';

    protected function fields(JsonSchema $schema): array
    {
        return [];
    }

    protected function run(Request $request, User $owner): array
    {
        $items = app(FarmWatch::class)->for($owner);

        return ['count' => count($items), 'items' => $items];
    }
}
