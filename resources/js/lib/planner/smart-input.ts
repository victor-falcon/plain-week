import type { LabelColor } from '@/lib/db/types';
import { readSmartDate } from './smart-date';
import { readLeading, readTrailing } from './smart-phrase';
import type { EdgeMatch, PhraseReader } from './smart-phrase';
import { readSmartTime } from './smart-time';
import { findLabel, labelKey, labelTag } from './task-labels';
import type { TaskLabelView } from './task-labels';

/** A part of the original input: `start` inclusive, `end` exclusive. */
export type SmartRange = { start: number; end: number };

/** The `#word` still being typed at the end of the input (no space after it). */
export type InProgressTag = SmartRange & {
    /** The text after `#` (may be empty). */
    query: string;
};

export type ParsedNewTask = {
    text: string;
    /** 'YYYY-MM-DD', or null when no date starts or ends the text. */
    date: string | null;
    /** 'HH:mm', or null when no time starts or ends the text. */
    time: string | null;
    /** The colour of the first `#label` that names one, or null. */
    color: LabelColor | null;
    /** Where each recognized part sits in the original input. */
    ranges: {
        date: SmartRange | null;
        time: SmartRange | null;
        label: SmartRange | null;
    };
    /** The tag being typed, for the autocomplete; null once a label applies elsewhere. */
    tag: InProgressTag | null;
};

type MatchableLabel = Pick<TaskLabelView, 'color' | 'name'>;

/** A `#` at the start or after whitespace, then everything up to the next whitespace. */
const TAG = /(?<=^|\s)#(\S*)/gu;

/** Text with, for each character, its offset in the original input. */
type Tracked = { text: string; origin: number[] };

function track(input: string): Tracked {
    return {
        text: input,
        origin: Array.from({ length: input.length }, (_, index) => index),
    };
}

function cut(tracked: Tracked, start: number, end: number): Tracked {
    return {
        text: tracked.text.slice(0, start) + tracked.text.slice(end),
        origin: [
            ...tracked.origin.slice(0, start),
            ...tracked.origin.slice(end),
        ],
    };
}

function trim(tracked: Tracked): Tracked {
    const start = tracked.text.length - tracked.text.trimStart().length;
    const end = tracked.text.trimEnd().length;

    if (end <= start) {
        return { text: '', origin: [] };
    }

    return {
        text: tracked.text.slice(start, end),
        origin: tracked.origin.slice(start, end),
    };
}

/** The range in the original input of `tracked.text.slice(start, end)`. */
function rangeOf(tracked: Tracked, start: number, end: number): SmartRange {
    return { start: tracked.origin[start], end: tracked.origin[end - 1] + 1 };
}

/**
 * Takes the phrase a leading reader matched (`rest` is what it left) off the
 * front of `tracked`, returning its range in the original input.
 */
function takeLeading(
    tracked: Tracked,
    rest: string,
): { tracked: Tracked; range: SmartRange } {
    const consumed = tracked.text.length - rest.length;
    const length = tracked.text.slice(0, consumed).trimEnd().length;

    return {
        tracked: trim(cut(tracked, 0, consumed)),
        range: rangeOf(tracked, 0, length),
    };
}

/**
 * Takes the phrase a trailing reader matched (`rest` is what it left) off the
 * end of `tracked`, returning its range in the original input.
 */
function takeTrailing(
    tracked: Tracked,
    rest: string,
): { tracked: Tracked; range: SmartRange } {
    const { text } = tracked;
    // The phrase starts after the spaces and separator ("Dentist, tomorrow").
    const start =
        text.length - text.slice(rest.length).replace(/^[\s,;]+/u, '').length;

    return {
        tracked: trim(cut(tracked, rest.length, text.length)),
        range: rangeOf(tracked, start, text.length),
    };
}

type EdgeFind = { value: string; range: SmartRange };

type Edge = {
    read: (
        text: string,
        reader: PhraseReader<string>,
    ) => EdgeMatch<string> | null;
    take: (
        tracked: Tracked,
        rest: string,
    ) => { tracked: Tracked; range: SmartRange };
};

const EDGES: readonly Edge[] = [
    { read: readLeading, take: takeLeading },
    { read: readTrailing, take: takeTrailing },
];

