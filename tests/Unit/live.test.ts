import { test, expect, vi } from 'vitest';
import { LiveEvents, Outbound, OpenAILiveTransport, videoNegotiated } from '../../resources/js/review/live';
import { output, type Signal } from '../../resources/js/review/core';

test('requires active H264 video with compatible direction', () => {
    const video = 'm=video 9 UDP/TLS/RTP/SAVPF 102\r\na=rtpmap:102 H264/90000\r\na=sendonly\r\n';
    expect(videoNegotiated(video)).toBe(true);
    expect(videoNegotiated(video.replace('H264', 'VP8'))).toBe(false);
    expect(videoNegotiated(video.replace('9 UDP', '0 UDP'))).toBe(false);
    expect(videoNegotiated(video, true)).toBe(false);
    expect(videoNegotiated(video.replace('sendonly', 'recvonly'), true)).toBe(true);
});
test('outbound requires increasing frame and byte counters', () => {
    const p = new Outbound();
    expect(p.check(0, 0)).toBe(false);
    expect(p.check(250, 0)).toBe(false);
    expect(p.check(250, 1)).toBe(false);
    expect(p.check(480, 2)).toBe(true);
});
test('ack correlated, delegation declined, late and duplicate events excluded', () => {
    const entries: Signal[] = [],
        send = vi.fn();
    const stream = new LiveEvents((e) => entries.push(e), send);
    stream.ackId = 'end';
    const push = (type: string, event_id: string, extra = {}) =>
        stream.handle(JSON.stringify({ type, event_id, ...extra }));
    push('session.instructions.appended', 'a', { client_event_id: 'other' });
    push('session.started', 's');
    push('session.delegation.created', 'd', { delegation: { id: 'job', target: 'client' } });
    expect(send).toHaveBeenCalledWith(
        expect.objectContaining({ delegation_id: 'job', type: 'session.instructions.append' }),
    );
    push('session.instructions.appended', 'b', { client_event_id: 'end' });
    push('session.instructions.appended', 'b', { client_event_id: 'end' });
    push('session.closed', 'c', { reason: 'expired', usage: { seconds: 15, paused_seconds: 2 } });
    push(output, 'late', { delta: '污染', start_ms: 0, end_ms: 1 });
    expect(entries.map((e) => e.event_id)).toEqual(['s', 'd', 'b', 'c']);
    expect(entries.at(-1)?.paused_seconds).toBe(2);
});
test('timeout releases tracks, audio context and peer without claiming a closed event', async () => {
    vi.useFakeTimers();
    vi.stubGlobal('window', globalThis);
    try {
        const emit = vi.fn(),
            stop = vi.fn(),
            close = vi.fn(),
            send = vi.fn();
        const t = new OpenAILiveTransport(1, {} as HTMLCanvasElement, 640, 360, 210000, emit, vi.fn());
        Object.assign(t, {
            negotiated: true,
            track: { stop },
            silence: { stop },
            ctx: { close },
            pc: { close, getReceivers: () => [] },
            dc: { close, send, readyState: 'open' },
        });
        const result = expect(t.close()).rejects.toThrow('超时');
        expect(stop).toHaveBeenCalledOnce();
        await vi.advanceTimersByTimeAsync(15100);
        await result;
        t.dispose();
        t.dispose();
        expect(close).toHaveBeenCalledTimes(3);
        expect(stop).toHaveBeenCalledTimes(2);
        expect(emit).not.toHaveBeenCalled();
    } finally {
        vi.useRealTimers();
        vi.unstubAllGlobals();
    }
});
