import assert from 'node:assert/strict';
import { afterEach, test } from 'node:test';
import presetCalculators from './presetDates.js';

const iso = (date) =>
  [
    date.getFullYear(),
    String(date.getMonth() + 1).padStart(2, '0'),
    String(date.getDate()).padStart(2, '0'),
  ].join('-');

const range = (preset, date, startsOn) => {
  globalThis.window = {
    YAFFA: { userSettings: { financial_year_start: startsOn } },
  };
  const { start, end } = presetCalculators[preset](date);
  return [iso(start), iso(end)];
};

afterEach(() => {
  delete globalThis.window;
});

test('a financial year starts on the same day every year', () => {
  const dayBefore = new Date(2027, 3, 5, 23, 59);
  const firstDay = new Date(2027, 3, 6, 0, 0);

  assert.deepEqual(range('thisFinancialYear', dayBefore, '2027-04-06'), [
    '2026-04-06',
    '2027-04-05',
  ]);
  assert.deepEqual(range('thisFinancialYear', firstDay, '2027-04-06'), [
    '2027-04-06',
    '2028-04-05',
  ]);
});

test('the previous financial year and the year to date follow the setting', () => {
  const date = new Date(2026, 11, 3, 12);

  assert.deepEqual(range('previousFinancialYear', date, '2027-04-06'), [
    '2025-04-06',
    '2026-04-05',
  ]);
  assert.deepEqual(range('thisFinancialYearToDate', date, '2027-04-06'), [
    '2026-04-06',
    '2026-12-03',
  ]);
});

test('without the setting the financial year is the calendar year', () => {
  const date = new Date(2026, 11, 3, 12);

  assert.deepEqual(range('thisFinancialYear', date, null), [
    '2026-01-01',
    '2026-12-31',
  ]);
  assert.deepEqual(
    range('thisFinancialYear', date, '2027-01-01'),
    range('thisYear', date, null),
  );
});
