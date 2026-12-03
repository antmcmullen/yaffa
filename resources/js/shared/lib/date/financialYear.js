/**
 * The financial year containing a date, or the one `offset` years from it.
 *
 * @param {Date} date
 * @param {string|null} [startsOn] any day the financial year starts on (YYYY-MM-DD); only its day and
 *   month count, and without it the financial year is the calendar year
 * @param {number} [offset]
 * @returns {{ start: Date, end: Date }}
 */
export function financialYear(date, startsOn = null, offset = 0) {
  const [, month, day] = (startsOn || '2000-01-01').split('-').map(Number);
  const startsThisYear = new Date(date.getFullYear(), month - 1, day) <= date;
  const year = date.getFullYear() - (startsThisYear ? 0 : 1) + offset;

  return {
    start: new Date(year, month - 1, day),
    end: new Date(year + 1, month - 1, day - 1),
  };
}