/** Removes `start..end` and the spaces on one side, so words stay one space apart. */
function removeWord(tracked: Tracked, start: number, end: number): Tracked {
    const { text } = tracked;
    let after = end;

    while (after < text.length && /\s/u.test(text[after])) {
        after++;
    }

    if (after < text.length) {
        return cut(tracked, start, after);
    }

    let before = start;

    while (before > 0 && /\s/u.test(text[before - 1])) {
        before--;
    }

    return cut(tracked, before, end);
}

/**
 * Reads what a new-task row was given:
 *
 * - The first `#word` anywhere that names a label (`findLabel`: its colour id
 *   or its name, ignoring case, spaces and hyphens) sets the colour and is
 *   taken out of the text. Later tags, and `#words` naming no label, stay as
 *   text. A tag alone stays too: a task needs a title.
 * - Then a date and a time at the start of what is left, in either order
 *   ("31 Dec 17:30 Gym", "17:30 jueves Gym"), and then at its end
 *   ("Dentista jueves 16:00", "Gym tomorrow at 4pm") are taken out of the
 *   text, each at most once and never in the middle of it. A task keeps at
 *   least one word as its title. See `readSmartDate` and `readSmartTime`;
 *   `today` is 'YYYY-MM-DD'.
 *
 * `ranges` say where each recognized part is in `input`, and `tag` is the
 * `#word` the input ends with (no space after it yet), for the autocomplete.
 */
export function parseNewTaskInput(
    input: string,
    today: string,
    labels: readonly MatchableLabel[],
): ParsedNewTask {
    let tracked = track(input);
    let color: LabelColor | null = null;
    let labelRange: SmartRange | null = null;
    let tag: InProgressTag | null = null;

    for (const match of input.matchAll(TAG)) {
        const start = match.index;
        const end = start + match[0].length;

        if (end === input.length) {
            tag = { start, end, query: match[1] };
        }

        if (color !== null) {
            continue;
        }

        const label = findLabel(match[1], labels);
        const remaining = label && trim(removeWord(tracked, start, end));

        if (label && remaining && remaining.text !== '') {
            color = label.color;
            labelRange = { start, end };
            tracked = remaining;
        }
    }

    // Once a label applies, a later tag would stay as text: nothing to suggest.
    if (tag !== null && labelRange !== null && tag.start !== labelRange.start) {
        tag = null;
    }

    tracked = trim(tracked);

    const readDate: PhraseReader<string> = (phrase, before) =>
        readSmartDate(phrase, before, today);
    const found: Record<'date' | 'time', EdgeFind | null> = {
        date: null,
        time: null,
    };
    const readers = { date: readDate, time: readSmartTime };

    // The start first, then the end; at each, two passes so either may come
    // first. Each is taken at most once.
    for (const edge of EDGES) {
        for (let pass = 0; pass < 2; pass++) {
            for (const part of ['date', 'time'] as const) {
                if (found[part] !== null) {
                    continue;
                }

                const match = edge.read(tracked.text, readers[part]);

                if (match !== null) {
                    const taken = edge.take(tracked, match.rest);
                    found[part] = { value: match.value, range: taken.range };
                    tracked = taken.tracked;
                }
            }
        }
    }

    const { date, time } = found;

    return {
        text: tracked.text,
        date: date?.value ?? null,
        time: time?.value ?? null,
        color,
        ranges: {
            date: date?.range ?? null,
            time: time?.range ?? null,
            label: labelRange,
        },
        tag,
    };
}

/**
 * The labels to suggest for an in-progress tag: those whose name (so its
 * tag) or colour id starts with `query`, ignoring case, spaces and hyphens,
 * in picker order. An empty query suggests every label.
 */
export function suggestLabels<T extends MatchableLabel>(
    query: string,
    labels: readonly T[],
): T[] {
    const key = labelKey(query);

    return labels.filter(
        (label) =>
            labelKey(label.name).startsWith(key) || label.color.startsWith(key),
    );
}

/**
 * The input with the in-progress `tag` replaced by the label's `#tag` and a
 * space, and where the caret goes after it.
 */
export function completeTag(
    input: string,
    tag: SmartRange,
    name: string,
): { value: string; caret: number } {
    const inserted = `#${labelTag(name)} `;

    return {
        value: input.slice(0, tag.start) + inserted + input.slice(tag.end),
        caret: tag.start + inserted.length,
    };
}
