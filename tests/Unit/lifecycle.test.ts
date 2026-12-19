import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import { OpenAILiveTransport } from '../../resources/js/review/live';
import * as core from '../../resources/js/review/core';

beforeEach(() => {
    vi.useFakeTimers();
    vi.stubGlobal('window', globalThis);
});
afterEach(() => {
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
    vi.useRealTimers();
});

test('a single outbound rise followed by a frozen counter fails before end', async () => {
    const fail = vi.fn(),
        emit = vi.fn();
    const t = new OpenAILiveTransport(1, {} as HTMLCanvasElement, 640, 360, 1, emit, fail);
    let count = 0;
    Object.assign(t, {
        attached: true,
        video: {
            getStats: async () => [
                { type: 'outbound-rtp', kind: 'video', bytesSent: count * 100, framesSent: count },
            ],
            replaceTrack: vi.fn(async () => {}),
        },
    });
    t.progress(0);
    await vi.advanceTimersByTimeAsync(20);
    count++;
    await vi.advanceTimersByTimeAsync(5000);
    expect(emit).toHaveBeenCalledWith({ type: 'sent' });
    expect(fail).toHaveBeenCalledWith('no_video');
    t.dispose();
    expect(emit).toHaveBeenLastCalledWith({ type: 'video_stopped' });
    expect(vi.getTimerCount()).toBe(0);
});

test('cancel in-flight POST negotiates only long enough to send close, never video', async () => {
    const offer = 'm=video 9 RTP 96\r\na=rtpmap:96 H264/90000\r\na=sendonly\r\na=candidate:dummy\r\n';
    const send = vi.fn();
    const replaceTrack = vi.fn(async () => {});
    const dc = { readyState: 'open', send, close: vi.fn(), onmessage: (_e: { data: string }) => {} };
    const pc = {
        iceGatheringState: 'complete',
        localDescription: { sdp: offer },
        addTransceiver: () => ({ sender: { replaceTrack } }),
        createDataChannel: () => dc,
        createOffer: async () => ({}),
        setLocalDescription: async () => {},
        setRemoteDescription: vi.fn(async () => {}),
        getReceivers: () => [],
        close: vi.fn(),
    };
    vi.stubGlobal('isSecureContext', true);
    vi.stubGlobal(
        'RTCPeerConnection',
        class {
            constructor() {
                return pc;
            }
        },
    );
    vi.stubGlobal('RTCRtpSender', { getCapabilities: () => ({ codecs: [{ mimeType: 'video/H264' }] }) });
    vi.stubGlobal(
        'HTMLCanvasElement',
        class {
            captureStream() {}
        },
    );
    vi.stubGlobal('MediaStreamTrack', class {});
    vi.stubGlobal(
        'Audio',
        class {
            pause() {}
        },
    );
    vi.stubGlobal(
        'AudioContext',
        class {
            state = 'running';
            async resume() {}
            createMediaStreamDestination() {
                return { stream: { getAudioTracks: () => [{ readyState: 'live', stop() {} }] } };
            }
            createOscillator() {
                return { start() {}, connect: (x: unknown) => x };
            }
            createGain() {
                return { gain: {}, connect() {} };
            }
            async close() {}
        },
    );
    let answer!: (data: unknown) => void;
    const post = vi.spyOn(core, 'api').mockImplementation(
        () =>
            new Promise((resolve) => {
                answer = resolve;
            }),
    );
    const emit = vi.fn();
    const t = new OpenAILiveTransport(2, {} as HTMLCanvasElement, 640, 360, 1, emit, vi.fn());
    const open = expect(t.open()).rejects.toThrow('已停止');
    await vi.advanceTimersByTimeAsync(50);
    expect(post).toHaveBeenCalledOnce();
    const close = t.close();
    answer({ sdp: offer.replace('sendonly', 'recvonly') });
    await vi.advanceTimersByTimeAsync(100);
    expect(send).toHaveBeenCalledOnce();
    expect(JSON.parse(send.mock.calls[0][0]).type).toBe('session.close');
    dc.onmessage({
        data: JSON.stringify({
            type: 'session.closed',
            event_id: 'done',
            reason: 'close_requested',
            usage: { seconds: 1 },
        }),
    });
    await vi.advanceTimersByTimeAsync(100);
    await Promise.all([close, open]);
    t.dispose();
    expect(replaceTrack.mock.calls).toEqual([[null]]);
    expect(emit).toHaveBeenCalledWith(expect.objectContaining({ type: 'session.closed' }));
    expect(vi.getTimerCount()).toBe(0);
});
