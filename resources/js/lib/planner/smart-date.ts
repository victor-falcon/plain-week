import { readLeading } from './smart-phrase';

export type ParsedTaskDate = {
    text: string;
    /** 'YYYY-MM-DD', or null when the text does not start with a date. */
    date: string | null;
};

/** Month numbers (1–12) by lowercase English and Spanish name. */
const MONTHS: Record<string, number> = {
    jan: 1,
    january: 1,
    ene: 1,
    enero: 1,
    feb: 2,
    february: 2,
    febrero: 2,
    mar: 3,
    march: 3,
    marzo: 3,
    apr: 4,
    april: 4,
    abr: 4,
    abril: 4,
    may: 5,
    mayo: 5,
    jun: 6,
    june: 6,
    junio: 6,
    jul: 7,
    july: 7,
    julio: 7,
    aug: 8,
    august: 8,
    ago: 8,
    agosto: 8,
    sep: 9,
    sept: 9,
    september: 9,
    septiembre: 9,
    setiembre: 9,
    oct: 10,
    october: 10,
    octubre: 10,
    nov: 11,
    november: 11,
    noviembre: 11,
    dec: 12,
    december: 12,
    dic: 12,
    diciembre: 12,
};

/** A "DD MMM" date phrase, with an optional dot after the month ("5 ene."). */
const DAY_MONTH = /^(\d{1,2}) (\p{L}+)\.?$/u;

/** The day and weekday words of one language. */
type DateWords = {
    /** Phrases for a day counted from today: 0 today, 1 tomorrow, 2 the day after. */
    relative: Readonly<Record<string, number>>;
    /** Full weekday names, by ISO number (1 Monday … 7 Sunday). */
    weekdays: Readonly<Record<string, number>>;
    /**
     * Short weekday forms, by ISO number. At the end of the text they need a
     * prefix ("Dentist on thu", "Cena el vie"): alone they are too often a
     * name or a word ("Lunch with Dom").
     */
    shortWeekdays: Readonly<Record<string, number>>;
    /**
     * Words that may lead any date and belong to it, so they leave the title
     * with it ("Plan for today", "Tareas de hoy", "Comprar pan para mañana").
     */
    prefixes: readonly string[];
    /** Words that may lead a weekday or a "DD MMM" date ("on Monday", "el 5 dic"). */
    dayPrefixes: readonly string[];
    /**
     * After one of these words (or after a weekday) a weekday or relative
     * word is part of a sentence ("every Monday", "por la mañana", "martes y
     * jueves"), so it stays as text.
     */
    notAfter: readonly string[];
};

/**
 * English and Spanish, both always read. Short forms that are common words
 * are left out: "sun", "sat" (English) and "mar" (Spanish "sea", and March in
 * "5 mar").
 */
const DATE_WORDS: readonly DateWords[] = [
    {
        relative: {
            today: 0,
            tomorrow: 1,
            'day after tomorrow': 2,
            'the day after tomorrow': 2,
        },
        weekdays: {
            monday: 1,
            tuesday: 2,
            wednesday: 3,
            thursday: 4,
            friday: 5,
            saturday: 6,
            sunday: 7,
        },
        shortWeekdays: {
            mon: 1,
            tue: 2,
            tues: 2,
            wed: 3,
            thu: 4,
            thur: 4,
            thurs: 4,
            fri: 5,
        },
        prefixes: ['for', 'by', 'until', 'due'],
        dayPrefixes: ['on', 'this'],
        notAfter: [
            'every',
            'each',
            'other',
            'next',
            'last',
            'and',
            'or',
            '&',
            '/',
        ],
    },
    {
        relative: {
            hoy: 0,
            mañana: 1,
            manana: 1,
            'pasado mañana': 2,
            'pasado manana': 2,
        },
        weekdays: {
            lunes: 1,
            martes: 2,
            miércoles: 3,
            miercoles: 3,
            jueves: 4,
            viernes: 5,
            sábado: 6,
            sabado: 6,
            domingo: 7,
        },
        shortWeekdays: {
            lun: 1,
            mié: 3,
            mie: 3,
            jue: 4,
            vie: 5,
            sáb: 6,
            sab: 6,
            dom: 7,
        },
        prefixes: ['para', 'hasta', 'de'],
        dayPrefixes: ['el', 'este', 'del', 'para el', 'hasta el'],
        notAfter: [
            'cada',
            'todos',
            'los',
            'la',
            'las',
            'una',
            'esta',
            'esa',
            'media',
            'toda',
            'próximo',
            'proximo',
            'próxima',
            'proxima',
            'y',
            'e',
            'o',
            'u',
            '&',
            '/',
        ],
    },
];

/** Years to look ahead: the longest gap between two 29 Februaries. */
const LEAP_YEAR_SEARCH = 8;

function dateKey(year: number, month: number, day: number): string {
    return `${year}-${String(month).padStart(2, '0')}-${String(day).padStart(2, '0')}`;
}

function monthHasDay(year: number, month: number, day: number): boolean {
    return new Date(Date.UTC(year, month, 0)).getUTCDate() >= day;
}

/**
 * The next `day`/`month` on or after `today` ('YYYY-MM-DD'), or null when the
 * day never exists in that month.
 */
