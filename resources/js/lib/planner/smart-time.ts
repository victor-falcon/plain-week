import { readLeading } from './smart-phrase';

export type ParsedTaskInput = {
    text: string;
    /** 'HH:mm', or null when the text does not start with a time. */
    time: string | null;
};

/** "17:30", "9:05", "16:30h". */
const CLOCK = /^(\d{1,2}):(\d{2})h?$/u;

/**
 * "16h", "09h", "16h30": two-digit hours, so a duration ("Study 2h", "Run
 * 1h30") stays as text.
 */
const HOURS = /^(\d{2})h(\d{2})?$/u;

/** A bare hour ("9", "16"), read only after a prefix ("at 9", "a las 16"). */
const BARE_HOUR = /^(\d{1,2})$/u;

/** "4pm", "4 pm", "4:30pm", "4:30 p.m.", "12am". */
const TWELVE_HOUR = /^(\d{1,2})(?::(\d{2}))? ?([ap])\.?m\.?$/u;

/** Words that may lead a time and belong to it ("at 4pm", "a las 16:00"). */
const TIME_PREFIXES: readonly string[] = ['at', 'a las', 'a la'];

function clock(hours: number, minutes: number): string | null {
    if (hours > 23 || minutes > 59) {
        return null;
    }

    return `${String(hours).padStart(2, '0')}:${String(minutes).padStart(2, '0')}`;
}

function readTime(
    phrase: string,
    prefixed: boolean,
    trailing: boolean,
): string | null {
    const bare = prefixed ? BARE_HOUR.exec(phrase) : null;

    if (bare !== null) {
        return clock(Number(bare[1]), 0);
    }

    const twentyFour = CLOCK.exec(phrase) ?? HOURS.exec(phrase);

    // At the end, a one-digit "8:28" may be a verse or a score: it needs "at".
    if (
        twentyFour !== null &&
        trailing &&
        !prefixed &&
        twentyFour[1].length < 2
    ) {
        return null;
    }

    if (twentyFour !== null) {
        return clock(Number(twentyFour[1]), Number(twentyFour[2] ?? 0));
    }

    const twelve = TWELVE_HOUR.exec(phrase);

    if (twelve === null) {
        return null;
    }

    const hours = Number(twelve[1]);

    if (hours < 1 || hours > 12) {
        return null;
    }

    return clock(
        (hours % 12) + (twelve[3] === 'p' ? 12 : 0),
        Number(twelve[2] ?? 0),
    );
}

/**
 * Reads a whole time phrase (lowercase, words one space apart; see
 * `smart-phrase.ts`) as 'HH:mm', or null: 24-hour "17:30", "9:05", "16h",
 * "16h30" or "16:30h"; 12-hour "4pm", "4 pm", "4:30pm", "4:30 p.m." (12am is
 * midnight, 12pm noon); maybe led by "at", "a las" or "a la", and then a bare
 * hour too ("a las 9"). Minutes take two digits, and an impossible time
 * ("25:00", "13pm") is not one. `before` is the word before the phrase (null
 * at the start of the text): at the end, a one-digit "H:mm" needs a prefix.
 */
export function readSmartTime(
    phrase: string,
    before: string | null = null,
): string | null {
    const prefix = TIME_PREFIXES.find((word) => phrase.startsWith(`${word} `));

    return readTime(
        prefix ? phrase.slice(prefix.length + 1) : phrase,
        prefix !== undefined,
        before !== null,
    );
}

/**
 * Smart time recognition at the start of the text: a leading time phrase
 * (`readSmartTime`: "17:30 Gym", "4pm Call") becomes the task time and is
 * removed from the text. A time alone, or an invalid one ("25:00 Gym"), is
 * left in the text.
 */
export function parseSmartTime(input: string): ParsedTaskInput {
    const text = input.trim();
    const match = readLeading(text, readSmartTime);

    return match === null
        ? { text, time: null }
        : { text: match.rest, time: match.value };
}
