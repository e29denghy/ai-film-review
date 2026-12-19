import { duration, frames, type Role } from './core';
export interface LocalFile {
    url: string;
    us: number;
    digest: string | null;
    width: number;
    height: number;
}
export async function readLocal(file: File, hash: boolean): Promise<LocalFile> {
    const url = URL.createObjectURL(file),
        probe = document.createElement('video');
    try {
        probe.muted = true;
        probe.playsInline = true;
        await new Promise<void>((resolve, reject) => {
            const timeout = setTimeout(reject, 12000);
            probe.onloadeddata = () => {
                clearTimeout(timeout);
                resolve();
            };
            probe.onerror = () => {
                clearTimeout(timeout);
                reject();
            };
            probe.src = url;
        });
        // Some locally recorded WebM files have no duration until the first seek.
        if (probe.duration === Infinity) {
            await new Promise<void>((resolve, reject) => {
                const timeout = setTimeout(reject, 5000);
                probe.ondurationchange = () => {
                    if (Number.isFinite(probe.duration)) {
                        clearTimeout(timeout);
                        resolve();
                    }
                };
                probe.currentTime = 86400;
            });
        }
        if (!probe.videoWidth || !Number.isFinite(probe.duration) || probe.duration <= 0) throw Error();
        const digest = hash
            ? Array.from(
                  new Uint8Array(await crypto.subtle.digest('SHA-256', await file.arrayBuffer())),
                  (n) => n.toString(16).padStart(2, '0'),
              ).join('')
            : null;
        return {
            url,
            us: Math.round(probe.duration * 1e6),
            digest,
            width: probe.videoWidth,
            height: probe.videoHeight,
        };
    } catch {
        URL.revokeObjectURL(url);
        throw Error('视频无法解码或校验失败，请更换本地文件。');
    } finally {
        probe.removeAttribute('src');
        probe.load();
    }
}

