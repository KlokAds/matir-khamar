<?php

namespace App\Agent;

use App\Http\Controllers\AgentController;
use App\Models\Account;
use App\Models\AgentMessage;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\MilkRecord;
use App\Models\Setting;
use App\Models\User;
use App\Services\DebtBook;
use App\Services\DuesBook;
use App\Services\HerdCare;
use App\Services\PushSender;
use App\Services\StockForecast;
use App\Support\Tr;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The assistant keeping an eye on the whole farm (the owner, 10 Dec 2026: "business er sob kheyal rakha"): feed and
 * medicine running out, a cost going up, dues left long, loan instalments coming, an entry that looks booked twice, milk
 * going down, and the herd's own reminders. Worked out by the app from its own books (no AI, no cost), for each person
 * by what their role may see, and put into their chat each morning with a notification.
 */
class FarmWatch
{
    /** A cost counts as going up when this month runs this much above the last three months' pace. */
    private const RISE = 0.2;

    private const RISE_MIN_POISHA = 100000;

    public function __construct(
        private StockForecast $stock,
        private HerdCare $care,
        private DuesBook $dues,
        private DebtBook $debts,
    ) {}

    /**
     * What this person should look at today.
     *
     * @return list<array{kind: string, title: string, detail: string, href: string, urgent: bool}>
     */
    public function for(User $user, ?CarbonImmutable $today = null): array
    {
        $today ??= CarbonImmutable::now()->startOfDay();
        $daily = $user->hasAbility('post-daily') || $user->hasAbility('view-reports');
        $books = $user->hasAbility('view-reports');
        $items = [];

        if ($daily) {
            foreach ($this->stock->low() as $item) {
                $items[] = $this->item('stock_low', $item['days_left'] !== null
                    ? Tr::get(':name আর :days দিন চলবে', ['name' => $item['name'], 'days' => max(0, (int) round($item['days_left']))])
                    : Tr::get(':name কমে গেছে', ['name' => $item['name']]),
                    Tr::get('স্টকে আছে :qty :unit · কেনার ব্যবস্থা করুন', ['qty' => round($item['qty_on_hand'], 1), 'unit' => $item['unit']]),
                    '/stock', $item['days_left'] !== null && $item['days_left'] <= 2);
            }

            foreach ($this->care->reminders($today) as $r) {
                $items[] = $this->item((string) $r['kind'], (string) $r['title'], (string) $r['detail'], (string) $r['href'], (bool) $r['urgent']);
            }

            if (($milk = $this->milkDrop($today)) !== null) {
                $items[] = $milk;
            }
        }

        if ($books) {
            foreach ([...$this->debts->reminders($today), ...$this->dues->reminders($today)] as $r) {
                $items[] = $this->item((string) $r['kind'], (string) $r['title'], (string) $r['detail'], (string) $r['href'], (bool) $r['urgent']);
            }

            array_push($items, ...$this->costsRising($today), ...$this->twice($today));
        }

        usort($items, fn ($a, $b) => (int) $b['urgent'] <=> (int) $a['urgent']);

        return $items;
    }

    /**
     * Puts today's list into each person's chat once, with a notification that opens it. Returns how many got one.
     */
    public function sendMorning(): int
    {
        $sent = 0;

        foreach (User::query()->where('is_active', true)->get() as $user) {
            if (! AgentController::allowed($user)) {
                continue;
            }

            $already = AgentMessage::query()->where('user_id', $user->id)->where('role', 'watch')
                ->whereDate('created_at', now()->toDateString())->exists();

            if ($already) {
                continue;
            }

            $locale = app()->getLocale();
            app()->setLocale($user->locale === 'en' ? 'en' : 'bn');

            try {
                $items = $this->for($user);

                if ($items === []) {
                    continue;
                }

                AgentMessage::query()->create([
                    'user_id' => $user->id,
                    'conversation' => AgentMessage::currentConversation($user),
                    'role' => 'watch',
                    'text' => $this->lines($items),
                ]);

                app(PushSender::class)->toUsers([$user], [
                    'title' => Tr::get('মোমো: আজ :count টি জিনিস খেয়াল রাখুন', ['count' => count($items)]),
                    'body' => collect($items)->take(4)->pluck('title')->implode("\n"),
                    'url' => '/dashboard?agent=1',
                    'tag' => 'agent-watch-'.now()->toDateString(),
                ]);
                $this->markTold($user, $items);
                $sent++;
            } finally {
                app()->setLocale($locale);
            }
        }

        return $sent;
    }

