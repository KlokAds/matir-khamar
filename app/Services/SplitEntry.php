<?php

namespace App\Services;

use App\Models\Account;
use App\Models\JournalEntry;
use App\Support\Money;
use App\Support\Tr;
use Illuminate\Validation\Rule;

/**
 * The expense and income form: one voucher split over several lines, each with its own
 * category and cost center, paid from a money place or left as credit with a party. The
 * entry form and Klok (the owner's assistant, over /mcp) both post through here, so an
 * entry Klok makes is checked and booked exactly as one typed into the app.
 */
class SplitEntry
{
    public function __construct(private Ledger $ledger) {}

    /**
     * Rules every entry form shares (attachments are added by the web form).
     *
     * @return array<string, mixed>
     */
    public static function commonRules(): array
    {
        return [
            'date' => ['required', 'date', 'before_or_equal:today'],
            'description' => ['nullable', 'string', 'max:255'],
            'reference' => ['nullable', 'string', 'max:60'],
            'party_id' => ['nullable', 'exists:parties,id'],
        ];
    }

    /**
     * @param  string  $type  expense or income
     * @return array<string, mixed>
     */
    public static function rules(string $type): array
    {
        return [
            'settle' => ['required', Rule::in(['money', 'credit'])],
            'money_account_id' => ['required_if:settle,money', 'nullable', Rule::exists('accounts', 'id')->whereIn('subtype', Account::MONEY_SUBTYPES)],
            'party_id' => ['required_if:settle,credit', 'nullable', 'exists:parties,id'],
            'lines' => ['required', 'array', 'min:1', 'max:30'],
            'lines.*.account_id' => ['required', Rule::exists('accounts', 'id')->where('type', $type === 'expense' ? 'expense' : 'income')],
            'lines.*.cost_center_id' => ['required', 'exists:cost_centers,id'],
            'lines.*.amount' => Money::rule(),
            'lines.*.budget_head_id' => ['nullable', 'exists:budget_heads,id'],
            'lines.*.animal_id' => ['nullable', 'exists:animals,id'],
            'lines.*.memo' => ['nullable', 'string', 'max:255'],
        ];
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return [
            'money_account_id.required_if' => Tr::get('কোন হিসাব থেকে টাকা গেল/এল তা বাছুন।'),
            'party_id.required_if' => Tr::get('বাকির জন্য কার সাথে লেনদেন তা বাছুন।'),
        ];
    }

    /**
     * Posts validated form data (see rules()).
     *
     * @param  string  $type  expense or income
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $options  party_id, reference, attachments for Ledger::post()
     */
    public function post(string $type, string $date, string $description, array $data, array $options = []): JournalEntry
    {
        $total = 0;
        $lines = [];

        /** @var list<array<string, mixed>> $formLines */
        $formLines = $data['lines'];

        foreach ($formLines as $line) {
            $amount = Money::toPoisha($line['amount']);
            $total += $amount;
            $lines[] = [
                'account_id' => (int) $line['account_id'],
                'cost_center_id' => (int) $line['cost_center_id'],
                'budget_head_id' => $type === 'expense' && isset($line['budget_head_id']) ? (int) $line['budget_head_id'] : null,
                'animal_id' => isset($line['animal_id']) ? (int) $line['animal_id'] : null,
                'memo' => isset($line['memo']) ? (string) $line['memo'] : null,
                $type === 'expense' ? 'debit' : 'credit' => $amount,
            ];
        }

        $counterAccount = $data['settle'] === 'money'
            ? (int) $data['money_account_id']
            : Account::byCode($type === 'expense' ? AccountCodes::PAYABLE : AccountCodes::RECEIVABLE)->id;

        $lines[] = ['account_id' => $counterAccount, $type === 'expense' ? 'credit' : 'debit' => $total];

        return $this->ledger->post($type, $date, $description, $lines, $options);
    }
}
