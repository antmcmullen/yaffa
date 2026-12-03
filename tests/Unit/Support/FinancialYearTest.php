<?php

use App\Support\FinancialYear;
use Carbon\Carbon;

it('finds the financial year a date falls in', function (string $date, ?string $startsOn, string $start, string $end, string $label) {
    $year = FinancialYear::containing(Carbon::parse($date), $startsOn === null ? null : Carbon::parse($startsOn));

    expect($year->start->toDateString())->toBe($start)
        ->and($year->end->toDateString())->toBe($end)
        ->and($year->label())->toBe($label);
})->with([
    'last day' => ['2027-04-05 23:59', '2027-04-06', '2026-04-06', '2027-04-05', '2026/27'],
    'first day' => ['2027-04-06 00:00', '2027-04-06', '2027-04-06', '2028-04-05', '2027/28'],
    'the year of the setting does not matter' => ['2026-12-03', '2031-04-06', '2026-04-06', '2027-04-05', '2026/27'],
    'a setting of 1 January' => ['2026-12-03', '2027-01-01', '2026-01-01', '2026-12-31', '2026'],
    'no setting' => ['2026-12-03', null, '2026-01-01', '2026-12-31', '2026'],
    'across a century' => ['1999-06-01', '2027-04-06', '1999-04-06', '2000-04-05', '1999/00'],
]);

it('moves to the previous and the next financial year', function () {
    $year = FinancialYear::containing(Carbon::parse('2024-02-10'), Carbon::parse('2027-03-01'));

    // 2024 is a leap year
    expect($year->end->toDateString())->toBe('2024-02-29')
        ->and($year->previous()->start->toDateString())->toBe('2022-03-01')
        ->and($year->previous()->end->toDateString())->toBe('2023-02-28')
        ->and($year->next()->start->toDateString())->toBe('2024-03-01');
});