    /**
     * Through the day (09:00-21:00, once an hour), each thing that newly needs this person goes to their phone on its
     * own, once a day, at most three a run (the owner, 10 Dec 2026: "AI nijei notification pathabe kajer", "matir
     * khamarer o same"). They go into the chat as a watch card too; a tap opens the page the thing is about, and Momo
     * never asks anything by itself (the owner, 10 Dec: "Momo ero same hote hobe", as KlokOne's Toto).
     */
    public function sendNew(): int
    {
        $sent = 0;

        foreach (User::query()->where('is_active', true)->get() as $user) {
            if (! AgentController::allowed($user)) {
                continue;
            }

            $locale = app()->getLocale();
            app()->setLocale($user->locale === 'en' ? 'en' : 'bn');

            try {
                $told = $this->told($user);
                $new = array_values(array_filter($this->for($user), fn (array $i) => ! in_array($this->key($i), $told, true)));

                $new = array_slice($new, 0, 3);

                if ($new === []) {
                    continue;
                }

                AgentMessage::query()->create([
                    'user_id' => $user->id,
                    'conversation' => AgentMessage::currentConversation($user),
                    'role' => 'watch',
                    'text' => $this->lines($new),
                ]);

                foreach ($new as $item) {
                    app(PushSender::class)->toUsers([$user], [
                        'title' => Tr::get('মোমো').' · '.$item['title'],
                        'body' => $item['detail'],
                        // the page it is about, not the chat (owner 10 Dec, as for KlokOne's Toto)
                        'url' => $item['href'],
                        'tag' => 'agent-watch-'.$this->key($item),
                    ]);
                    $sent++;
                }

                $this->markTold($user, $new);
            } finally {
                app()->setLocale($locale);
            }
        }

        return $sent;
    }

    /** @param array{kind: string, title: string} $item */
    public function key(array $item): string
    {
        return substr(md5($item['kind'].'|'.$item['title']), 0, 12);
    }

    /**
     * What this person has been told today (kept in the database: an app update clears the cache).
     *
     * @return list<string>
     */
    private function told(User $user): array
    {
        $saved = json_decode((string) Setting::get("agent.watch.told.{$user->id}"), true);

        return is_array($saved) && ($saved['date'] ?? null) === now()->toDateString() ? array_values((array) ($saved['keys'] ?? [])) : [];
    }

    /** @param list<array{kind: string, title: string, detail: string, href: string, urgent: bool}> $items */
    private function markTold(User $user, array $items): void
    {
        if ($items === []) {
            return;
        }

        $keys = array_values(array_unique([...$this->told($user), ...array_map(fn (array $i) => $this->key($i), $items)]));
        Setting::put("agent.watch.told.{$user->id}", (string) json_encode(['date' => now()->toDateString(), 'keys' => $keys]));
    }

    /**
     * The chat card's lines: "title — detail (/page)".
     *
     * @param  list<array{kind: string, title: string, detail: string, href: string, urgent: bool}>  $items
     */
    private function lines(array $items): string
    {
        return collect($items)->map(fn (array $i) => "{$i['title']} — {$i['detail']} ({$i['href']})")->implode("\n");
    }

    /** @return array{kind: string, title: string, detail: string, href: string, urgent: bool} */
    private function item(string $kind, string $title, string $detail, string $href, bool $urgent = false): array
    {
        return compact('kind', 'title', 'detail', 'href', 'urgent');
    }

