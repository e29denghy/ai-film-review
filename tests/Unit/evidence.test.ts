import { afterEach, expect, test, vi } from 'vitest';
import * as core from '../../resources/js/review/core';
import { MockTransport } from '../../resources/js/review/transport';
import { useSession } from '../../resources/js/review/session';

afterEach(() => {
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

test('actual clip end and preset end both limit mapping', () => {
    expect(core.sourceFrame('A', 11959999, true, 11960000)).toBe(1486);
    expect(core.sourceFrame('A', 11960000, true, 11960000)).toBeNull();
    expect(core.sourceFrame('A', 12000000, true, 12040000)).toBeNull();
    expect(core.sourceFrame('C', 23990000, true, 23990000)).toBeNull();
});

test('custom mock uses the playback duration for reminders and review', async () => {
    const events: core.Signal[] = [];
    const mock = new MockTransport(1, 5, (e) => events.push(e), 1700000);
    mock.progress(900000);
    await mock.end();
    expect(events.filter((e) => e.type === core.output).map((e) => e.start_ms)).toEqual([900, 1700, 2200]);
});

test.each(['complete', 'timeout', 'leave'])('retry preserves %s without closing twice', async (reason) => {
    vi.stubGlobal('window', globalThis);
    const close = vi.fn(async () => {});
    const dispose = vi.fn();
    const attempts: unknown[] = [];
    vi.spyOn(core, 'api').mockImplementation(async (url, data) => {
        if (url.endsWith('/finish')) {
            attempts.push(data);
            if (attempts.length === 1) throw Error('offline');
            return { run: { reason } };
        }
    });
    const session = useSession(
        () => ({ play: async () => {}, stop: vi.fn() }) as never,
        vi.fn(),
        async () => {},
    );
    await session.run(42, 12000000, 0, (emit) => ({
        open: async () => emit({ type: 'session.started' }),
        progress: vi.fn(),
        end: async () => {},
        close,
        dispose,
    }));
    session.progress(0);
    await session.end();
    await session.stop(reason);
    expect(session.state.value).toBe('保存失败');
    await session.retry();
    expect(session.state.value).toBe('');
    expect(attempts).toEqual([{ reason }, { reason }]);
    expect(close).toHaveBeenCalledOnce();
    expect(dispose).toHaveBeenCalledOnce();
});
