import { describe, expect, it } from 'vite-plus/test';
import { parseSmartDate } from './smart-date';

// A Sunday.
const TODAY = '2026-11-08';

describe('parseSmartDate', () => {
    it('extracts a leading DD MMM date', () => {
        expect(parseSmartDate('31 Dec Gym', TODAY)).toEqual({
            text: 'Gym',
            date: '2026-12-31',
        });
    });

    it('accepts a one-digit day and a zero-padded one', () => {
        expect(parseSmartDate('9 Dec a', TODAY).date).toBe('2026-12-09');
        expect(parseSmartDate('09 Dec a', TODAY).date).toBe('2026-12-09');
    });

    it('reads English and Spanish months, short or full, in any case', () => {
        expect(parseSmartDate('1 jan a', TODAY).date).toBe('2027-01-01');
        expect(parseSmartDate('1 ENE a', TODAY).date).toBe('2027-01-01');
        expect(parseSmartDate('1 abr a', TODAY).date).toBe('2027-04-01');
        expect(parseSmartDate('1 Aug a', TODAY).date).toBe('2027-08-01');
        expect(parseSmartDate('1 ago a', TODAY).date).toBe('2027-08-01');
        expect(parseSmartDate('1 Sept a', TODAY).date).toBe('2027-09-01');
        expect(parseSmartDate('1 setiembre a', TODAY).date).toBe('2027-09-01');
        expect(parseSmartDate('25 December a', TODAY).date).toBe('2026-12-25');
        expect(parseSmartDate('25 diciembre a', TODAY).date).toBe('2026-12-25');
        expect(parseSmartDate('25 dic a', TODAY).date).toBe('2026-12-25');
    });

    it('accepts a trailing dot after the month', () => {
        expect(parseSmartDate('31 dic. Cena', TODAY)).toEqual({
            text: 'Cena',
            date: '2026-12-31',
        });
    });

    it('picks the next occurrence, today included', () => {
        expect(parseSmartDate('8 Nov a', TODAY).date).toBe('2026-11-08');
        expect(parseSmartDate('7 Nov a', TODAY).date).toBe('2027-11-07');
        expect(parseSmartDate('9 Nov a', TODAY).date).toBe('2026-11-09');
    });

    it('moves 29 February to the next year that has it', () => {
        expect(parseSmartDate('29 Feb Leap', TODAY).date).toBe('2028-02-29');
        expect(parseSmartDate('29 Feb Leap', '2028-02-29').date).toBe(
            '2028-02-29',
        );
        expect(parseSmartDate('29 Feb Leap', '2028-03-01').date).toBe(
            '2032-02-29',
        );
    });

    it('leaves impossible dates and unknown months in the text', () => {
        for (const input of [
            '31 Feb Gym',
            '30 Feb Gym',
            '31 Nov Gym',
            '32 Dec Gym',
            '0 Dec Gym',
            '123 Dec Gym',
            '12 Foo Gym',
            '12 De Gym',
        ]) {
            expect(parseSmartDate(input, TODAY)).toEqual({
                text: input,
                date: null,
            });
        }
    });

    it('reads today, tomorrow and the day after, in English and Spanish', () => {
        expect(parseSmartDate('today Gym', TODAY)).toEqual({
            text: 'Gym',
            date: '2026-11-08',
        });
        expect(parseSmartDate('Hoy Gym', TODAY).date).toBe('2026-11-08');
        expect(parseSmartDate('Tomorrow Gym', TODAY).date).toBe('2026-11-09');
        expect(parseSmartDate('mañana Gym', TODAY).date).toBe('2026-11-09');
        expect(parseSmartDate('manana Gym', TODAY).date).toBe('2026-11-09');
        expect(parseSmartDate('pasado mañana Gym', TODAY)).toEqual({
            text: 'Gym',
            date: '2026-11-10',
        });
        expect(parseSmartDate('day after tomorrow Gym', TODAY).date).toBe(
            '2026-11-10',
        );
        expect(parseSmartDate('the day after tomorrow Gym', TODAY).date).toBe(
            '2026-11-10',
        );
    });

    it('matches an accent typed as a combining mark', () => {
        expect(parseSmartDate('mie\u0301rcoles Gym', TODAY).date).toBe(
            '2026-11-11',
        );
    });

    it('crosses months and years', () => {
        expect(parseSmartDate('tomorrow a', '2026-12-31').date).toBe(
            '2027-01-01',
        );
        expect(parseSmartDate('monday a', '2026-12-30').date).toBe(
            '2027-01-04',
        );
    });

    it('reads weekdays, full or short, in English and Spanish', () => {
        // TODAY is a Sunday: every weekday but Sunday is in the week ahead.
        const cases: Record<string, string> = {
            monday: '2026-11-09',
            Mon: '2026-11-09',
            lunes: '2026-11-09',
            lun: '2026-11-09',
            tuesday: '2026-11-10',
            tue: '2026-11-10',
            tues: '2026-11-10',
            martes: '2026-11-10',
            wednesday: '2026-11-11',
            wed: '2026-11-11',
            miércoles: '2026-11-11',
            miercoles: '2026-11-11',
            mié: '2026-11-11',
            mie: '2026-11-11',
            thursday: '2026-11-12',
            thu: '2026-11-12',
            thurs: '2026-11-12',
            JUEVES: '2026-11-12',
            'jue.': '2026-11-12',
            friday: '2026-11-13',
            fri: '2026-11-13',
            viernes: '2026-11-13',
            vie: '2026-11-13',
            saturday: '2026-11-14',
            sábado: '2026-11-14',
            sabado: '2026-11-14',
            sáb: '2026-11-14',
            sab: '2026-11-14',
            sunday: '2026-11-08',
            domingo: '2026-11-08',
            dom: '2026-11-08',
        };

        for (const [word, date] of Object.entries(cases)) {
            expect(parseSmartDate(`${word} Gym`, TODAY)).toEqual({
                text: 'Gym',
                date,
            });
        }
    });

    it('takes today for its own weekday and next week for a day gone by', () => {
        // A Thursday.
        expect(parseSmartDate('jueves a', '2026-11-12').date).toBe(
            '2026-11-12',
        );
        expect(parseSmartDate('miércoles a', '2026-11-12').date).toBe(
            '2026-11-18',
        );
        expect(parseSmartDate('viernes a', '2026-11-12').date).toBe(
            '2026-11-13',
        );
    });

    it('reads a weekday with its prefix', () => {
        for (const input of [
            'on thursday Gym',
            'this thu Gym',
            'el jueves Gym',
            'este jueves Gym',
            'para el jueves Gym',
        ]) {
            expect(parseSmartDate(input, TODAY)).toEqual({
                text: 'Gym',
                date: '2026-11-12',
            });
        }
    });

    it('leaves short forms that are common words', () => {
        for (const input of ['sun cream', 'sat nav', 'mar menor']) {
            expect(parseSmartDate(input, TODAY).date).toBeNull();
        }
    });

    it('reads only whole words', () => {
        expect(parseSmartDate('Monday-ish plan', TODAY).date).toBeNull();
        expect(parseSmartDate('todays plan', TODAY).date).toBeNull();
        expect(parseSmartDate('on Gym', TODAY).date).toBeNull();
        expect(parseSmartDate('el mañana Gym', TODAY).date).toBeNull();
    });

    it('leaves text without a leading date untouched', () => {
        expect(parseSmartDate('Gym 31 Dec', TODAY)).toEqual({
            text: 'Gym 31 Dec',
            date: null,
        });
        expect(parseSmartDate('Dec 31 Gym', TODAY).date).toBeNull();
    });

    it('needs text after the date', () => {
        expect(parseSmartDate('31 Dec', TODAY)).toEqual({
            text: '31 Dec',
            date: null,
        });
        expect(parseSmartDate('31 Dec.  ', TODAY).date).toBeNull();
        expect(parseSmartDate('tomorrow', TODAY).date).toBeNull();
        expect(parseSmartDate('pasado mañana', TODAY)).toEqual({
            text: 'pasado mañana',
            date: null,
        });
    });

    it('needs spaces around the month', () => {
        expect(parseSmartDate('31Dec Gym', TODAY).date).toBeNull();
        expect(parseSmartDate('31 DecGym', TODAY).date).toBeNull();
    });

    it('trims the text', () => {
        expect(parseSmartDate('  31  Dec   Gym  ', TODAY)).toEqual({
            text: 'Gym',
            date: '2026-12-31',
        });
    });
});
