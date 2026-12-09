<?php

/*
| What the in-app assistant may do through the app's own forms (App\Agent\FormAction), with the fields each form takes.
| Each action is the same request the app's page sends; the route's own checks and validation decide. Read by the
| list_app_actions tool; app_action sends one. Money entries, stock and corrections have their own tools.
|
| Amounts are in taka (the form turns them into poisha). Dates are YYYY-MM-DD. "today or earlier" means the form
| refuses a future date. An update (PUT/PATCH) form is the page's whole form again: give every field, unchanged
| ones with their current value (some forms clear or reset what is left out, e.g. rates, rent, sort, due dates).
*/
return [

    // ---------------------------------------------------------------- Daily work (can:post-daily)

    'milk_record' => [
        'method' => 'POST',
        'route' => 'milk.store',
        'params' => [],
        'label' => 'দুধের হিসাব লেখা',
        'does' => 'Record the milk of one milking time on one day, cow by cow (or one total row). Saves milk records under the গাভী (GAVI) category; a cow already written for that day and time is overwritten. No money entry: milk sales are income entries.',
        'fields' => [
            'date' => 'required, YYYY-MM-DD, today or earlier and not more than 7 days ago (older milk is fixed by an admin)',
            'session' => 'required, one of: morning (সকাল), noon (দুপুর), evening (বিকাল), night (রাত)',
            'rows' => 'required array, 1 to 100 rows; each: {animal_id: optional animal id (a milking cow, from the /milk or /animals page; leave empty for a herd total), liters: number 0 to 80}. Rows with 0 or empty liters are skipped',
        ],
        'ability' => 'post-daily',
    ],

    'breeding_start' => [
        'method' => 'POST',
        'route' => 'breedings.store',
        'params' => ['animal' => 'animal id of the cow or heifer (female, active; from the /breeding or /animals page)'],
        'label' => 'গর্ভের হিসাব শুরু (বীজ দেওয়া)',
        'does' => 'Start a pregnancy record for a cow: the service date (or one estimated from months pregnant) and the expected calving date. Refused for a male, or if the cow still has an open pregnancy record. No money entry.',
        'fields' => [
            'mode' => 'required, one of: served (the service date is known), months (only how many months pregnant)',
            'served_on' => 'required if mode=served; YYYY-MM-DD, today or earlier',
            'months_pregnant' => 'required if mode=months; number 0.5 to 9.5',
            'method' => 'required, one of: ai (কৃত্রিম প্রজনন / semen), natural (ষাঁড় দিয়ে / bull)',
            'sire' => 'optional, text max 120: the bull or semen name',
            'by_whom' => 'optional, text max 120: who did it (AI technician)',
            'notes' => 'optional, text max 1000',
        ],
        'ability' => 'post-daily',
    ],

    'breeding_update' => [
        'method' => 'PUT',
        'route' => 'breedings.update',
        'params' => ['breeding' => 'breeding record id (from the /breeding page or the animal page)'],
        'label' => 'গর্ভের হিসাব হালনাগাদ (পরীক্ষা / বাচ্চা হওয়া)',
        'does' => 'Update a pregnancy record: the pregnancy check result, or the calving with its outcome (calving also sets the result to pregnant). Only the fields sent change. No money entry; a calf born is added separately with animal_add (acquisition born).',
        'fields' => [
            'result' => 'optional, one of: pending (পরীক্ষা বাকি), pregnant (গর্ভবতী), empty (গর্ভ হয়নি)',
            'checked_on' => 'optional, YYYY-MM-DD, today or earlier: date of the pregnancy check',
            'calved_on' => 'optional, YYYY-MM-DD, today or earlier and not before the service date',
            'outcome' => 'required when calved_on is given; one of: female (বকনা বাছুর), male (এঁড়ে বাছুর), twins (যমজ), stillborn (মৃত বাচ্চা), aborted (গর্ভপাত)',
            'sire' => 'optional, text max 120',
            'notes' => 'optional, text max 1000',
        ],
        'ability' => 'post-daily',
    ],

    'animal_weight' => [
        'method' => 'POST',
        'route' => 'weights.store',
        'params' => ['animal' => 'animal id (from the /animals page)'],
        'label' => 'ওজন লেখা',
        'does' => 'Record a weighing of one animal (used for growth and fattening progress). No money entry.',
        'fields' => [
            'date' => 'required, YYYY-MM-DD, today or earlier',
            'kg' => 'required, number 5 to 2000',
            'note' => 'optional, text max 255',
        ],
        'ability' => 'post-daily',
    ],

    'health_record' => [
        'method' => 'POST',
        'route' => 'health.store',
        'params' => [],
        'label' => 'টিকা / চিকিৎসা লেখা',
        'does' => 'Record a vaccine, deworming, treatment or checkup, for chosen animals (one record each), a whole category, or the whole farm, with the next due date. No money entry: the medicine cost is a stock issue or an expense.',
        'fields' => [
            'target' => 'required, one of: animals (chosen animals), center (a whole category), farm (the whole farm)',
            'animal_ids' => 'required if target=animals; array of animal ids (max 200; from the /animals page)',
            'cost_center_id' => 'required if target=center; category id that holds animals (list_cost_centers)',
            'kind' => 'required, one of: vaccine (টিকা), deworm (কৃমিনাশক), treatment (চিকিৎসা), checkup (ডাক্তারি পরীক্ষা)',
            'name' => 'required, text max 120; the usual names: ক্ষুরা রোগ (FMD) every 6 months, গলাফোলা (HS), বাদলা (BQ), তড়কা (Anthrax), লাম্পি স্কিন (LSD) every 12 months, কৃমিনাশক every 4 months, চিকিৎসা, ডাক্তারি পরীক্ষা',
            'given_on' => 'required, YYYY-MM-DD, today or earlier',
            'next_due_on' => 'optional, YYYY-MM-DD after given_on: when the next dose is due',
            'dose' => 'optional, text max 120',
            'by_whom' => 'optional, text max 120: doctor or who gave it',
            'notes' => 'optional, text max 1000',
        ],
        'ability' => 'post-daily',
    ],

    'health_delete' => [
        'method' => 'DELETE',
        'route' => 'health.destroy',
        'params' => ['event' => 'health record id (from the /health page history)'],
        'label' => 'টিকা / চিকিৎসার লেখা মোছা',
        'does' => 'Delete one health record. The app forbids it once the record is more than a day old.',
        'fields' => [],
        'ability' => 'post-daily',
    ],

    'price_record' => [
        'method' => 'POST',
        'route' => 'prices.store',
        'params' => [],
        'label' => 'বাজারদর লেখা',
        'does' => 'Record a market (haat) price of a commodity on a day; linked to the stock item of the same name if there is one. Used for price cards and suggestions. No money entry.',
        'fields' => [
            'date' => 'required, YYYY-MM-DD, today or earlier',
            'commodity' => 'required, text max 120, in Bangla; the usual ones: ধান (mon), চাল মোটা, চাল চিকন, খড় (bundle or kg), ভুসি, দানাদার খাদ্য, খৈল, কাঁচা ঘাস (kg), দুধ (liter), আলু (kg), সরিষা, ভুট্টা (mon), ইউরিয়া সার (kg), গরু — মোটাতাজা, গাভী, বাছুর (head)',
            'unit' => 'required, one of: kg (কেজি), mon (মণ, 40 kg), liter (লিটার), piece (পিস), head (মাথাপিছু), bundle (আঁটি)',
            'price' => 'required, taka per unit, 0.01 to 999999999',
            'place' => 'optional, text max 120: which haat or market',
            'quality' => 'optional, text max 160',
            'notes' => 'optional, text max 1000',
        ],
        'ability' => 'post-daily',
    ],

    'price_delete' => [
        'method' => 'DELETE',
        'route' => 'prices.destroy',
        'params' => ['price' => 'market price record id (from the /prices page)'],
        'label' => 'বাজারদর মোছা',
        'does' => 'Delete one market price record. The app forbids it once the record is more than a day old.',
        'fields' => [],
        'ability' => 'post-daily',
    ],

    'labour_log' => [
        'method' => 'POST',
        'route' => 'labour.logs.store',
        'params' => [],
        'label' => 'শ্রমিকের কাজ লেখা',
        'does' => 'Record days worked by one or more workers on one day for a category (and optionally a crop season): one work log each with days x rate as wages owed. No money entry yet; paying is worker_pay.',
        'fields' => [
            'date' => 'required, YYYY-MM-DD, today or earlier',
            'cost_center_id' => 'required, category id the work was for (list_cost_centers)',
            'crop_season_id' => 'optional, crop season id (open seasons on the /land page)',
            'work_type' => 'required, text max 60; the usual ones: চাষ, রোপণ, নিড়ানি, সেচ, কাটা ও মাড়াই, গোয়াল ও গরু দেখা, ঘাস কাটা, অন্য কাজ',
            'notes' => 'optional, text max 500',
            'workers' => 'required array, 1 to 60; each: {worker_id: id of an active worker (from the /labour page), no repeats; days: number 0.25 to 31; rate: taka per day 0 to 1000000}',
        ],
        'ability' => 'post-daily',
    ],

    'labour_log_delete' => [
        'method' => 'DELETE',
        'route' => 'labour.logs.destroy',
        'params' => ['log' => 'work log id (from the /labour page)'],
        'label' => 'শ্রমিকের কাজের লেখা মোছা',
        'does' => 'Delete one work log. The app forbids it once its wages are paid, or once it is more than a day old.',
        'fields' => [],
        'ability' => 'post-daily',
    ],

    'diary_note' => [
        'method' => 'POST',
        'route' => 'diary.notes.store',
        'params' => [],
        'label' => 'ডায়েরিতে লেখা',
        'does' => 'Write a farm diary note (today, a mistake not to repeat, a lesson, an idea, a health note), optionally about a category or an animal and with a follow-up date. Photos and voice notes can only be added from the page.',
        'fields' => [
            'date' => 'required, YYYY-MM-DD, today or earlier',
            'kind' => 'required, one of: daily (আজকের কথা), mistake (ভুল — আর করা যাবে না), lesson (শিক্ষা), idea (নতুন চিন্তা), health (স্বাস্থ্য / চিকিৎসা)',
            'title' => 'required, text max 160',
            'body' => 'optional, text max 5000',
            'cost_center_id' => 'optional, category id (list_cost_centers)',
            'animal_id' => 'optional, animal id (from the /animals page)',
            'follow_up_on' => 'optional, YYYY-MM-DD: when to look at it again',
        ],
        'ability' => 'post-daily',
    ],

    'diary_note_update' => [
        'method' => 'PUT',
        'route' => 'diary.notes.update',
        'params' => ['note' => 'diary note id (from the /diary page)'],
        'label' => 'ডায়েরির নোট বদলানো',
        'does' => 'Rewrite a diary note (the whole form again). Do not send done here; use diary_note_done.',
        'fields' => [
            'date' => 'required, YYYY-MM-DD, today or earlier',
            'kind' => 'required, one of: daily, mistake, lesson, idea, health',
            'title' => 'required, text max 160',
            'body' => 'optional, text max 5000',
            'cost_center_id' => 'optional, category id (list_cost_centers)',
            'animal_id' => 'optional, animal id',
            'follow_up_on' => 'optional, YYYY-MM-DD',
        ],
        'ability' => 'post-daily',
    ],

    'diary_note_done' => [
        'method' => 'PUT',
        'route' => 'diary.notes.update',
        'params' => ['note' => 'diary note id (from the /diary page)'],
        'label' => 'ডায়েরির নোট হয়ে গেছে / খোলা',
        'does' => 'Mark a diary note (its follow-up) as done, or open it again. Nothing else changes.',
        'fields' => [
            'done' => 'required, boolean: true = done now, false = not done',
        ],
        'ability' => 'post-daily',
    ],

    // ---------------------------------------------------------------- Animals, herd, money forms (can:post-entries)

    'animal_add' => [
        'method' => 'POST',
        'route' => 'animals.store',
        'params' => [],
        'label' => 'পশু যোগ / কেনা',
        'does' => 'Add an animal (or several bought together at one price) to the herd in a category. A purchase with a cost posts an animal_purchase entry (livestock 1400 debit, the money place credit); acquisition opening with a cost posts an opening-balance entry; born costs nothing. Count above 1 makes one entry and one card per animal with the next tags. Can also open a new fattening batch, save a first weight and a known pregnancy. Vouchers can only be attached from the page.',
        'fields' => [
            'tag' => 'optional, text max 30, unique; empty = the next running tag of the category (M-04, G-02 ...). Ignored when count > 1',
            'count' => 'optional, integer 1 to 50 (default 1): how many bought together; cost is then the total for all. born is always 1',
            'name' => 'optional, text max 60 (single animal only)',
            'sex' => 'required, one of: female, male',
            'breed' => 'optional, text max 60',
            'cost_center_id' => 'required, a category that holds animals (list_cost_centers: গাভী, বকনা, মোটাতাজা, বাছুর ...)',
            'acquisition' => 'required, one of: purchase (ক্রয়), born (খামারে জন্ম), opening (আগে থেকেই ছিল)',
            'acquired_on' => 'required, YYYY-MM-DD, today or earlier',
            'birth_date' => 'optional, YYYY-MM-DD, today or earlier',
            'mother_id' => 'optional, animal id of the mother (single animal only)',
            'batch' => 'optional: id of an open fattening batch (from the /batches page), or "new" to open the next numbered batch of the category',
            'weight_kg' => 'optional, number 5 to 2000: first weight (single animal only)',
            'months_pregnant' => 'optional, number 0.5 to 9.5: already pregnant when bought (females)',
            'notes' => 'optional, text max 1000',
            'cost' => 'optional, taka 0 to 99999999: price paid (total for all when count > 1), or the value for opening; ignored for born',
            'paid_from_account_id' => 'required if acquisition=purchase; money place id it was paid from (list_accounts kind money)',
            'budget_head_id' => 'optional, budget head id (Udyog loan budget, from the /udyog page)',
        ],
        'ability' => 'post-entries',
    ],

    'animal_transfer' => [
        'method' => 'POST',
        'route' => 'animals.transfer',
        'params' => ['animal' => 'animal id (active; from the /animals page)'],
        'label' => 'পশুর ক্যাটাগরি বদল',
        'does' => 'Move an animal to another category from a date (e.g. a বকনা that calved becomes গাভী). If it has a book value, posts an animal_transfer entry moving that value between the categories; a fattening animal moved out leaves its batch. Refused if not active or already in that category.',
        'fields' => [
            'cost_center_id' => 'required, the new category id; must hold animals (list_cost_centers)',
            'date' => 'required, YYYY-MM-DD, today or earlier and not before it was acquired',
        ],
        'ability' => 'post-entries',
    ],

    'animal_sell' => [
        'method' => 'POST',
        'route' => 'animals.sell',
        'params' => ['animal' => 'animal id (active; from the /animals page)'],
        'label' => 'পশু বিক্রি',
        'does' => 'Sell an animal: posts an animal_sale entry (money place debit, animal sales income credit, and its book value moved from livestock to cost of animals sold), marks it sold. Refused if not active.',
        'fields' => [
            'date' => 'required, YYYY-MM-DD, today or earlier and not before it was acquired',
            'amount' => 'required, taka 0.01 to 999999999: the sale price',
            'money_account_id' => 'required, money place id the money came into (list_accounts kind money)',
            'party_id' => 'optional, buyer party id (list_parties)',
        ],
        'ability' => 'post-entries',
    ],

    'animal_death' => [
        'method' => 'POST',
        'route' => 'animals.death',
        'params' => ['animal' => 'animal id (active; from the /animals page)'],
        'label' => 'পশুর মৃত্যু লেখা',
        'does' => 'Record that an animal died: if it has a book value, posts an animal_death entry writing it off to animal loss; marks it dead. Refused if not active.',
        'fields' => [
            'date' => 'required, YYYY-MM-DD, today or earlier and not before it was acquired',
            'note' => 'optional, text max 200: cause',
        ],
        'ability' => 'post-entries',
    ],

    'cost_allocation' => [
        'method' => 'POST',
        'route' => 'allocation.store',
        'params' => [],
        'label' => 'সাধারণ খরচ ভাগ করা',
        'does' => 'Share one month of an overhead category (সাধারণ) costs out to other categories by weight: posts one allocation entry dated the month end (each pooled expense credited from the source and debited to the targets). Refused for a future month or when the month has nothing to share.',
        'fields' => [
            'source_id' => 'required, id of an overhead category (kind overhead, e.g. সাধারণ / SHADHARON; list_cost_centers)',
            'month' => 'required, YYYY-MM, not in the future',
            'method' => 'required, one of: animal_days (weights are animal-days, as the /allocation page shows), percent (weights are percentages)',
            'weights' => 'required object {category id: number 0 to 1000000}; at least one target above 0; the source itself is ignored',
        ],
        'ability' => 'post-entries',
    ],

    'batch_open' => [
        'method' => 'POST',
        'route' => 'batches.store',
        'params' => [],
        'label' => 'মোটাতাজা ব্যাচ খোলা',
        'does' => 'Open a numbered fattening batch in a category, with its target days and daily gain. No money entry; animals join it from animal_add.',
        'fields' => [
            'cost_center_id' => 'required, a category that holds animals (usually মোটাতাজা; list_cost_centers)',
            'name' => 'optional, text max 60 (empty: ব্যাচ-N)',
            'started_on' => 'required, YYYY-MM-DD, today or earlier',
            'target_days' => 'required, integer 7 to 730',
            'target_gain_kg' => 'optional, number 0 to 5: target kg gain per day',
            'closed_on' => 'optional, YYYY-MM-DD, today or earlier, not before started_on',
            'notes' => 'optional, text max 1000',
        ],
        'ability' => 'post-entries',
    ],

    'batch_update' => [
        'method' => 'PUT',
        'route' => 'batches.update',
        'params' => ['batch' => 'batch id (from the /batches page)'],
        'label' => 'মোটাতাজা ব্যাচ হালনাগাদ / বন্ধ',
        'does' => 'Change a fattening batch (whole form again), or close it by giving closed_on. Its category cannot change.',
        'fields' => [
            'name' => 'optional, text max 60',
            'started_on' => 'required, YYYY-MM-DD, today or earlier',
            'target_days' => 'required, integer 7 to 730',
            'target_gain_kg' => 'optional, number 0 to 5',
            'closed_on' => 'optional, YYYY-MM-DD, today or earlier, not before started_on',
            'notes' => 'optional, text max 1000',
        ],
        'ability' => 'post-entries',
    ],

    'debt_open' => [
        'method' => 'POST',
        'route' => 'debts.store',
        'params' => [],
        'label' => 'ধার / ঋণ খোলা',
        'does' => 'Open money lent out (direction out: the farm gave it, gets it back; an asset account under 1750) or a loan taken (direction in: the farm pays it back; a liability under 2200). Creates its own account, posts the first amount (lend or loan entry against the money place) and saves the instalment plan.',
        'fields' => [
            'direction' => 'required, one of: out (আমরা দিলাম — ফেরত পাবো), in (আমরা নিলাম — ফেরত দিতে হবে)',
            'person_name' => 'required, text max 120: the person or bank',
            'phone' => 'optional, text max 30',
            'purpose' => 'optional, text max 160',
            'party_id' => 'optional, party id (list_parties)',
            'date' => 'required, YYYY-MM-DD, today or earlier',
            'due_on' => 'optional, YYYY-MM-DD, on or after date: when it is to be settled',
            'amount' => 'required, taka 0.01 to 999999999',
            'money_account_id' => 'required, money place id the money left from (out) or came into (in) (list_accounts kind money)',
            'notes' => 'optional, text max 1000',
            'installments' => 'optional array, max 120; each: {due_on: YYYY-MM-DD, required; amount: taka 0 to 99999999, required}',
        ],
        'ability' => 'post-entries',
    ],

    'debt_move' => [
        'method' => 'POST',
        'route' => 'debts.move',
        'params' => ['debt' => 'debt id (dues_and_debts, debts list)'],
        'label' => 'ধার বাড়ানো / কিস্তি শোধ',
        'does' => 'On an open debt: give or take more (kind more), or settle part or all (kind settle: we get money back for out, we pay an instalment for in). Posts a lend, lend_return, loan or loan_repayment entry; settling fills the earliest instalments and closes the debt at zero. Settling more than the balance is refused.',
        'fields' => [
            'kind' => 'required, one of: more, settle',
            'amount' => 'required, taka 0.01 to 999999999',
            'money_account_id' => 'required, money place id (list_accounts kind money)',
            'date' => 'required, YYYY-MM-DD, today or earlier and not before the debt started',
            'note' => 'optional, text max 160',
        ],
        'ability' => 'post-entries',
    ],

    'debt_plan' => [
        'method' => 'PUT',
        'route' => 'debts.plan',
        'params' => ['debt' => 'debt id (dues_and_debts, debts list)'],
        'label' => 'ফেরতের পরিকল্পনা (কিস্তি) বদলানো',
        'does' => 'Set the due date, phone and notes of a debt and replace its unpaid instalment plan (instalments already partly paid stay). No money entry.',
        'fields' => [
            'due_on' => 'optional, YYYY-MM-DD (empty clears it)',
            'phone' => 'optional, text max 30 (empty keeps the old one)',
            'notes' => 'optional, text max 1000 (empty keeps the old one)',
            'installments' => 'optional array, max 120; each: {due_on: YYYY-MM-DD, required; amount: taka 0 to 99999999, required}; empty array removes the unpaid plan',
        ],
        'ability' => 'post-entries',
    ],

    'worker_add' => [
        'method' => 'POST',
        'route' => 'labour.workers.store',
        'params' => [],
        'label' => 'শ্রমিক যোগ',
        'does' => 'Add a worker (day labourer or monthly salaried) to the labour list. No money entry.',
        'fields' => [
            'name' => 'required, text max 120',
            'phone' => 'optional, text max 30',
            'kind' => 'required, one of: daily (দিনমজুর), monthly (মাসিক বেতন)',
            'daily_rate' => 'required if kind=daily; taka per day 0 to 1000000',
            'monthly_salary' => 'required if kind=monthly; taka 0 to 10000000',
            'cost_center_id' => 'optional, usual category id (list_cost_centers)',
            'is_active' => 'optional, boolean (default true)',
            'notes' => 'optional, text max 1000',
        ],
        'ability' => 'post-entries',
    ],

    'worker_update' => [
        'method' => 'PUT',
        'route' => 'labour.workers.update',
        'params' => ['worker' => 'worker id (from the /labour page)'],
        'label' => 'শ্রমিকের তথ্য বদলানো',
        'does' => 'Change a worker (whole form again), or stop them with is_active false.',
        'fields' => [
            'name' => 'required, text max 120',
            'phone' => 'optional, text max 30',
            'kind' => 'required, one of: daily, monthly',
            'daily_rate' => 'required if kind=daily; taka 0 to 1000000',
            'monthly_salary' => 'required if kind=monthly; taka 0 to 10000000',
            'cost_center_id' => 'optional, category id (list_cost_centers)',
            'is_active' => 'optional, boolean',
            'notes' => 'optional, text max 1000',
        ],
        'ability' => 'post-entries',
    ],

    'worker_pay' => [
        'method' => 'POST',
        'route' => 'labour.workers.pay',
        'params' => ['worker' => 'worker id (from the /labour page)'],
        'label' => 'মজুরি দেওয়া',
        'does' => 'Pay a worker all unpaid work logs (or only the chosen ones): posts one expense entry (wages 5300 debited per category, the money place credited) and marks the logs paid. Refused if nothing is owed.',
        'fields' => [
            'date' => 'required, YYYY-MM-DD, today or earlier',
            'money_account_id' => 'required, money place id paid from (list_accounts kind money)',
            'log_ids' => 'optional array of this worker unpaid work log ids (max 500; from the /labour page); empty = everything owed',
        ],
        'ability' => 'post-entries',
    ],

    'plot_add' => [
        'method' => 'POST',
        'route' => 'land.plots.store',
        'params' => [],
        'label' => 'জমি (প্লট) যোগ',
        'does' => 'Add a land plot (own, leased or sharecropped) with its area and lease details. No money entry: a lease payment is an expense entry.',
        'fields' => [
            'name' => 'required, text max 120',
            'cost_center_id' => 'optional, category id (list_cost_centers)',
            'area_decimals' => 'required, number 0.5 to 100000: area in শতাংশ (decimals)',
            'bigha_decimals' => 'optional, number 10 to 200: decimals per bigha for this plot, if different from the farm setting',
            'tenure' => 'required, one of: own (নিজের), lease (লিজ নেওয়া), share (বর্গা / ভাগে)',
            'owner_name' => 'optional, text max 120',
            'owner_phone' => 'optional, text max 30',
            'lease_from' => 'optional, YYYY-MM-DD',
            'lease_to' => 'optional, YYYY-MM-DD after lease_from',
            'yearly_rent' => 'optional, taka 0 to 99999999',
            'notes' => 'optional, text max 1000',
            'is_active' => 'optional, boolean',
        ],
        'ability' => 'post-entries',
    ],

    'plot_update' => [
        'method' => 'PUT',
        'route' => 'land.plots.update',
        'params' => ['plot' => 'plot id (from the /land page)'],
        'label' => 'জমির তথ্য বদলানো',
        'does' => 'Change a land plot (whole form again), or hide it with is_active false.',
        'fields' => [
            'name' => 'required, text max 120',
            'cost_center_id' => 'optional, category id',
            'area_decimals' => 'required, number 0.5 to 100000',
            'bigha_decimals' => 'optional, number 10 to 200',
            'tenure' => 'required, one of: own, lease, share',
            'owner_name' => 'optional, text max 120',
            'owner_phone' => 'optional, text max 30',
            'lease_from' => 'optional, YYYY-MM-DD',
            'lease_to' => 'optional, YYYY-MM-DD after lease_from',
            'yearly_rent' => 'optional, taka 0 to 99999999',
            'notes' => 'optional, text max 1000',
            'is_active' => 'optional, boolean',
        ],
        'ability' => 'post-entries',
    ],

    'season_start' => [
        'method' => 'POST',
        'route' => 'land.seasons.store',
        'params' => [],
        'label' => 'চাষের মৌসুম শুরু',
        'does' => 'Start a crop season (e.g. আমন ধান) on one or more plots, booked to a crop category. No money entry; its costs are entries and labour logs marked with the season.',
        'fields' => [
            'cost_center_id' => 'required, a crop category id (list_cost_centers)',
            'crop' => 'required, text max 60; the usual: ধান, আলু, সরিষা, ভুট্টা',
            'name' => 'required, text max 120, e.g. আমন ধান ২০২৬ (seasons: ধান আমন/বোরো/আউশ, আলু and সরিষা রবি, ভুট্টা রবি/খরিফ)',
            'variety' => 'optional, text max 120',
            'started_on' => 'required, YYYY-MM-DD, today or earlier',
            'sown_on' => 'optional, YYYY-MM-DD, not before started_on',
            'harvested_on' => 'optional, YYYY-MM-DD, not before started_on',
            'closed_on' => 'optional, YYYY-MM-DD, not before started_on, today or earlier',
            'target_mon_per_bigha' => 'optional, number 0 to 200',
            'notes' => 'optional, text max 1000',
            'plots' => 'required array, 1 to 30; each: {plot_id: plot id (from the /land page), no repeats; area_decimals: number 0.5 to 100000, the area of that plot used}',
        ],
        'ability' => 'post-entries',
    ],

    'season_update' => [
        'method' => 'PUT',
        'route' => 'land.seasons.update',
        'params' => ['season' => 'crop season id (from the /land page)'],
        'label' => 'মৌসুম হালনাগাদ / বন্ধ',
        'does' => 'Change a crop season (whole form again; the plots list replaces the old one), or close it with closed_on.',
        'fields' => [
            'cost_center_id' => 'required, crop category id',
            'crop' => 'required, text max 60',
            'name' => 'required, text max 120',
            'variety' => 'optional, text max 120',
            'started_on' => 'required, YYYY-MM-DD, today or earlier',
            'sown_on' => 'optional, YYYY-MM-DD, not before started_on',
            'harvested_on' => 'optional, YYYY-MM-DD, not before started_on',
            'closed_on' => 'optional, YYYY-MM-DD, not before started_on, today or earlier',
            'target_mon_per_bigha' => 'optional, number 0 to 200',
            'notes' => 'optional, text max 1000',
            'plots' => 'required array, 1 to 30; each: {plot_id, area_decimals: 0.5 to 100000}',
        ],
        'ability' => 'post-entries',
    ],

    'season_harvest' => [
        'method' => 'POST',
        'route' => 'land.seasons.harvest',
        'params' => ['season' => 'crop season id (from the /land page)'],
        'label' => 'ফসল তোলা (স্টকে)',
        'does' => 'Book a harvest: each output (paddy, straw ...) goes into stock at the given rate, one production entry each, credited to the season crop category; sets the harvest date. Rows without qty and rate are skipped; at least one is needed.',
        'fields' => [
            'date' => 'required, YYYY-MM-DD, today or earlier and not before the season started',
            'outputs' => 'required array, 1 to 10; each: {item_id: stock item id (stock_on_hand; e.g. ধান, খড় (নিজের জমির)), qty: number 0 to 9999999 in the item unit, rate: taka per unit 0 to 1000000 (today market rate)}',
        ],
        'ability' => 'post-entries',
    ],

    'crop_item_add' => [
        'method' => 'POST',
        'route' => 'land.items.store',
        'params' => [],
        'label' => 'নতুন ফসল / মাল যোগ (জমি)',
        'does' => 'Add a new crop produce or input as a stock item in kg (e.g. তিল, মসুর), booked like others of its kind (product to stock 1330, crop_input to 1320, feed kinds to 1300).',
        'fields' => [
            'name' => 'required, text max 80, unique among items',
            'kind' => 'required, one of: product (উৎপাদিত পণ্য), roughage (খড় / ভুসি জাতীয়), green (কাঁচা ঘাস), crop_input (বীজ / সার)',
        ],
        'ability' => 'post-entries',
    ],

    'goal_add' => [
        'method' => 'POST',
        'route' => 'diary.goals.store',
        'params' => [],
        'label' => 'লক্ষ্য রাখা',
        'does' => 'Set a farm goal with a start, target and current value (e.g. milk per day 40 to 60 litres); marked achieved when current reaches the target.',
        'fields' => [
            'title' => 'required, text max 160',
            'unit' => 'optional, text max 30 (লিটার, টাকা, টি ...)',
            'start_value' => 'required, number -99999999 to 99999999',
            'target_value' => 'required, number -99999999 to 99999999',
            'current_value' => 'optional, number (default start_value)',
            'due_on' => 'optional, YYYY-MM-DD',
            'cost_center_id' => 'optional, category id (list_cost_centers)',
            'notes' => 'optional, text max 1000',
        ],
        'ability' => 'post-entries',
    ],

    'goal_update' => [
        'method' => 'PUT',
        'route' => 'diary.goals.update',
        'params' => ['goal' => 'goal id (from the /diary page)'],
        'label' => 'লক্ষ্য হালনাগাদ',
        'does' => 'Change a goal or its progress (whole form again); achieved is set or cleared from the values.',
        'fields' => [
            'title' => 'required, text max 160',
            'unit' => 'optional, text max 30',
            'start_value' => 'required, number',
            'target_value' => 'required, number',
            'current_value' => 'optional, number (empty = start_value)',
            'due_on' => 'optional, YYYY-MM-DD',
            'cost_center_id' => 'optional, category id',
            'notes' => 'optional, text max 1000',
        ],
        'ability' => 'post-entries',
    ],

    // ---------------------------------------------------------------- Cancelling an entry (can:reverse-entries)

    'entry_reverse' => [
        'method' => 'POST',
        'route' => 'entries.reverse',
        'params' => ['entry' => 'journal entry id (list_entries / get_entry)'],
        'label' => 'এন্ট্রি বাতিল (উল্টো এন্ট্রি)',
        'does' => 'Cancel an entry by posting its exact reverse (a reversal entry) on the given date; the original stays, marked cancelled. Refused for an entry already cancelled or itself a reversal, for animal entries (fix from the animal card), for a lease whose monthly cost has started, and in a locked month. To fix an expense or income, correct_entry is better.',
        'fields' => [
            'reason' => 'required, text 3 to 200',
            'date' => 'required, YYYY-MM-DD, today or earlier',
        ],
        'ability' => 'reverse-entries',
    ],

    // ---------------------------------------------------------------- Setup and plans (can:manage-setup)

    'kurbani_eid' => [
        'method' => 'PUT',
        'route' => 'kurbani.eid',
        'params' => [],
        'label' => 'কুরবানির ঈদের তারিখ ও দর',
        'does' => 'Set the Eid-ul-Adha date and the expected sale price per kg live weight used by the কুরবানি planner. Empty fields go back to the app estimate.',
        'fields' => [
            'eid_date' => 'optional, YYYY-MM-DD, today or later',
            'price_per_kg' => 'optional, taka per kg 50 to 5000',
        ],
        'ability' => 'manage-setup',
    ],

    'udyog_terms' => [
        'method' => 'PUT',
        'route' => 'udyog.update',
        'params' => [],
        'label' => 'উদ্যোগ ঋণের তথ্য',
        'does' => 'Save the Udyog (government programme) loan terms: status, amount, rate, years, grant, application date. No money entry; status approved is only set by udyog_approve.',
        'fields' => [
            'status' => 'required, one of: applied (আবেদন করা হয়েছে), approved (অনুমোদন হয়েছে), declined (হয়নি / বাদ)',
            'loan' => 'required, taka 0.01 to 999999999',
            'rate' => 'required, percent per year 0 to 30',
            'years' => 'required, integer 1 to 20',
            'grant' => 'optional, taka 0 to 999999999',
            'applied_on' => 'optional, YYYY-MM-DD, today or earlier',
            'notes' => 'optional, text max 1000',
        ],
        'ability' => 'manage-setup',
    ],

    'udyog_approve' => [
        'method' => 'POST',
        'route' => 'udyog.approve',
        'params' => [],
        'label' => 'উদ্যোগ ঋণ অনুমোদন / টাকা এলো',
        'does' => 'The Udyog loan arrived: opens a loan debt (direction in) with yearly principal instalments from the saved terms, posts the loan entry into the money place, and marks the loan approved. Refused if already approved.',
        'fields' => [
            'date' => 'required, YYYY-MM-DD, today or earlier',
            'amount' => 'required, taka 0.01 to 999999999',
            'money_account_id' => 'required, money place id it came into (list_accounts kind money)',
        ],
        'ability' => 'manage-setup',
    ],

    'center_add' => [
        'method' => 'POST',
        'route' => 'setup.centers.store',
        'params' => [],
        'label' => 'নতুন ক্যাটাগরি / প্রজেক্ট',
        'does' => 'Add a category (cost center / project) under a parent, with a code and kind. (dropdown_add with type center is the quick way.)',
        'fields' => [
            'name' => 'required, text max 120',
            'code' => 'required, text max 40, only A-Z 0-9 - _, unique (e.g. CHHAGOL)',
            'kind' => 'required, one of: group (প্রজেক্ট গ্রুপ), livestock (পশুপালন), crop (চাষাবাদ / ঘাস), fishery (মৎস্য), processing (প্রক্রিয়াজাত পণ্য), store (দোকান / বিক্রয়), overhead (সাধারণ, shared later), other (অন্যান্য)',
            'parent_id' => 'optional, parent category id (list_cost_centers; usually FARM or GORU)',
            'holds_animals' => 'optional, boolean: animals can be kept in it',
            'is_active' => 'optional, boolean',
            'sort' => 'optional, integer 0 to 9999',
            'description' => 'optional, text max 255',
        ],
        'ability' => 'manage-setup',
    ],

    'center_update' => [
        'method' => 'PUT',
        'route' => 'setup.centers.update',
        'params' => ['center' => 'category id (list_cost_centers)'],
        'label' => 'ক্যাটাগরি বদলানো',
        'does' => 'Change a category (whole form again; send holds_animals and is_active with their current values). Refused: changing the code of an app category (FARM, GORU, GAVI, BOKNA, MOTATAJA, BACHUR, GHAS, SHADHARON), moving it under its own child, or holds_animals false while it has active animals.',
        'fields' => [
            'name' => 'required, text max 120',
            'code' => 'required, text max 40, only A-Z 0-9 - _, unique',
            'kind' => 'required, one of: group, livestock, crop, fishery, processing, store, overhead, other',
            'parent_id' => 'optional, parent category id',
            'holds_animals' => 'boolean; send its current value (left out, the form treats it as false and refuses a category with active animals)',
            'is_active' => 'optional, boolean',
            'sort' => 'optional, integer 0 to 9999',
            'description' => 'optional, text max 255',
        ],
        'ability' => 'manage-setup',
    ],

    'land_bigha' => [
        'method' => 'PUT',
        'route' => 'setup.land.bigha',
        'params' => [],
        'label' => 'এক বিঘা কত শতাংশ',
        'does' => 'Set how many decimals (শতাংশ) make one bigha for the whole farm (land reports and yields per bigha).',
        'fields' => [
            'decimals' => 'required, number 10 to 200 (often 33)',
        ],
        'ability' => 'manage-setup',
    ],

    'center_toggle' => [
        'method' => 'POST',
        'route' => 'setup.centers.toggle',
        'params' => ['center' => 'category id (list_cost_centers)'],
        'label' => 'ক্যাটাগরি চালু / বন্ধ',
        'does' => 'Switch a category off (hidden from lists, history kept) or back on. Refused to switch off FARM or SHADHARON, or one that still has active animals.',
        'fields' => [],
        'ability' => 'manage-setup',
    ],

    'center_move' => [
        'method' => 'POST',
        'route' => 'setup.centers.move',
        'params' => ['center' => 'category id (list_cost_centers)'],
        'label' => 'ক্যাটাগরির ক্রম বদল',
        'does' => 'Move a category one place up or down among its siblings in the lists.',
        'fields' => [
            'direction' => 'required, one of: up, down',
        ],
        'ability' => 'manage-setup',
    ],

    'center_delete' => [
        'method' => 'DELETE',
        'route' => 'setup.centers.destroy',
        'params' => ['center' => 'category id (list_cost_centers)'],
        'label' => 'ক্যাটাগরি মোছা',
        'does' => 'Delete a category that was never used. Refused for app categories and for any with entries, stock movements, animals (now or before), batches, milk, lease schedules or child categories; switch those off with center_toggle instead. Diary notes, goals and reminders on it are let go.',
        'fields' => [],
        'ability' => 'manage-setup',
    ],

    'item_add' => [
        'method' => 'POST',
        'route' => 'setup.items.store',
        'params' => [],
        'label' => 'নতুন মাল (স্টক আইটেম)',
        'does' => 'Add a stock item with its unit, kind, stock account and expense head. (dropdown_add with type item picks the accounts by itself.)',
        'fields' => [
            'name' => 'required, text max 120, unique among items',
            'unit' => 'required, one of: kg (কেজি), liter (লিটার), pcs (পিস), bag (বস্তা), dose (ডোজ)',
            'kind' => 'required, one of: roughage (খড় / ভুসি), concentrate (দানাদার খাদ্য), green (কাঁচা ঘাস), medicine (ঔষধ ও টিকা), crop_input (বীজ / সার), product (উৎপাদিত পণ্য), other (অন্যান্য)',
            'inventory_account_id' => 'required, id of a stock account (subtype inventory: 1300 খাদ্য স্টক, 1310 ঔষধ ও টিকা স্টক, 1320 বীজ সার স্টক, 1330 উৎপাদিত পণ্যের স্টক; ids on /setup/accounts)',
            'expense_account_id' => 'required, an expense head id it is booked to when used (list_accounts kind expense)',
            'reorder_level' => 'optional, number 0 or more: warn when stock falls to this',
        ],
        'ability' => 'manage-setup',
    ],

    'item_update' => [
        'method' => 'PUT',
        'route' => 'setup.items.update',
        'params' => ['item' => 'stock item id (stock_on_hand)'],
        'label' => 'মালের তথ্য বদলানো',
        'does' => 'Rename a stock item, change its reorder level, or hide it (is_active false).',
        'fields' => [
            'name' => 'required, text max 120, unique among items',
            'reorder_level' => 'optional, number 0 or more (empty clears it)',
            'is_active' => 'optional, boolean',
        ],
        'ability' => 'manage-setup',
    ],

    'account_add' => [
        'method' => 'POST',
        'route' => 'setup.accounts.store',
        'params' => [],
        'label' => 'নতুন হিসাব খাত',
        'does' => 'Add an account (খাত) under a top-level group, with its own code; it takes the group type. (dropdown_add with type account picks the code by itself.)',
        'fields' => [
            'parent_id' => 'required, id of a top-level account: 1000 সম্পদ (asset), 2000 দায় (liability), 3000 মূলধন (equity), 4000 আয় (income), 5000 ব্যয় (expense); ids on /setup/accounts',
            'code' => 'required, text max 20, digits and - only, unique (e.g. 5995)',
            'name' => 'required, text max 120',
            'subtype' => 'optional, one of: cash, bank, wallet, person (money places), inventory, fixed_asset, land',
        ],
        'ability' => 'manage-setup',
    ],

    'account_update' => [
        'method' => 'PUT',
        'route' => 'setup.accounts.update',
        'params' => ['account' => 'account id (list_accounts, or /setup/accounts)'],
        'label' => 'হিসাব খাত বদলানো / বন্ধ',
        'does' => 'Rename an account or switch it off (is_active false hides it from forms). Refused to switch off cash 1100, receivable 1200, livestock 1400, payable 2100 and internal income 4950.',
        'fields' => [
            'name' => 'required, text max 120',
            'is_active' => 'required, boolean',
        ],
        'ability' => 'manage-setup',
    ],

    'party_add' => [
        'method' => 'POST',
        'route' => 'setup.parties.store',
        'params' => [],
        'label' => 'নতুন পক্ষ (ক্রেতা / সরবরাহকারী)',
        'does' => 'Add a party: a customer, supplier, investor, lender, employee or other, with contact details.',
        'fields' => [
            'type' => 'required, one of: customer (ক্রেতা), supplier (সরবরাহকারী), investor (বিনিয়োগকারী / অংশীদার), lender (ঋণদাতা / ব্যাংক), employee (কর্মী), other (অন্যান্য)',
            'name' => 'required, text max 120',
            'phone' => 'optional, text max 30',
            'address' => 'optional, text max 255',
            'notes' => 'optional, text max 255',
        ],
        'ability' => 'manage-setup',
    ],

    'party_update' => [
        'method' => 'PUT',
        'route' => 'setup.parties.update',
        'params' => ['party' => 'party id (list_parties)'],
        'label' => 'পক্ষের তথ্য বদলানো',
        'does' => 'Change a party contact details, or hide it (is_active false). Its type cannot change here.',
        'fields' => [
            'name' => 'required, text max 120',
            'phone' => 'optional, text max 30',
            'address' => 'optional, text max 255',
            'notes' => 'optional, text max 255',
            'is_active' => 'required, boolean',
        ],
        'ability' => 'manage-setup',
    ],

    'budget_head_update' => [
        'method' => 'PUT',
        'route' => 'setup.budget.update',
        'params' => ['head' => 'budget head id (from the /udyog page)'],
        'label' => 'বাজেট খাত বদলানো',
        'does' => 'Change a budget head (Udyog loan budget line): name, details and approved amount.',
        'fields' => [
            'name' => 'required, text max 120',
            'details' => 'optional, text max 255',
            'approved_amount' => 'required, taka 0 to 99999999',
        ],
        'ability' => 'manage-setup',
    ],

    'money_place_add' => [
        'method' => 'POST',
        'route' => 'setup.money.store',
        'params' => [],
        'label' => 'নতুন টাকার জায়গা',
        'does' => 'Add a place money is kept (cash box, bank account, bKash/Nagad wallet, money with a person) as an asset account in 1101-1199. With an opening amount, posts an opening entry (the place debit, opening balance credit) on opening_date.',
        'fields' => [
            'name' => 'required, text max 120, unique among accounts',
            'kind' => 'required, one of: cash (নগদ, হাতে), bank (ব্যাংক), wallet (মোবাইল ওয়ালেট), person (কারো কাছে রাখা)',
            'opening' => 'optional, taka 0 to 999999999: money already there before the books started',
            'opening_date' => 'required with opening; YYYY-MM-DD, today or earlier',
        ],
        'ability' => 'manage-setup',
    ],

    // ---------------------------------------------------------------- A dropdown's own add / rename / remove

    'dropdown_add' => [
        'method' => 'POST',
        'route' => 'manage.store',
        'params' => ['type' => 'one of: account (expense/income head), money (money place), center (category), party, item (stock item), worker'],
        'label' => 'তালিকায় নতুন নাম যোগ',
        'does' => 'Quick add from a dropdown: a new head, money place, category, party, stock item or day worker by name, with codes and accounts picked by the app. account, money and center need manage-setup; party, item and worker need post-entries (checked by the controller). Refused if the name already exists.',
        'fields' => [
            'name' => 'required, text max 120, not already used for that type',
            'extra' => 'optional object, by type: account {group: top-level code 5000 expense (default), 4000 income, 1000 asset, 2000 liability}; money {kind: cash, bank, wallet, person (default)}; center {parent: parent category code, default FARM}; party {party_type: customer, supplier, investor, lender, employee, other (default)}; item {unit: kg (default), liter, pcs, bag, dose; kind: roughage, concentrate, green, medicine, crop_input, product, other (default)}; worker: nothing (added as a daily worker)',
        ],
        'ability' => 'manage-setup or post-entries, by type',
    ],

    'dropdown_rename' => [
        'method' => 'PUT',
        'route' => 'manage.update',
        'params' => [
            'type' => 'one of: account, money, center, party, item, worker',
            'id' => 'its id (list_accounts, list_cost_centers, list_parties, stock_on_hand, or the /labour page for workers)',
        ],
        'label' => 'তালিকার নাম বদলানো',
        'does' => 'Rename a head, money place, category, party, stock item or worker. Old entries show the new name. Refused if the name is already used.',
        'fields' => [
            'name' => 'required, text max 120',
        ],
        'ability' => 'manage-setup or post-entries, by type',
    ],

    'dropdown_remove' => [
        'method' => 'DELETE',
        'route' => 'manage.destroy',
        'params' => [
            'type' => 'one of: account, money, center, party, item, worker',
            'id' => 'its id',
        ],
        'label' => 'তালিকা থেকে সরানো',
        'does' => 'Remove a choice from its dropdown: deleted if never used, hidden (is_active false) if anything in the books uses it, so old entries stay right. Refused for the app own accounts and categories, a money place that still holds money, or a category that still has animals.',
        'fields' => [],
        'ability' => 'manage-setup or post-entries, by type',
    ],

    // ---------------------------------------------------------------- Reminders (everyone signed in)

    'reminder_add' => [
        'method' => 'POST',
        'route' => 'reminders.store',
        'params' => [],
        'label' => 'মনে করিয়ে দিন (রিমাইন্ডার)',
        'does' => 'Set a reminder that rings as a phone notification at a time, once, daily or weekly; optionally an alarm that rings again until done, and about a category or animal.',
        'fields' => [
            'title' => 'required, text max 160',
            'body' => 'optional, text max 1000',
            'due_at' => 'required, date and time (YYYY-MM-DD HH:MM, farm time), not more than a day in the past',
            'repeat' => 'required, one of: none (একবার), daily (প্রতিদিন), weekly (প্রতি সপ্তাহে)',
            'alarm' => 'optional, boolean: ring again every 2 minutes (up to 10 times) until marked done',
            'for_user_id' => 'optional, user id of the one person it is for (then it goes to them and the writer); empty = everyone on daily work',
            'cost_center_id' => 'optional, category id (list_cost_centers)',
            'animal_id' => 'optional, animal id (from the /animals page)',
        ],
        'ability' => null,
    ],

    'reminder_edit' => [
        'method' => 'PATCH',
        'route' => 'reminders.edit',
        'params' => ['reminder' => 'reminder id (from the /reminders page)'],
        'label' => 'রিমাইন্ডার বদলানো',
        'does' => 'Change a reminder (whole form again); it rings afresh at the new time and is no longer done. Only a reminder this person can see or wrote.',
        'fields' => [
            'title' => 'required, text max 160',
            'body' => 'optional, text max 1000',
            'due_at' => 'required, date and time (YYYY-MM-DD HH:MM)',
            'repeat' => 'required, one of: none, daily, weekly',
            'alarm' => 'optional, boolean',
            'for_user_id' => 'optional, user id; empty = everyone on daily work',
            'cost_center_id' => 'optional, category id',
            'animal_id' => 'optional, animal id',
        ],
        'ability' => null,
    ],

    'reminder_mark' => [
        'method' => 'PUT',
        'route' => 'reminders.update',
        'params' => ['reminder' => 'reminder id (from the /reminders page)'],
        'label' => 'রিমাইন্ডার হয়ে গেছে / পরে',
        'does' => 'Mark a reminder done, undo that, or snooze it to ring again after some minutes.',
        'fields' => [
            'action' => 'required, one of: done, undo, snooze',
            'minutes' => 'required if action=snooze; integer 5 to 20160',
        ],
        'ability' => null,
    ],

    'reminder_delete' => [
        'method' => 'DELETE',
        'route' => 'reminders.destroy',
        'params' => ['reminder' => 'reminder id (from the /reminders page)'],
        'label' => 'রিমাইন্ডার মোছা',
        'does' => 'Delete a reminder for good. Only a reminder this person can see or wrote.',
        'fields' => [],
        'ability' => null,
    ],

];
