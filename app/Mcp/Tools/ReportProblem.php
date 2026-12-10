<?php

namespace App\Mcp\Tools;

use App\Agent\KlokHub;
use App\Models\AgentProblem;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;

/**
 * The owner, 10 Dec 2026: "kono bug dhore diche ba kono ekta error peyeche seta chat e dile list kore automatic Klok ke
 * janabe Klok seta fix korbe". Momo never changes the app: it reports, the person taps Send, Klok fixes it, and the
 * person hears back in this chat.
 */
#[Description(<<<'TXT'
Report a problem in the app itself (a page that fails, an error message, a button that does nothing, a wrong number the app worked out) to Klok, who fixes the app. Use it when the person says something is broken or shows an error, after one short question if what happened is unclear. Give a short title, what happened in their words, the page, what they expected, and the error text they saw. Not for a mistake in their own entries (correct those) or a question. In the assistant it is a slip the person taps to send; the app adds its own recent error lines. Klok's answer comes back into this chat when it is fixed.
TXT)]
class ReportProblem extends KlokTool
{
    protected string $name = 'report_problem';

    /** Anyone who may use the chat may report. */
    protected array $abilities = [];

    protected bool $writes = true;

    protected function fields(JsonSchema $schema): array
    {
        return [
            'title' => $schema->string()->max(120)->required()->description('A short title, e.g. "খরচ রাখতে গেলে 500 error".'),
            'what_happened' => $schema->string()->max(2000)->required()->description('What happened and the steps, in the person\'s words.'),
            'page' => $schema->string()->max(255)->description('The page it happened on (a path like /entries/create).'),
            'expected' => $schema->string()->max(500)->description('What they expected instead.'),
            'error_text' => $schema->string()->max(1000)->description('The error message they saw, word for word, if any.'),
        ];
    }

    protected function run(Request $request, User $owner): array
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'min:3', 'max:120'],
            'what_happened' => ['required', 'string', 'min:3', 'max:2000'],
            'page' => ['nullable', 'string', 'max:255'],
            'expected' => ['nullable', 'string', 'max:500'],
            'error_text' => ['nullable', 'string', 'max:1000'],
        ]);

        $problem = AgentProblem::query()->create([
            'user_id' => $owner->id,
            'title' => $data['title'],
            'text' => $data['what_happened'],
            'page' => $data['page'] ?? null,
            'status' => 'sending',
        ]);

        // Sent only once the person's tap is saved: a draft's check is rolled back and never reaches Klok.
        DB::afterCommit(function () use ($problem, $data) {
            $got = app(KlokHub::class)->reportProblem($problem, $data['expected'] ?? null, $data['error_text'] ?? null);
            $problem->forceFill(isset($got['problem_id'])
                ? ['problem_id' => $got['problem_id'], 'status' => 'sent']
                : ['status' => 'failed', 'note' => trim(($got['error']['why'] ?? '').' '.($got['error']['fix'] ?? ''))])->save();
        });

        return [
            'done' => true,
            'label' => __('সমস্যা Klok-কে জানানো'),
            'message' => __('Klok-কে জানানো হবে: “:title”। ঠিক হলে এই চ্যাটে জানাবে।', ['title' => $data['title']]),
            'report' => $problem->id,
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