// Pixel-only source shared by local preview and the optional synthetic diagnostic.
export function paint(canvas: HTMLCanvasElement, role: Role, t: number) {
    const ctx = canvas.getContext('2d')!,
        w = canvas.width,
        h = canvas.height;
    ctx.fillStyle = '#101822';
    ctx.fillRect(0, 0, w, h);
    if (role === 'D') {
        const x = w * (0.2 + (0.6 * t) / 6);
        ctx.fillStyle = t < 3 ? '#fa3145' : '#2266ff';
        if (t < 3) ctx.fillRect(x - h * 0.2, h * 0.3, h * 0.4, h * 0.4);
        else {
            ctx.beginPath();
            ctx.arc(x, h * 0.5, h * 0.22, 0, Math.PI * 2);
            ctx.fill();
        }
        return;
    }
    const f = role === 'C' ? (frames[Math.min(11, Math.floor(t / 2))] - 912) / 576 : t / duration[role];
    const sky = ctx.createLinearGradient(0, 0, 0, h);
    sky.addColorStop(0, '#16283d');
    sky.addColorStop(0.5, '#77516b');
    sky.addColorStop(0.78, '#fd986d');
    sky.addColorStop(1, '#311f39');
    ctx.fillStyle = sky;
    ctx.fillRect(0, 0, w, h);
    const x = w * (0.15 + 0.7 * f),
        y = h * (0.58 - 0.28 * Math.sin(f * Math.PI));
    ctx.fillStyle = '#ffdd9a';
    ctx.beginPath();
    ctx.arc(x, y, h * 0.15, 0, Math.PI * 2);
    ctx.fill();
    for (let layer = 0; layer < 4; layer++) {
        ctx.fillStyle = ['#87515c', '#542f4a', '#281f38', '#141826'][layer];
        ctx.beginPath();
        ctx.moveTo(0, h);
        for (let i = 0; i <= w; i += 2) {
            const p = i / w + f * 0.08;
            ctx.lineTo(
                i,
                h *
                    (0.56 +
                        0.11 * layer +
                        0.08 * Math.cos(p * 10 + layer) +
                        0.035 * Math.sin(p * 31 + layer * 3) +
                        0.018 * Math.sin(p * 87 + layer)),
            );
        }
        ctx.lineTo(w, h);
        ctx.fill();
    }
}
export class Player {
    private frame = 0;
    private tick = 0;
    private start = 0;
    private offset = 0;
    private speed = 1;
    private active = false;
    private role: Role = 'A';
    private local = false;
    private time = 0;
    constructor(
        private video: HTMLVideoElement,
        private canvas: HTMLCanvasElement,
        private update: (us: number, playing: boolean) => void,
        private finish: () => void,
        private interrupt: (why: string) => void,
    ) {
        video.onended = () => this.end();
        video.onwaiting = () => {
            if (this.active && video.currentTime > 0.05) this.interrupt('stall');
        };
        video.onerror = () => {
            if (this.active) this.interrupt('error');
        };
        video.onpause = () => {
            if (this.active && !video.ended) this.interrupt('pause');
        };
    }
    get source() {
        return this.local ? this.video : this.canvas;
    }
    get driver() {
        return !this.local
            ? 'synthetic'
            : typeof this.video.requestVideoFrameCallback === 'function'
              ? 'frame'
              : 'timer';
    }
    private localLength = 0;
    get length() {
        return this.local ? this.localLength : duration[this.role];
    }
    load(role: Role, file?: LocalFile) {
        this.stop();
        this.role = role;
        this.local = !!file;
        this.time = 0;
        this.video.removeAttribute('src');
        if (file) {
            this.localLength = file.us / 1e6;
            this.video.src = file.url;
        } else paint(this.canvas, role, 0);
        this.video.load();
        this.update(0, false);
    }
    seek(seconds: number) {
        if (!Number.isFinite(this.length)) return;
        this.time = Math.max(0, Math.min(this.length, seconds));
        if (this.local) this.video.currentTime = this.time;
        else paint(this.canvas, this.role, this.time);
        this.offset = this.time;
        this.start = performance.now();
        this.update(Math.round(this.time * 1e6), this.active);
    }
    async play(speed = 1) {
        if (this.active) return;
        if (this.time >= this.length) this.seek(0);
        this.speed = speed;
        this.active = true;
        this.start = performance.now();
        this.offset = this.time;
        if (this.local) {
            this.video.playbackRate = speed;
            this.video.muted = true;
            this.video.loop = false;
            try {
                await this.video.play();
            } catch {
                this.stop();
                throw Error('无法开始播放，请检查格式与浏览器权限');
            }
            if (!this.active) return;
            if (this.driver === 'frame') {
                const step: VideoFrameRequestCallback = (_, meta) => {
                    if (!this.active) return;
                    this.time = meta.mediaTime;
                    this.update(Math.round(this.time * 1e6), true);
                    this.frame = this.video.requestVideoFrameCallback(step);
                };
                this.frame = this.video.requestVideoFrameCallback(step);
                return;
            }
        }
        const loop = () => {
            if (!this.active) return;
            this.time = this.local
                ? this.video.currentTime
                : this.offset + (performance.now() - this.start) * 0.001 * this.speed;
            if (!this.local && this.time >= this.length) {
                this.end();
                return;
            }
            if (!this.local) paint(this.canvas, this.role, this.time);
            this.update(Math.round(this.time * 1e6), true);
            this.tick = requestAnimationFrame(loop);
        };
        loop();
    }
    private end() {
        if (!this.active) return;
        this.time = this.length;
        this.stop();
        this.finish();
    }
    stop() {
        this.active = false;
        this.video.pause();
        cancelAnimationFrame(this.tick);
        if (this.frame) this.video.cancelVideoFrameCallback(this.frame);
        this.frame = 0;
        this.update(Math.round(this.time * 1e6), false);
    }
}
