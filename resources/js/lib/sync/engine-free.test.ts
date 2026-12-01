import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { db, wipeLocalDatabase } from '@/lib/db/database';
import { createTask, deleteTask, updateTask } from '@/lib/db/tasks';
import { createFakeSyncServer } from '@/test/fake-sync-server';
import { SyncEngine } from './engine';
import type { SyncEnvironment } from './engine';
import { fetchTransport } from './transport';

const environment: SyncEnvironment = {
    isOnline: () => true,
    isVisible: () => true,
    addEventListener: () => {},
    removeEventListener: () => {},
};

let server: ReturnType<typeof createFakeSyncServer>;
let engine: SyncEngine;
let onLimited: ReturnType<typeof vi.fn<(ids: string[]) => void>>;

function pushedIds(): string[] {
    return server.requests
        .filter((request) => request.url === '/sync/push')
        .flatMap((request) =>
            (
                JSON.parse(request.init?.body as string) as {
                    tasks: Array<{ id: string }>;
                }
            ).tasks.map((task) => task.id),
        );
}

async function syncNow() {
    engine.start(1);
    await engine.sync({ force: true });
}

beforeEach(async () => {
    await wipeLocalDatabase();
    server = createFakeSyncServer();
    server.freeLimit = 2;
    vi.stubGlobal('fetch', server.fetch);
    onLimited = vi.fn<(ids: string[]) => void>();
    engine = new SyncEngine({
        db,
        transport: fetchTransport,
        environment,
        onLimited,
    });
});

afterEach(() => {
    engine.stop();
    vi.unstubAllGlobals();
});

describe('free accounts', () => {
    it('marks tasks made here as new records until a push takes them', async () => {
        const task = await createTask({ text: 'A', date: '2026-12-02' });

        await updateTask(task.id, { text: 'A2' });

        expect(await db.outbox.get(task.id)).toMatchObject({
            revision: 2,
            new_record: true,
        });

        await syncNow();
        await updateTask(task.id, { text: 'A3' });

        expect((await db.outbox.get(task.id))?.new_record).toBeUndefined();
    });

    it('stores the free summary and keeps limited tasks pending', async () => {
        const tasks = [];

        for (const text of ['A', 'B', 'C']) {
            tasks.push(await createTask({ text, date: '2026-12-02' }));
        }

        await syncNow();

        expect(server.rows.size).toBe(2);
        expect(onLimited).toHaveBeenCalledWith([tasks[2].id]);
        expect(await db.outbox.get(tasks[2].id)).toMatchObject({
            new_record: true,
        });
        expect((await db.meta.get('limited_ids'))?.value).toEqual([
            tasks[2].id,
        ]);
        expect((await db.meta.get('free_summary'))?.value).toEqual({
            weeklyLimit: 2,
            createdThisWeek: 2,
            resetsAt: server.freeResetsAt,
        });
        expect(engine.getStatus()).toBe('idle');
    });

    it('holds limited tasks back from later pushes, edits included', async () => {
        for (const text of ['A', 'B', 'C']) {
            await createTask({ text, date: '2026-12-02' });
        }

        await syncNow();

        const limitedId = onLimited.mock.calls[0][0][0];

        server.requests = [];
        await updateTask(limitedId, { text: 'C2' });
        await engine.sync({ force: true });

        expect(pushedIds()).not.toContain(limitedId);
        expect(await db.outbox.get(limitedId)).toBeDefined();
        expect(onLimited).toHaveBeenCalledOnce();
    });

    it('pushes them again once the account gets a plan', async () => {
        for (const text of ['A', 'B', 'C']) {
            await createTask({ text, date: '2026-12-02' });
        }

        await syncNow();

        const limitedId = onLimited.mock.calls[0][0][0];

        server.freeLimit = null;
        await engine.releaseLimited();
        await engine.sync({ force: true });

        expect(server.rows.has(limitedId)).toBe(true);
        expect(await db.outbox.count()).toBe(0);
        expect(await db.meta.get('limited_ids')).toBeUndefined();
    });

    it('pushes them again once the week is over', async () => {
        server.freeResetsAt = new Date(Date.now() + 60_000).toISOString();

        for (const text of ['A', 'B', 'C']) {
            await createTask({ text, date: '2026-12-02' });
        }

        await syncNow();

        const limitedId = onLimited.mock.calls[0][0][0];

        vi.useFakeTimers({ toFake: ['Date'] });
        vi.setSystemTime(Date.now() + 120_000);
        server.freeCreated = 0;
        await engine.sync({ force: true });
        vi.useRealTimers();

        expect(server.rows.has(limitedId)).toBe(true);
        expect(await db.outbox.count()).toBe(0);
    });

    it('releases a limited task the user deletes', async () => {
        for (const text of ['A', 'B', 'C']) {
            await createTask({ text, date: '2026-12-02' });
        }

        await syncNow();

        const limitedId = onLimited.mock.calls[0][0][0];

        await deleteTask(limitedId);
        await engine.sync({ force: true });

        expect(server.rows.get(limitedId)?.deleted_at).not.toBeNull();
        expect(await db.outbox.count()).toBe(0);
        expect(await db.meta.get('limited_ids')).toBeUndefined();
    });

    it('never answers limited for a paid account', async () => {
        server.freeLimit = null;

        for (const text of ['A', 'B', 'C']) {
            await createTask({ text, date: '2026-12-02' });
        }

        await syncNow();

        expect(server.rows.size).toBe(3);
        expect(onLimited).not.toHaveBeenCalled();
        expect(await db.meta.get('free_summary')).toBeUndefined();
    });
});
