import { describe, expect, it } from 'vite-plus/test';
import { parseSmartTime } from './smart-time';

describe('parseSmartTime', () => {
    it('extracts a leading HH:mm time', () => {
        expect(parseSmartTime('17:30 Gym')).toEqual({
            text: 'Gym',
            time: '17:30',
        });
    });

    it('pads a leading H:mm time', () => {
        expect(parseSmartTime('9:05 Call mom')).toEqual({
            text: 'Call mom',
            time: '09:05',
        });
    });

    it('accepts midnight and the last minute of the day', () => {
        expect(parseSmartTime('0:00 a').time).toBe('00:00');
        expect(parseSmartTime('23:59 b').time).toBe('23:59');
    });

    it('reads 12-hour times', () => {
        const cases: Record<string, string> = {
            '4pm': '16:00',
            '4 pm': '16:00',
            '4PM': '16:00',
            '4:30pm': '16:30',
            '4:30 p.m.': '16:30',
            '9am': '09:00',
            '9 a.m.': '09:00',
            '12am': '00:00',
            '12pm': '12:00',
            '12:15am': '00:15',
        };

        for (const [time, expected] of Object.entries(cases)) {
            expect(parseSmartTime(`${time} Call`)).toEqual({
                text: 'Call',
                time: expected,
            });
        }
    });

    it('reads 16h, 16h30 and 16:30h', () => {
        expect(parseSmartTime('16h Gym')).toEqual({
            text: 'Gym',
            time: '16:00',
        });
        expect(parseSmartTime('09h Gym').time).toBe('09:00');
        expect(parseSmartTime('16h30 Gym').time).toBe('16:30');
        expect(parseSmartTime('16:30h Gym').time).toBe('16:30');
    });

    it('reads a time with its prefix', () => {
        expect(parseSmartTime('at 4pm Call')).toEqual({
            text: 'Call',
            time: '16:00',
        });
        expect(parseSmartTime('a las 16:00 Cita').time).toBe('16:00');
        expect(parseSmartTime('a la 1 Cita').time).toBe('01:00');
        expect(parseSmartTime('a las 9 Desayuno').time).toBe('09:00');
        expect(parseSmartTime('at 16 Call').time).toBe('16:00');
        expect(parseSmartTime('at home').time).toBeNull();
    });

    it('ignores invalid 12-hour and h times', () => {
        for (const input of [
            '0am Late',
            '13pm Late',
            '4:60pm Late',
            '4:5pm Late',
            '24h Late',
            '16h60 Late',
            '16h5 Late',
            '4 Late',
            '4p Late',
            '2h Study',
            '1h30 Run',
            'at 24 Late',
        ]) {
            expect(parseSmartTime(input).time).toBeNull();
        }
    });

    it('trims the text', () => {
        expect(parseSmartTime('  08:00   Run  ')).toEqual({
            text: 'Run',
            time: '08:00',
        });
    });

    it('leaves text without a leading time untouched', () => {
        expect(parseSmartTime('Call mom at 18:00')).toEqual({
            text: 'Call mom at 18:00',
            time: null,
        });
    });

    it('ignores invalid times', () => {
        expect(parseSmartTime('24:00 Late').time).toBeNull();
        expect(parseSmartTime('12:60 Late').time).toBeNull();
        expect(parseSmartTime('123:00 Late').time).toBeNull();
        expect(parseSmartTime('7:5 Late').time).toBeNull();
    });

    it('needs text after the time', () => {
        expect(parseSmartTime('17:30')).toEqual({ text: '17:30', time: null });
        expect(parseSmartTime('17:30   ')).toEqual({
            text: '17:30',
            time: null,
        });
    });

    it('needs a space between the time and the text', () => {
        expect(parseSmartTime('17:30Gym').time).toBeNull();
    });
});