    /**
     * Expense heads running faster this month than the last three months did by the same day.
     *
     * @return list<array{kind: string, title: string, detail: string, href: string, urgent: bool}>
     */
    private function costsRising(CarbonImmutable $today): array
    {
        $day = $today->day;

        if ($day < 5) {
            return [];   // too early in the month to tell
        }

        $now = $this->expenseByAccount($today->startOfMonth(), $today);
        $before = [];

        foreach ([1, 2, 3] as $back) {
            $start = $today->subMonthsNoOverflow($back)->startOfMonth();
            $end = $start->addDays(min($day, $start->daysInMonth) - 1);

            foreach ($this->expenseByAccount($start, $end) as $account => $sum) {
                $before[$account] = ($before[$account] ?? 0) + $sum / 3;
            }
        }

        $items = [];
        $names = Account::query()->whereIn('id', array_keys($now))->pluck('name', 'id');

        foreach ($now as $account => $sum) {
            $was = (int) round($before[$account] ?? 0);

            if ($was > 0 && $sum > $was * (1 + self::RISE) && $sum - $was >= self::RISE_MIN_POISHA) {
                $items[] = $this->item('cost_rising',
                    Tr::get(':name খরচ বাড়ছে', ['name' => $names[$account] ?? '']),
                    Tr::get('এ মাসে এ পর্যন্ত :now, আগের ৩ মাসে এই সময়ে গড়ে :was (:pct% বেশি)', [
                        'now' => DuesBook::taka($sum), 'was' => DuesBook::taka($was), 'pct' => (int) round(($sum / $was - 1) * 100),
                    ]),
                    '/reports');
            }
        }

        return $items;
    }

    /** @return array<int, int> poisha by expense account, cancelled entries left out by their reversals */
    private function expenseByAccount(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return JournalLine::query()
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
            ->where('accounts.type', 'expense')
            ->whereBetween('journal_entries.date', [$from->toDateString(), $to->toDateString()])
            ->groupBy('journal_lines.account_id')
            ->select('journal_lines.account_id', DB::raw('SUM(journal_lines.debit - journal_lines.credit) AS total'))
            ->pluck('total', 'account_id')
            ->map(fn ($v) => (int) $v)
            ->filter(fn (int $v) => $v > 0)
            ->all();
    }

    /**
     * Entries of the last week that look booked twice: same day, same kind, same amount, none cancelled.
     *
     * @return list<array{kind: string, title: string, detail: string, href: string, urgent: bool}>
     */
    private function twice(CarbonImmutable $today): array
    {
        $entries = JournalEntry::query()
            ->whereDate('date', '>=', $today->subDays(7)->toDateString())
            ->whereNull('reversed_by_id')
            ->where('type', '!=', 'reversal')
            ->with('lines:id,journal_entry_id,debit')
            ->get(['id', 'number', 'date', 'type', 'description']);

        return array_values($entries
            ->groupBy(fn (JournalEntry $e) => $e->date->toDateString().'|'.$e->type.'|'.$e->lines->sum('debit'))
            ->filter(fn ($group) => $group->count() > 1)
            ->map(fn ($group) => $this->item('twice',
                Tr::get(':numbers একই দিনে একই টাকা: দুবার উঠেছে?', ['numbers' => $group->pluck('number')->implode(', ')]),
                Tr::get(':desc · ভুল হলে একটি বাতিল করুন (মোমোকে বলুন)', ['desc' => (string) $group->first()->description]),
                '/entries/'.$group->last()->id, true))
            ->all());
    }

    /**
     * Milk of the last three days against the week before, when it fell by more than 15%.
     *
     * @return array{kind: string, title: string, detail: string, href: string, urgent: bool}|null
     */
    private function milkDrop(CarbonImmutable $today): ?array
    {
        $sum = fn (CarbonImmutable $from, CarbonImmutable $to) => (float) MilkRecord::query()
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])->sum('liters');

        $recent = $sum($today->subDays(3), $today->subDay()) / 3;
        $before = $sum($today->subDays(10), $today->subDays(4)) / 7;

        if ($before <= 0 || $recent >= $before * 0.85) {
            return null;
        }

        return $this->item('milk_drop', Tr::get('দুধ কমছে'),
            Tr::get('গত ৩ দিনে দিনে গড়ে :now লিটার, আগের সপ্তাহে :was লিটার · গাভীর খাবার ও শরীর দেখুন', ['now' => round($recent, 1), 'was' => round($before, 1)]),
            '/milk', $recent < $before * 0.7);
    }
}
