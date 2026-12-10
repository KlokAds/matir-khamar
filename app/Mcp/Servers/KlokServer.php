<?php

namespace App\Mcp\Servers;

use App\Mcp\Tools\AddEntry;
use App\Mcp\Tools\AddStockMovement;
use App\Mcp\Tools\AppAction;
use App\Mcp\Tools\CorrectEntry;
use App\Mcp\Tools\DuesAndDebts;
use App\Mcp\Tools\EndSession;
use App\Mcp\Tools\FarmWatchList;
use App\Mcp\Tools\FindRecords;
use App\Mcp\Tools\GetEntry;
use App\Mcp\Tools\ListAccounts;
use App\Mcp\Tools\ListAppActions;
use App\Mcp\Tools\ListCostCenters;
use App\Mcp\Tools\ListEntries;
use App\Mcp\Tools\ListParties;
use App\Mcp\Tools\PeriodSummary;
use App\Mcp\Tools\ReportProblem;
use App\Mcp\Tools\StockOnHand;
use App\Mcp\Tools\TeamAndSecurity;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

/**
 * Klok, the owner's PC assistant, keeps the books of Matir Khamar Agro over the Model Context
 * Protocol: reads the accounts and makes entries the way the app's own forms do, booked as
 * entered by Klok. Served at /mcp (routes/ai.php), behind a Klok token.
 */
#[Name('Matir Khamar')]
#[Version('1.0.0')]
#[Instructions(<<<'MD'
Matir Khamar Agro is the owner's farm at Gopai Katkhoir, Naogaon Sadar (cattle: milking cows, heifers, fattening, calves; grass land on lease; goats and crops may come). This server is its accounts app: double-entry books where every voucher (MK-YYYY-NNNNN) balances, split by category (cost center) so each project shows its own profit, with feed and medicine kept as stock by kg.

How to work with it:
- Money is in taka (BDT), dates are YYYY-MM-DD in Bangladesh time. Names in the books are mostly Bangla; the owner talks in Bangla or Banglish.
- Look up ids first: list_cost_centers (categories / projects), list_accounts (expense and income heads "খাত", money places), list_parties, stock_on_hand (items).
- Before booking, check list_entries for the same day and amount so nothing is booked twice; send a fresh request_id (UUID) with every change so a retry is never booked twice.
- What goes where: money spent → add_entry form=expense; a sale or money earned → add_entry form=income; feed, medicine or seed bought into stock → add_stock_movement mode=purchase (not an expense); feed given to animals → mode=use, split by category in kg; own grass cut → mode=produce.
- Paid now → settle=money with the money place; on credit (বাকি) → settle=credit with the party.
- Wrong entry → correct_entry (the app never edits or deletes: it cancels by reversal and books the corrected copy). There is no delete.
- If the owner's words leave the account, category, amount, date or money place unclear, ask before booking. After every change tell the owner what was booked and give the link.
- Reports: period_summary (profit or loss, by project, by account), dues_and_debts (who owes and is owed), farm_watch (what needs an eye today), team_and_security (who has a login, who is signed in now, failed sign-ins, warnings; end_session throws one out).
- Everything else the app's pages do (milk, animals, labour, loans, land, reminders, notes, prices, cancelling an entry, setup): list_app_actions, find_records for the ids it needs, then app_action with that form's fields.
MD)]
class KlokServer extends Server
{
    /** Tools only (no resources or prompts). */
    protected array $capabilities = [
        self::CAPABILITY_TOOLS => ['listChanged' => false],
    ];

    public int $defaultPaginationLength = 50;

    /** Every tool, also used by the in-app assistant to book a confirmed draft. */
    public const TOOLS = [
        ListCostCenters::class,
        ListAccounts::class,
        ListParties::class,
        ListEntries::class,
        GetEntry::class,
        StockOnHand::class,
        PeriodSummary::class,
        DuesAndDebts::class,
        FarmWatchList::class,
        TeamAndSecurity::class,
        AddEntry::class,
        AddStockMovement::class,
        CorrectEntry::class,
        ListAppActions::class,
        FindRecords::class,
        AppAction::class,
        EndSession::class,
        ReportProblem::class,
    ];

    protected array $tools = self::TOOLS;
}
