import { describe, expect, it } from 'vite-plus/test';
import { completeTag, parseNewTaskInput, suggestLabels } from './smart-input';

const TODAY = '2026-11-08';

const LABELS = [
    { color: 'pink', name: 'Pink' },
    { color: 'green', name: 'Deep work' },
    { color: 'lilac', name: 'Lilac' },
] as const;

const parse = (input: string) => parseNewTaskInput(input, TODAY, LABELS);

/** The text of each recognized part, read back from the input by its range. */
function marked(input: string) {
    const { ranges, tag } = parse(input);
    const read = (range: { start: number; end: number } | null) =>
        range && input.slice(range.start, range.end);

    return {
        date: read(ranges.date),
        time: read(ranges.time),
        label: read(ranges.label),
        tag: read(tag),
    };
}

describe('parseNewTaskInput', () => {
    it('reads a date then a time', () => {
        expect(parse('31 Dec 17:30 Gym')).toMatchObject({
            text: 'Gym',
            date: '2026-12-31',
            time: '17:30',
            color: null,
        });
    });

    it('reads a time then a date', () => {
        expect(parse('17:30 31 dic Gym')).toMatchObject({
            text: 'Gym',
            date: '2026-12-31',
            time: '17:30',
        });
    });

    it('reads a date or a time alone', () => {
        expect(parse('31 Dec Gym')).toMatchObject({
            text: 'Gym',
            date: '2026-12-31',
            time: null,
        });
        expect(parse('9:05 Call')).toMatchObject({
            text: 'Call',
            date: null,
            time: '09:05',
        });
    });

    it('takes each at most once', () => {
        expect(parse('31 Dec 1 Jan Gym')).toMatchObject({
            text: '1 Jan Gym',
            date: '2026-12-31',
            time: null,
        });
        expect(parse('17:30 18:00 Gym')).toMatchObject({
            text: '18:00 Gym',
            date: null,
            time: '17:30',
        });
    });

    it('keeps the last part as text when nothing follows it', () => {
        expect(parse('31 Dec 17:30')).toMatchObject({
            text: '17:30',
            date: '2026-12-31',
            time: null,
        });
    });

    it('reads a trailing date and time, in either order', () => {
        // TODAY is a Sunday.
        expect(parse('Dentista jueves 16:00')).toMatchObject({
            text: 'Dentista',
            date: '2026-11-12',
            time: '16:00',
        });
        expect(parse('Dentist 4pm on thu')).toMatchObject({
            text: 'Dentist',
            date: '2026-11-12',
            time: '16:00',
        });
        expect(parse('Gym 31 Dec')).toMatchObject({
            text: 'Gym',
            date: '2026-12-31',
            time: null,
        });
    });

    it('reads a leading part and a trailing one together', () => {
        expect(parse('mañana Dentista a las 16:00')).toMatchObject({
            text: 'Dentista',
            date: '2026-11-09',
            time: '16:00',
        });
        expect(parse('17:30 Gym tomorrow')).toMatchObject({
            text: 'Gym',
            date: '2026-11-09',
            time: '17:30',
        });
    });

    it('takes a prefix and a separator out with the trailing date', () => {
        const cases: Record<string, [string, string]> = {
            'Plan for today': ['Plan', '2026-11-08'],
            'Tareas de hoy': ['Tareas', '2026-11-08'],
            'Comprar pan para mañana': ['Comprar pan', '2026-11-09'],
            'Preparar informe para el lunes': [
                'Preparar informe',
                '2026-11-09',
            ],
            'Reunión del lunes': ['Reunión', '2026-11-09'],
            'Pay rent on 5 dec': ['Pay rent', '2026-12-05'],
            'Cena el 31 dic.': ['Cena', '2026-12-31'],
            'Dentist, tomorrow': ['Dentist', '2026-11-09'],
        };

        for (const [input, [text, date]] of Object.entries(cases)) {
            expect(parse(input)).toMatchObject({ text, date });
        }

        expect(marked('Dentist, tomorrow 4pm')).toMatchObject({
            date: 'tomorrow',
            time: '4pm',
        });
    });

    it('needs a prefix for a short weekday at the end', () => {
        for (const input of ['Lunch with Dom', 'Coffee with Mon', 'Gym fri']) {
            expect(parse(input)).toMatchObject({ text: input, date: null });
        }

        expect(parse('Cena el vie')).toMatchObject({
            text: 'Cena',
            date: '2026-11-13',
        });
        expect(parse('fri Gym').date).toBe('2026-11-13');
    });

    it('leaves durations and verses at the end as text', () => {
        for (const input of ['Estudiar 2h', 'Run 1h30', 'Read John 3:16']) {
            expect(parse(input)).toMatchObject({ text: input, time: null });
        }

        expect(parse('Call at 9:30').time).toBe('09:30');
        expect(parse('Call 09:30').time).toBe('09:30');
        expect(parse('Desayuno mañana a las 9')).toMatchObject({
            text: 'Desayuno',
            date: '2026-11-09',
            time: '09:00',
        });
    });

    it('takes the leading one when both edges hold a date', () => {
        expect(parse('hoy Gym mañana')).toMatchObject({
            text: 'Gym mañana',
            date: '2026-11-08',
        });
    });

    it('reads the prefixes with the day and the time', () => {
        expect(parse('Dentista el jueves a las 16:00')).toMatchObject({
            text: 'Dentista',
            date: '2026-11-12',
            time: '16:00',
        });
        expect(parse('Call mom on friday at 6:30pm')).toMatchObject({
            text: 'Call mom',
            date: '2026-11-13',
            time: '18:30',
        });
        expect(parse('Gym the day after tomorrow')).toMatchObject({
            text: 'Gym',
            date: '2026-11-10',
        });
    });

    it('never reads a day or a time in the middle of the text', () => {
        expect(parse('Call mom monday about the trip')).toMatchObject({
            text: 'Call mom monday about the trip',
            date: null,
            time: null,
        });
        expect(parse('Meet at 4pm with Ana')).toMatchObject({
            text: 'Meet at 4pm with Ana',
            time: null,
        });
    });

    it('leaves a weekday or "mañana" that belongs to the sentence', () => {
        for (const input of [
            'Correr por la mañana',
            'Leer esta mañana',
            'Gym todos los lunes',
            'Gym cada jueves',
            'Gym every monday',
            'Review next friday',
            'Gym every other monday',
            'Clase de yoga martes y jueves',
            'Gym Monday and Wednesday',
            'Gym lunes, jueves',
        ]) {
            expect(parse(input)).toMatchObject({ text: input, date: null });
        }
    });

    it('keeps a word as the title', () => {
        expect(parse('Gym jueves')).toMatchObject({
            text: 'Gym',
            date: '2026-11-12',
        });
        expect(parse('mañana 16:00')).toMatchObject({
            text: '16:00',
            date: '2026-11-09',
            time: null,
        });
        expect(parse('jueves')).toMatchObject({ text: 'jueves', date: null });
    });

    it('reads nothing from plain text', () => {
        expect(parse('  Call mum ')).toEqual({
            text: 'Call mum',
            date: null,
            time: null,
            color: null,
            ranges: { date: null, time: null, label: null },
            tag: null,
        });
    });

    describe('labels', () => {
        it('takes a #label anywhere out of the text', () => {
            expect(parse('#pink Gym')).toMatchObject({
                text: 'Gym',
                color: 'pink',
            });
            expect(parse('Gym #pink with Ana')).toMatchObject({
                text: 'Gym with Ana',
                color: 'pink',
            });
            expect(parse('Gym #pink')).toMatchObject({
                text: 'Gym',
                color: 'pink',
            });
        });

        it('ignores case, spaces and hyphens', () => {
            expect(parse('Gym #PINK').color).toBe('pink');
            expect(parse('Focus #deep-work').color).toBe('green');
            expect(parse('Focus #deepwork').color).toBe('green');
        });

        it('matches a renamed label by its name and its colour id', () => {
            expect(parse('Focus #deep-work').text).toBe('Focus');
            expect(parse('Focus #green')).toMatchObject({
                text: 'Focus',
                color: 'green',
            });
        });

        it('applies only the first label; later ones stay as text', () => {
            expect(parse('#pink Gym #lilac')).toMatchObject({
                text: 'Gym #lilac',
                color: 'pink',
            });
            expect(marked('#pink Gym #lilac').label).toBe('#pink');
        });

        it('leaves an unknown #word as text and takes a later label', () => {
            expect(parse('Read #books later')).toMatchObject({
                text: 'Read #books later',
                color: null,
            });
            expect(parse('Read #books #lilac')).toMatchObject({
                text: 'Read #books',
                color: 'lilac',
            });
        });

        it('only reads a # at the start of a word', () => {
            expect(parse('Learn C#pink')).toMatchObject({
                text: 'Learn C#pink',
                color: null,
            });
        });

        it('keeps a label alone as text: a task needs a title', () => {
            expect(parse('#pink')).toMatchObject({
                text: '#pink',
                color: null,
            });
            expect(parse('17:30 #pink')).toMatchObject({
                text: '17:30',
                color: 'pink',
                time: null,
            });
        });

        it('reads the leading date and time once the label is out', () => {
            expect(parse('#pink 31 Dec 17:30 Gym')).toMatchObject({
                text: 'Gym',
                date: '2026-12-31',
                time: '17:30',
                color: 'pink',
            });
            expect(parse('31 Dec #pink Gym')).toMatchObject({
                text: 'Gym',
                date: '2026-12-31',
                color: 'pink',
            });
        });

        it('knows no label without labels', () => {
            expect(parseNewTaskInput('Gym #pink', TODAY, [])).toMatchObject({
                text: 'Gym #pink',
                color: null,
            });
        });
    });

    describe('ranges', () => {
        it('marks each recognized part in the original input', () => {
            expect(marked('31 Dec  17:30 Gym #pink now')).toEqual({
                date: '31 Dec',
                time: '17:30',
                label: '#pink',
                tag: null,
            });
            expect(marked('  17:30 5 ene. Gym')).toEqual({
                date: '5 ene.',
                time: '17:30',
                label: null,
                tag: null,
            });
        });

        it('marks trailing parts, prefixes included', () => {
            expect(marked('Dentista  el jueves #pink a las 4 pm')).toEqual({
                date: 'el jueves',
                time: 'a las 4 pm',
                label: '#pink',
                tag: null,
            });
            expect(marked('Gym tomorrow 16h')).toEqual({
                date: 'tomorrow',
                time: '16h',
                label: null,
                tag: null,
            });
        });

        it('marks the date after a leading label', () => {
            const { ranges } = parse('#pink 31 Dec Gym');

            expect(ranges.label).toEqual({ start: 0, end: 5 });
            expect(ranges.date).toEqual({ start: 6, end: 12 });
        });
    });

    describe('in-progress tag', () => {
        it('is the #word the input ends with', () => {
            expect(parse('Gym #pi').tag).toEqual({
                start: 4,
                end: 7,
                query: 'pi',
            });
            expect(parse('Gym #').tag).toEqual({ start: 4, end: 5, query: '' });
        });

        it('is gone once a space follows', () => {
            expect(parse('Gym #pi ').tag).toBeNull();
        });

        it('applies the colour once it fully matches', () => {
            expect(parse('Gym #pi').color).toBeNull();
            expect(parse('Gym #pink')).toMatchObject({
                text: 'Gym',
                color: 'pink',
                tag: { start: 4, end: 9, query: 'pink' },
                ranges: { label: { start: 4, end: 9 } },
            });
        });

        it('is not suggested once an earlier label applies', () => {
            expect(parse('#pink Gym #li').tag).toBeNull();
        });
    });
});

describe('suggestLabels', () => {
    it('suggests labels whose name, tag or colour id starts with the query', () => {
        const colors = (query: string) =>
            suggestLabels(query, LABELS).map((label) => label.color);

        expect(colors('')).toEqual(['pink', 'green', 'lilac']);
        expect(colors('p')).toEqual(['pink']);
        expect(colors('DEEP-w')).toEqual(['green']);
        expect(colors('gr')).toEqual(['green']);
        expect(colors('l')).toEqual(['lilac']);
        expect(colors('x')).toEqual([]);
    });
});

describe('completeTag', () => {
    it('replaces the partial tag with the label tag and a space', () => {
        expect(
            completeTag('Gym #de', { start: 4, end: 7 }, 'Deep work'),
        ).toEqual({ value: 'Gym #deep-work ', caret: 15 });
    });
});
