import { test, expect } from '@playwright/test';
import { build } from 'vite';
import type * as Live from '../../resources/js/review/live';
import type { Signal } from '../../resources/js/review/core';

declare global {
    interface Window {
        ReviewLive: typeof Live;
    }
}

// No Live credential, device permission or transport outside this page.
// The SDP answer and protocol events come from a second peer in Chromium.
test.beforeEach(async ({ page }) => {
    const bundle = await build({
        configFile: false,
        logLevel: 'error',
        build: {
            write: false,
            lib: { entry: 'resources/js/review/live.ts', name: 'ReviewLive', formats: ['iife'] },
        },
    });
    const result = Array.isArray(bundle) ? bundle[0] : bundle;
    if (!('output' in result)) throw Error('Expected an in-memory build');
    await page.goto('/login');
    await page.addScriptTag({ content: result.output[0].code });
});
test('empty ICE offer stops before any signaling request', async ({ page }) => {
    const check = await page.evaluate(async () => {
        const { OpenAILiveTransport } = window.ReviewLive;
        let attempts = 0;
        window.fetch = async () => {
            attempts++;
            throw Error('Unexpected network request');
        };
        const RealPeer = window.RTCPeerConnection;
        window.RTCPeerConnection = class extends RealPeer {
            override get localDescription() {
                const offer = super.localDescription;
                return offer
                    ? new RTCSessionDescription({
                          type: offer.type,
                          sdp: offer.sdp.replace(/^a=candidate:.*$/gm, ''),
                      })
                    : null;
            }
        };
        const t = new OpenAILiveTransport(
            1,
            document.createElement('canvas'),
            320,
            180,
            210000,
            () => {},
            () => {},
        );
        try {
            await t.open();
            return null;
        } catch (e) {
            return { message: String(e), attempts };
        } finally {
            t.dispose();
        }
    });
    expect(check?.attempts).toBe(0);
    expect(check?.message).toContain('未收集到 ICE');
});
test('offline H264 peer receives red and blue pixels and acknowledges the end', async ({ page }) => {
    test.setTimeout(40000);
    const candidates = await page.evaluate(async () => {
        const pc = new RTCPeerConnection();
        try {
            pc.createDataChannel('test');
            await pc.setLocalDescription(await pc.createOffer());
            while (pc.iceGatheringState !== 'complete')
                await new Promise((resolve) => setTimeout(resolve, 50));
            return pc.localDescription!.sdp.includes('a=candidate:');
        } finally {
            pc.close();
        }
    });
    test.skip(!candidates, '浏览器未提供本地 ICE 候选，无法在此环境完成双端媒体验证');
    const report = await page.evaluate(async () => {
        const { OpenAILiveTransport, capability } = window.ReviewLive;
        if (capability()) throw Error(capability());
        const canvas = document.createElement('canvas'),
            video = document.createElement('video');
        canvas.width = 320;
        canvas.height = 180;
        video.muted = true;
        const draw = canvas.getContext('2d')!;
        const paint = (color: string) => {
            draw.fillStyle = color;
            draw.fillRect(0, 0, 320, 180);
        };
        paint('red');
        const sample = document.createElement('canvas').getContext('2d')!;
        const delay = (ms: number) => new Promise((resolve) => setTimeout(resolve, ms));
        const peer = new RTCPeerConnection(),
            events: Signal[] = [],
            issues: string[] = [];
        peer.ontrack = (e) => {
            if (e.track.kind === 'video') {
                video.srcObject = new MediaStream([e.track]);
                void video.play();
            }
        };
        peer.ondatachannel = (e) => {
            const dc = e.channel;
            const send = (type: string, fields = {}) =>
                dc.send(JSON.stringify({ type, event_id: crypto.randomUUID(), ...fields }));
            const start = () => send('session.started');
            if (dc.readyState === 'open') start();
            else dc.onopen = start;
            dc.onmessage = (e) => {
                const msg = JSON.parse(e.data);
                if (
                    msg.type === 'session.instructions.append' &&
                    msg.delegation_id === null &&
                    msg.content === window.ReviewLive.closingPrompt
                ) {
                    send('session.instructions.appended', { client_event_id: msg.event_id });
                    send('session.output_transcript.delta', {
                        delta: '模拟总结，评审完毕。',
                        start_ms: 1000,
                        end_ms: 1500,
                    });
                }
                if (msg.type === 'session.close')
                    send('session.closed', { reason: 'close_requested', usage: { seconds: 4 } });
            };
        };
        window.fetch = async (url, init) => {
            if (url !== '/runs/42/connect') throw Error('Unexpected request');
            const { sdp } = JSON.parse(String(init!.body));
            await peer.setRemoteDescription({ type: 'offer', sdp });
            await peer.setLocalDescription(await peer.createAnswer());
            while (peer.iceGatheringState !== 'complete') await delay(15);
            return Response.json({ sdp: peer.localDescription!.sdp });
        };
        const t = new OpenAILiveTransport(
            42,
            canvas,
            320,
            180,
            210000,
            (e) => events.push(e),
            (reason) => issues.push(reason),
        );
        async function seen(index: number) {
            for (let i = 0; i < 50; i++) {
                await delay(60);
                if (video.readyState < 2) continue;
                sample.drawImage(video, 0, 0, 10, 10);
                if (sample.getImageData(5, 5, 1, 1).data[index] > 180) return true;
            }
            return false;
        }
        try {
            await t.open();
            t.progress(0);
            const red = await seen(0);
            paint('blue');
            const blue = await seen(2);
            for (let i = 0; i < 25 && events.filter((e) => e.type === 'sent').length < 2; i++)
                await delay(100);
            await t.end();
            await delay(250);
            await t.close();
            return { red, blue, issues, types: Array.from(new Set(events.map((e) => e.type))) };
        } finally {
            t.dispose();
            peer.close();
        }
    });
    expect(report).toEqual({
        red: true,
        blue: true,
        issues: [],
        types: [
            'session.started',
            'video_started',
            'sent',
            'video_stopped',
            'session.instructions.appended',
            'session.output_transcript.delta',
            'session.closed',
        ],
    });
});
