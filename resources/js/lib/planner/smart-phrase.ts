/**
 * A smart date or time is a phrase of a few whole words at one edge of the
 * text ("31 Dec", "el jueves", "a las 4 pm"). Each reader gets the phrase
 * lowercased with its words one space apart, and the word just before it
 * (lowercased, or null at the start), so a phrase can refuse to be read
 * inside a sentence ("por la mañana", "every Monday").
 */
export type PhraseReader<T> = (
    phrase: string,
    before: string | null,
) => T | null;

/** What a phrase gave, and the text left once it is out (trimmed, never empty). */
export type EdgeMatch<T> = { value: T; rest: string };

/** The longest phrase any reader takes ("until the day after tomorrow"). */
export const MAX_PHRASE_WORDS = 5;

/** Punctuation that may separate a trailing phrase from the title ("Dentist, tomorrow"). */
const SEPARATOR = /[,;]+$/u;

const WORD = /\S+/gu;

type Word = { start: number; end: number; text: string };

function wordsOf(text: string): Word[] {
    return Array.from(text.matchAll(WORD), (match) => ({
        start: match.index,
        end: match.index + match[0].length,
        text: match[0],
    }));
}

/** NFC, so an accent typed as a combining mark still matches ("mie\u0301rcoles"). */
function normalized(word: string): string {
    return word.normalize('NFC').toLowerCase();
}

function phraseOf(words: readonly Word[]): string {
    return words.map((word) => normalized(word.text)).join(' ');
}

/**
 * The longest phrase `read` takes at the start of `text`, leaving at least
 * one word after it: a task needs a title.
 */
export function readLeading<T>(
    text: string,
    read: PhraseReader<T>,
): EdgeMatch<T> | null {
    const words = wordsOf(text);
    const longest = Math.min(MAX_PHRASE_WORDS, words.length - 1);

    for (let count = longest; count >= 1; count--) {
        const value = read(phraseOf(words.slice(0, count)), null);

        if (value !== null) {
            return { value, rest: text.slice(words[count].start).trim() };
        }
    }

    return null;
}

/**
 * The longest phrase `read` takes at the end of `text`, leaving at least one
 * word before it. A comma or semicolon between them leaves with the phrase,
 * and is not part of the word `read` gets as `before`.
 */
export function readTrailing<T>(
    text: string,
    read: PhraseReader<T>,
): EdgeMatch<T> | null {
    const words = wordsOf(text);
    const longest = Math.min(MAX_PHRASE_WORDS, words.length - 1);

    for (let count = longest; count >= 1; count--) {
        const first = words.length - count;
        const before = words[first - 1];
        const word = before.text.replace(SEPARATOR, '');

        if (word === '') {
            continue;
        }

        const value = read(phraseOf(words.slice(first)), normalized(word));

        if (value !== null) {
            return {
                value,
                rest: text.slice(0, before.start + word.length).trim(),
            };
        }
    }

    return null;
}
