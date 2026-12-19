import { api, input, output, type Signal } from './core';
import type { Listener, ReviewTransport } from './transport';

export const closingPrompt = '播放结束，请现在按本轮要求给出评审，最后说评审完毕。';
export function videoNegotiated(sdp: string, answer = false) {
    const video = sdp.split(/(?=^m=)/m).find((m) => m.startsWith('m=video '));
    if (!video || /^m=video 0 /.test(video)) return false;
    const formats = video.split(/\r?\n/)[0].split(' ').slice(3);
    const h264 = Array.from(video.matchAll(/^a=rtpmap:(\d+) H264\/90000\r?$/gim)).some((m) =>
        formats.includes(m[1]),
    );
    return h264 && (answer ? /^a=(recvonly|sendrecv)\r?$/m : /^a=sendonly\r?$/m).test(video);
}
export function capability() {
    if (
        !window.isSecureContext ||
        !window.RTCPeerConnection ||
        !window.RTCRtpSender?.getCapabilities ||
        !HTMLCanvasElement.prototype.captureStream ||
        !window.AudioContext ||
        !window.MediaStreamTrack
    )
        return '缺少安全上下文、WebRTC、Canvas 或音频支持，仅支持本地复核';
    if (!RTCRtpSender.getCapabilities('video')?.codecs.some((c) => c.mimeType.toLowerCase() === 'video/h264'))
        return '无法发送 H.264，仅支持本地复核';
    return '';
}
export class Outbound {
    private previous?: [number, number];
    check(bytes: number, frames: number) {
        const prev = this.previous;
        this.previous = [bytes, frames];
        return !!prev && bytes > prev[0] && frames > prev[1];
    }
}

// Accept a strict subset of events. Never persist arbitrary protocol payloads.
export class LiveEvents {
    started = false;
    closed = false;
    ackId = '';
    private seen = new Set<string>();
    constructor(
        private emit: Listener,
        private send: (msg: object) => void,
    ) {}
    handle(raw: string) {
        if (this.closed) return;
        const data = JSON.parse(raw);
        const { type, event_id, usage } = data;
        if (type === 'error') throw Error('Live 事件错误');
        if (typeof event_id !== 'string' || this.seen.has(event_id)) return;
        this.seen.add(event_id);
        const msg: Signal = { type, event_id };
        switch (type) {
            case 'session.started':
                if (this.started) return;
                this.started = true;
                break;
            case 'session.instructions.appended':
                if (!this.ackId || data.client_event_id !== this.ackId) return;
                break;
            case 'session.delegation.created':
                if (data.delegation?.target === 'client' && data.delegation.id) {
                    this.send({
                        type: 'session.instructions.append',
                        event_id: crypto.randomUUID(),
                        delegation_id: data.delegation.id,
                        content: '无法执行此委派。请仅依据已见画面继续审片，不要调用工具。',
                    });
                }
                break;
            case output:
            case input:
                if (
                    typeof data.delta !== 'string' ||
                    !Number.isInteger(data.start_ms) ||
                    !Number.isInteger(data.end_ms)
                )
                    return;
                Object.assign(msg, { delta: data.delta, start_ms: data.start_ms, end_ms: data.end_ms });
                break;
            case 'session.closed':
            case 'session.usage.updated':
                if (!Number.isInteger(usage?.seconds) || usage.seconds < 0) throw Error('用量不明');
                msg.seconds = usage.seconds;
                if (Number.isInteger(usage.paused_seconds)) msg.paused_seconds = usage.paused_seconds;
                if (type === 'session.closed') {
                    msg.reason = [
                        'close_requested',
                        'expired',
                        'content',
                        'remote_hangup',
                        'connection_lost',
                    ].includes(data.reason)
                        ? data.reason
                        : 'other';
                    this.closed = true;
                }
                break;
            default:
                return;
        }
        this.emit(msg);
    }
}

export class OpenAILiveTransport implements ReviewTransport {
    private pc?: RTCPeerConnection;
    private dc?: RTCDataChannel;
    private ctx?: AudioContext;
    private silence?: MediaStreamTrack;
    private microphone?: MediaStream;
    private voiceGeneration = 0;
    private requestingVoice = false;
    private audio?: RTCRtpSender;
    private video?: RTCRtpSender;
    private track?: MediaStreamTrack;
    private remote?: HTMLAudioElement;
    private disposed = false;
    private closing = false;
    private samples = 0;
    private attached = false;
    private signaling = false;
    private stoppedVideo = false;
    private negotiated = false;
    private statsBusy = false;
    private lastGrowth?: number;
    private redraw = 0;
    private frame = 0;
    private statsTimer = 0;
    private waiters = new Set<() => void>();
    private probe = new Outbound();
    private protocol = new LiveEvents(
        (s) => {
            if (s.type === 'session.closed') void this.stopVideo()?.catch(() => {});
            this.emit(s);
        },
        (msg) => this.send(msg),
    );
    constructor(
        private id: number,
        private source: HTMLCanvasElement | HTMLVideoElement,
        private width: number,
        private height: number,
        private estimate: number,
        private emit: Listener,
        private fail: (reason: string) => void,
    ) {}