function nextOccurrence(
    day: number,
    month: number,
    today: string,
): string | null {
    const year = Number(today.slice(0, 4));

    for (let offset = 0; offset <= LEAP_YEAR_SEARCH; offset++) {
        const candidate = year + offset;

        if (!monthHasDay(candidate, month, day)) {
            continue;
        }

        const key = dateKey(candidate, month, day);

        if (key >= today) {
            return key;
        }
    }

    return null;
}

function addDays(today: string, days: number): string {
    const date = new Date(`${today}T00:00:00Z`);
    date.setUTCDate(date.getUTCDate() + days);

    return date.toISOString().slice(0, 10);
}

/** The next day with ISO weekday `weekday` (1–7) on or after `today`. */
function nextWeekday(weekday: number, today: string): string {
    const todayWeekday =
        ((new Date(`${today}T00:00:00Z`).getUTCDay() + 6) % 7) + 1;

    return addDays(today, (weekday - todayWeekday + 7) % 7);
}

/** A "DD MMM" phrase as the next such day on or after today, or null. */
function dayMonthDate(phrase: string, today: string): string | null {
    const match = DAY_MONTH.exec(phrase);

    if (match === null) {
        return null;
    }

    const month = MONTHS[match[2]];
    const day = Number(match[1]);

    return month === undefined || day < 1
        ? null
        : nextOccurrence(day, month, today);
}

/** The ISO weekday a word names (an abbreviation may end in a dot), or null. */
function weekdayOf(
    words: DateWords,
    word: string,
    short: boolean,
): number | null {
    const bare = word.replace(/\.$/u, '');

    return (
        words.weekdays[bare] ??
        (short ? words.shortWeekdays[bare] : undefined) ??
        null
    );
}

/** The ways to split `phrase` into a prefix of `prefixes` (maybe none) and the rest. */
function splits(
    phrase: string,
    prefixes: readonly string[],
): { prefix: string | null; core: string }[] {
    return [
        { prefix: null, core: phrase },
        ...prefixes
            .filter((prefix) => phrase.startsWith(`${prefix} `))
            .map((prefix) => ({
                prefix,
                core: phrase.slice(prefix.length + 1),
            })),
    ];
}

/** A date phrase in one language's words, or null. */
function readIn(
    words: DateWords,
    phrase: string,
    before: string | null,
    today: string,
): string | null {
    const trailing = before !== null;
    // Inside a sentence ("every Monday", "martes y jueves") a bare day word stays.
    const blocked =
        trailing &&
        (words.notAfter.includes(before) ||
            weekdayOf(words, before, true) !== null);

    for (const { prefix, core } of splits(phrase, [
        ...words.prefixes,
        ...words.dayPrefixes,
    ])) {
        if (prefix === null && blocked) {
            continue;
        }

        // A bare "DD MMM" is read before any language; here it has a prefix.
        const dayMonth = prefix === null ? null : dayMonthDate(core, today);

        if (dayMonth !== null) {
            return dayMonth;
        }

        // "el mañana", "on today": a day prefix leads no relative word.
        if (prefix === null || words.prefixes.includes(prefix)) {
            const relative = words.relative[core];

            if (relative !== undefined) {
                return addDays(today, relative);
            }
        }

        const weekday = weekdayOf(words, core, !trailing || prefix !== null);

        if (weekday !== null) {
            return nextWeekday(weekday, today);
        }
    }

    return null;
}

/**
 * Reads a whole date phrase (lowercase, words one space apart; see
 * `smart-phrase.ts`) as 'YYYY-MM-DD', or null:
 *
 * - "DD MMM": an English or Spanish month, short or full, optional dot. The
 *   year is the next occurrence on or after `today`: today counts, a past day
 *   goes to next year and 29 February to the next leap year. A day the month
 *   never has ("31 Feb") is not a date.
 * - "today", "tomorrow", "(the) day after tomorrow", "hoy", "mañana",
 *   "pasado mañana".
 * - A weekday, full or short ("thursday", "thu", "jueves", "jue."): the next
 *   one on or after today, so today counts and a day already gone this week
 *   is next week's. A short form at the end of the text needs a prefix.
 *
 * Any of them may be led by a prefix that belongs to it ("for", "by",
 * "para", "de"…; "on", "this", "el", "del"… before a weekday or "DD MMM").
 * `before` is the word before the phrase (null at the start of the text):
 * after "every", "por la", "los", "y" or another weekday, a weekday or
 * relative word with no prefix belongs to the sentence and is not read.
 */
export function readSmartDate(
    phrase: string,
    before: string | null,
    today: string,
): string | null {
    const dayMonth = dayMonthDate(phrase, today);

    if (dayMonth !== null) {
        return dayMonth;
    }

    for (const words of DATE_WORDS) {
        const date = readIn(words, phrase, before, today);

        if (date !== null) {
            return date;
        }
    }

    return null;
}

/**
 * Smart date recognition at the start of the text: a leading date phrase
 * (`readSmartDate`: "31 Dec Gym", "tomorrow Gym", "jueves Dentista") becomes
 * the task date and is removed from the text. A date alone, or a phrase that
 * is not a date ("31 Feb Gym"), is left in the text.
 */
export function parseSmartDate(input: string, today: string): ParsedTaskDate {
    const text = input.trim();
    const match = readLeading(text, (phrase, before) =>
        readSmartDate(phrase, before, today),
    );

    return match === null
        ? { text, date: null }
        : { text: match.rest, date: match.value };
}
