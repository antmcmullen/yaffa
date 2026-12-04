<?php

use App\Models\User;

/**
 * User settings > Next financial year starts on: one date that repeats every year.
 *
 * @return array<string, mixed>
 */
function financialYearSettingPayload(array $overrides = []): array
{
    return [
        'language' => 'en',
        'locale' => 'en-US',
        'start_date' => '2021-01-01',
        'end_date' => '2051-12-31',
        'account_details_date_range' => 'thisFinancialYear',
        'auto_merge_standard_transaction_items' => false,
        ...$overrides,
    ];
}

beforeEach(function () {
    $this->travelTo('2026-12-03 12:00');
    $this->user = User::factory()->create();
});

it('saves the date and answers with the next start', function (string $date, string $next) {
    $this->actingAs($this->user)
        ->patchJson(route('api.v1.users.me.settings'), financialYearSettingPayload(['financial_year_start' => $date]))
        ->assertOk()
        ->assertJsonPath('data.financial_year_start', $next)
        ->assertJsonPath('data.account_details_date_range', 'thisFinancialYear');

    expect($this->user->fresh()->nextFinancialYearStart())->toBe($next);
})->with([
    'the next start' => ['2027-04-06', '2027-04-06'],
    'a past start' => ['2020-04-06', '2027-04-06'],
    'a calendar year' => ['2027-01-01', '2027-01-01'],
    'today' => ['2026-12-03', '2027-12-03'],
]);

it('rolls over once the new financial year has started', function () {
    $this->user->update(['financial_year_start' => '2027-04-06']);

    $this->travelTo('2027-04-05 23:00');
    expect($this->user->financialYear()->label())->toBe('2026/27')
        ->and($this->user->nextFinancialYearStart())->toBe('2027-04-06');

    $this->travelTo('2027-04-06 01:00');
    expect($this->user->financialYear()->label())->toBe('2027/28')
        ->and($this->user->nextFinancialYearStart())->toBe('2028-04-06');
});

it('keeps the date when a request leaves it out and clears it on null', function () {
    $this->user->update(['financial_year_start' => '2027-04-06']);

    $this->actingAs($this->user)
        ->patchJson(route('api.v1.users.me.settings'), financialYearSettingPayload())
        ->assertOk()
        ->assertJsonPath('data.financial_year_start', '2027-04-06');

    $this->actingAs($this->user)
        ->patchJson(route('api.v1.users.me.settings'), financialYearSettingPayload(['financial_year_start' => null]))
        ->assertOk()
        ->assertJsonPath('data.financial_year_start', null);
    expect($this->user->fresh()->financialYear()->isCalendarYear())->toBeTrue();
});

it('rejects a date that cannot repeat every year', function (string $date) {
    $this->actingAs($this->user)
        ->patchJson(route('api.v1.users.me.settings'), financialYearSettingPayload(['financial_year_start' => $date]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('financial_year_start');
})->with(['2028-02-29', '06-04-2027', 'April']);