    private wait(until: () => boolean, timeout: number) {
        return new Promise<void>((resolve, reject) => {
            const started = performance.now();
            const check = () => {
                try {
                    const ready = !this.disposed && until();
                    if (!ready && !this.disposed && performance.now() - started < timeout) return;
                    if (ready) resolve();
                    else reject(Error('等待 Live 信令超时或连接已释放'));
                } catch (error) {
                    reject(error);
                }
                clearInterval(interval);
                this.waiters.delete(check);
            };
            const interval = window.setInterval(check, 40);
            this.waiters.add(check);
            check();
        });
    }
    private checkActive() {
        if (this.disposed || this.closing || this.protocol.closed) throw Error('会话已停止');
    }
    private send(msg: object) {
        if (this.dc?.readyState !== 'open') throw Error('数据通道不可用');
        this.dc.send(JSON.stringify(msg));
    }
    async open() {
        const missing = capability();
        if (missing) throw Error(missing);
        const pc = (this.pc = new RTCPeerConnection());
        const ctx = (this.ctx = new AudioContext());
        void ctx.resume().catch(() => this.fail('error'));
        await this.wait(() => ctx.state === 'running', 3000);
        this.checkActive();
        const destination = ctx.createMediaStreamDestination();
        const oscillator = ctx.createOscillator(),
            gain = ctx.createGain();
        gain.gain.value = 0;
        oscillator.connect(gain).connect(destination);
        oscillator.start();
        this.silence = destination.stream.getAudioTracks()[0];
        if (!this.silence || this.silence.readyState !== 'live') throw Error('无法生成静音音轨');
        this.audio = pc.addTransceiver(this.silence, { direction: 'sendrecv' }).sender;
        const transceiver = pc.addTransceiver('video', { direction: 'sendonly' });
        this.video = transceiver.sender;
        const codecs = RTCRtpSender.getCapabilities('video')!.codecs.filter(
            (c) => c.mimeType.toLowerCase() === 'video/h264',
        );
        transceiver.setCodecPreferences?.(codecs);
        this.remote = new Audio();
        pc.ontrack = (e) => {
            if (e.track.kind === 'audio' && this.remote && !this.disposed) {
                this.remote.srcObject = new MediaStream([e.track]);
                void this.remote.play().catch(() => {});
            }
        };
        pc.onconnectionstatechange = () => {
            if (!this.closing && ['failed', 'disconnected', 'closed'].includes(pc.connectionState))
                this.fail('disconnect');
        };
        const dc = (this.dc = pc.createDataChannel('oai-events'));
        dc.onmessage = (e) => {
            if (this.disposed) return;
            try {
                this.protocol.handle(e.data);
                if (this.protocol.closed && !this.closing) this.fail('disconnect');
            } catch {
                this.fail('error');
            }
        };
        dc.onclose = dc.onerror = () => {
            if (!this.closing) this.fail('disconnect');
        };
        await pc.setLocalDescription(await pc.createOffer());
        await this.wait(() => pc.iceGatheringState === 'complete', 8000);
        this.checkActive();
        const sdp = pc.localDescription?.sdp;
        if (!sdp?.includes('a=candidate:')) throw Error('未收集到 ICE 候选，未发起付费连接，仅支持本地复核');
        if (!videoNegotiated(sdp)) throw Error('未协商 H.264，仅支持本地复核');
        // If stop races a paid POST, finish signaling only to send session.close.
        // Never attach the film after cancellation or retry the POST.
        this.signaling = true;
        try {
            const answer = await api<{ sdp: string }>('/runs/' + this.id + '/connect', {
                sdp,
                authorized: true,
                request_id: crypto.randomUUID(),
                estimate: this.estimate,
            });
            if (this.disposed) throw Error('会话已释放');
            await pc.setRemoteDescription({ type: 'answer', sdp: answer.sdp });
            this.negotiated = true;
            if (!videoNegotiated(answer.sdp, true)) throw Error('服务端未接收 H.264 视频');
        } finally {
            this.signaling = false;
        }
        this.checkActive();
        await this.wait(() => dc.readyState === 'open' && this.protocol.started, 12000);
        this.checkActive();
        const canvas = document.createElement('canvas');
        canvas.width = this.width;
        canvas.height = this.height;
        const draw = canvas.getContext('2d', { alpha: false })!;
        const refresh = () => {
            if (!this.stoppedVideo) draw.drawImage(this.source, 0, 0, this.width, this.height);
        };
        const source = this.source;
        if (source instanceof HTMLVideoElement && typeof source.requestVideoFrameCallback === 'function') {
            const paint: VideoFrameRequestCallback = () => {
                if (this.stoppedVideo) return;
                refresh();
                this.frame = source.requestVideoFrameCallback(paint);
            };
            this.frame = source.requestVideoFrameCallback(paint);
        }
        refresh();
        this.redraw = window.setInterval(refresh, 1000 / 24);
        this.track = canvas.captureStream(24).getVideoTracks()[0];
        if (!this.track) throw Error('无法采集画面');
        await this.video.replaceTrack(this.track);
        this.checkActive();
        this.attached = true;
        this.emit({ type: 'video_started' });
        // Start the coverage window on the first playback anchor, not a still preview.
    }
    progress(_us: number) {
        if (this.lastGrowth !== undefined || !this.attached || this.stoppedVideo) return;
        this.lastGrowth = performance.now();
        const sample = () => {
            if (this.stoppedVideo) return;
            if (this.stale()) return this.fail('no_video');
            void this.measure().catch(() => this.fail('no_video'));
        };
        this.statsTimer = window.setInterval(sample, 500);
        sample();
    }
    private stale() {
        return this.lastGrowth === undefined || performance.now() - this.lastGrowth > 4000;
    }
    private async measure() {
        if (this.statsBusy || !this.video || this.stoppedVideo) return;
        this.statsBusy = true;
        try {
            const stats = await this.video.getStats();
            if (this.stoppedVideo) return;
            if (this.stale()) return this.fail('no_video');
            let grew = false;
            stats.forEach((stat) => {
                if (stat.type === 'outbound-rtp' && (stat.kind ?? stat.mediaType) === 'video') {
                    if (this.probe.check(stat.bytesSent, stat.framesSent ?? stat.framesEncoded)) grew = true;
                }
            });
            if (grew) {
                this.lastGrowth = performance.now();
                this.samples++;
                this.emit({ type: 'sent' });
            }
        } finally {
            this.statsBusy = false;
        }
    }
    private stopVideo() {
        if (this.stoppedVideo) return;
        this.stoppedVideo = true;
        clearInterval(this.redraw);
        clearInterval(this.statsTimer);
        if (this.frame && this.source instanceof HTMLVideoElement)
            this.source.cancelVideoFrameCallback(this.frame);
        this.track?.stop();
        if (this.attached) this.emit({ type: 'video_stopped' });
        return this.video?.replaceTrack(null);
    }
    async end() {
        const covered = this.samples >= 2 && !this.stale();
        await this.stopVideo();
        if (!covered) {
            this.fail('no_video');
            return;
        }
        this.checkActive();
        this.protocol.ackId = crypto.randomUUID();
        this.send({
            type: 'session.instructions.append',
            event_id: this.protocol.ackId,
            delegation_id: null,
            content: closingPrompt,
        });
    }
    private releaseMic() {
        this.voiceGeneration++;
        this.microphone?.getTracks().forEach((t) => t.stop());
        this.microphone = undefined;
    }
    async voice(on: boolean) {
        if (!this.audio || !this.silence || !this.protocol.ackId || this.disposed || this.closing)
            return false;
        if (!on) {
            this.releaseMic();
            await this.audio.replaceTrack(this.silence);
            void this.remote?.play().catch(() => {});
            return false;
        }
        if (this.requestingVoice || this.microphone) return !!this.microphone;
        this.requestingVoice = true;
        const generation = ++this.voiceGeneration;
        try {
            const stream = await navigator.mediaDevices.getUserMedia({
                audio: { echoCancellation: true },
                video: false,
            });
            if (generation !== this.voiceGeneration) {
                stream.getTracks().forEach((t) => t.stop());
                return false;
            }
            this.microphone = stream;
            this.remote?.pause();
            await this.audio.replaceTrack(stream.getAudioTracks()[0]);
            if (generation !== this.voiceGeneration) return false;
            this.emit({ type: 'voice' });
            return true;
        } catch (e) {
            if (generation === this.voiceGeneration) {
                this.releaseMic();
                void this.remote?.play().catch(() => {});
            }
            throw e;
        } finally {
            this.requestingVoice = false;
        }
    }
    async close() {
        if (this.closing || this.disposed) return;
        this.closing = true;
        void this.stopVideo()?.catch(() => {});
        this.releaseMic();
        if (this.protocol.closed || (!this.signaling && !this.negotiated)) return;
        let requested = false;
        await this.wait(() => {
            if (!this.signaling && !this.negotiated) return true;
            if (this.negotiated && !requested && this.dc?.readyState === 'open' && !this.protocol.closed) {
                requested = true;
                this.send({ type: 'session.close', event_id: crypto.randomUUID() });
            }
            return this.protocol.closed;
        }, 15000);
    }
    dispose() {
        if (this.disposed) return;
        this.disposed = true;
        this.closing = true;
        for (const cancel of this.waiters) cancel();
        if (!this.stoppedVideo) void this.stopVideo()?.catch(() => {});
        this.releaseMic();
        this.silence?.stop();
        this.pc?.getReceivers().forEach((r) => r.track.stop());
        if (this.remote) {
            this.remote.pause();
            this.remote.srcObject = null;
        }
        this.dc?.close();
        this.pc?.close();
        void this.ctx?.close();
    }
}
