# Financial year

**User settings → Next financial year starts on** (`users.financial_year_start`, nullable date) sets the day a
user's financial year starts, e.g. 6 April 2027 or 1 January 2027.

- The date repeats every year, so only its day and month count. 29 February is rejected, because not every
  year has it.
- `null` (the default) means the calendar year.
- The settings API and `window.YAFFA.userSettings.financial_year_start` give the **next** start
  (`User::nextFinancialYearStart()`), not the stored date. The setting therefore never goes stale: on
  6 April 2027 it becomes 6 April 2028.

## Code

- `App\Support\FinancialYear`: one financial year (`start`, `end`, `label()`: `2026/27`, or `2026` for a
  calendar year). `User::financialYear($date)` gives the one a date falls in.
- `resources/js/shared/lib/date/financialYear.js`: the same rule for the frontend.

## Where it is used

- The date presets `thisFinancialYear`, `thisFinancialYearToDate` and `previousFinancialYear`
  (`config/yaffa.php`, calculated in `presetDates.js`), wherever date presets are offered.
- The auditor page: default date range, year buttons and the grouping of the statement months. See
  [paperless-auditor](../paperless-auditor/README.md).

Reports that aggregate by year (budget chart, cash flow) still use calendar years.

## Tests

`tests/Unit/Support/FinancialYearTest.php`, `tests/Feature/FinancialYearSettingTest.php`,
`resources/js/shared/lib/date/presetDates.test.js`.
