import { afterEach, expect, test, vi } from 'vitest';
import { OpenAILiveTransport } from '../../resources/js/review/live';

afterEach(() => vi.unstubAllGlobals());

function microphone() {
    const stop = vi.fn();
    const tracks = [{ stop }];
    let grant!: (stream: unknown) => void;
    const request = new Promise((resolve) => {
        grant = resolve;
    });
    const getUserMedia = vi.fn(() => request);
    vi.stubGlobal('navigator', { mediaDevices: { getUserMedia } });
    const t = new OpenAILiveTransport(1, {} as HTMLCanvasElement, 320, 180, 1, vi.fn(), vi.fn());
    const replaceTrack = vi.fn(async (_track: unknown) => {});
    Object.assign(t, { protocol: { ackId: 'end' }, audio: { replaceTrack }, silence: { stop: vi.fn() } });
    return {
        t,
        stop,
        replaceTrack,
        getUserMedia,
        grant: () => grant({ getTracks: () => tracks, getAudioTracks: () => tracks }),
    };
}

test('concurrent voice clicks request one stream and shut it down', async () => {
    const { t, grant, getUserMedia, stop } = microphone();
    const first = t.voice(true);
    await t.voice(true);
    grant();
    expect(await first).toBe(true);
    expect(getUserMedia).toHaveBeenCalledOnce();
    await t.voice(false);
    t.dispose();
    expect(stop).toHaveBeenCalledOnce();
});

test.each(['off', 'close', 'dispose'])(
    'late microphone grant after %s is stopped before attachment',
    async (action) => {
        const { t, grant, stop, replaceTrack } = microphone();
        const pending = t.voice(true);
        if (action === 'off') await t.voice(false);
        else if (action === 'close') await t.close();
        else t.dispose();
        grant();
        expect(await pending).toBe(false);
        expect(stop).toHaveBeenCalledOnce();
        expect(replaceTrack).not.toHaveBeenCalledWith({ stop });
    },
);
