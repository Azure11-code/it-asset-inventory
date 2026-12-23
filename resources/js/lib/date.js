/**
 * How dates are written everywhere a person reads them.
 *
 * The month always comes first — "December 14, 2026", never "2026-12-14"
 * and never "14/12/2026". The machine ordering is kept on the wire, where
 * date inputs and sorting need it; it is turned into something readable
 * here, at the last moment before it reaches a screen.
 *
 * The parsing is done by hand rather than with `new Date(value)`. That
 * constructor reads a bare "2026-12-14" as midnight UTC, so anywhere west
 * of Greenwich it prints the day before — a silent off-by-one in exactly
 * the fields people check dates against.
 */

const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June',
                'July', 'August', 'September', 'October', 'November', 'December'];

/** What to show when there is no date at all. */
export const NO_DATE = '—';

/** Pull the parts out of "2026-12-14" or "2026-12-14 15:45" without a timezone. */
const parts = (value) => {
    const m = /^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}))?/.exec(String(value ?? '').trim());
    if (! m) return null;

    const month = MONTHS[Number(m[2]) - 1];
    if (! month) return null;

    return {
        month,
        day:    Number(m[3]),
        year:   m[1],
        hour:   m[4] === undefined ? null : Number(m[4]),
        minute: m[5],
    };
};

/** "December 14, 2026" — for headings and detail rows, where there is room. */
export const formatDate = (value, fallback = NO_DATE) => {
    const p = parts(value);
    if (! p) return value || fallback;

    return `${p.month} ${p.day}, ${p.year}`;
};

/** "Dec 14, 2026" — for table cells and captions, where there is not. */
export const formatDateShort = (value, fallback = NO_DATE) => {
    const p = parts(value);
    if (! p) return value || fallback;

    return `${p.month.slice(0, 3)} ${p.day}, ${p.year}`;
};

/** "Dec 14, 2026 3:45 PM" — for the times things were recorded. */
export const formatDateTime = (value, fallback = NO_DATE) => {
    const p = parts(value);
    if (! p) return value || fallback;

    const date = formatDateShort(value, fallback);
    if (p.hour === null) return date;

    const suffix = p.hour < 12 ? 'AM' : 'PM';
    const hour   = p.hour % 12 === 0 ? 12 : p.hour % 12;

    return `${date} ${hour}:${p.minute} ${suffix}`;
};

/**
 * "12/23/2026" — where the space is too tight to spell the month out.
 *
 * Month first, like every other date here. Padded to two digits so a
 * column of them lines up: a printed label is read down the column, and
 * "1/5/2026" beside "12/23/2026" does not sit straight.
 */
export const formatDateNumeric = (value, fallback = NO_DATE) => {
    const p = parts(value);
    if (! p) return value || fallback;

    const month = String(MONTHS.indexOf(p.month) + 1).padStart(2, '0');

    return `${month}/${String(p.day).padStart(2, '0')}/${p.year}`;
};
