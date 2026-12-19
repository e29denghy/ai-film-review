import { ref, shallowRef } from 'vue';
import { api, Journal, output, transcript, type Entry, type Detail, type Signal } from './core';
import type { ReviewTransport, Listener } from './transport';
import type { Player } from './player';

export function useSession(player: () => Player, report: (msg: string) => void, reload: () => Promise<void>) {
    const state = ref(''),
        events = shallowRef<Entry[]>([]),
        detail = ref<Detail>(),
        mic = ref(false),
        micBusy = ref(false),
        seconds = ref(0);
    let current: ReviewTransport | undefined,
        runId = 0,
        length = 0,
        log = new Journal(),
        lastAnchor = -1;
    let finishReason = '';
    let closing = false,
        alive = false,
        saved = 0,
        write: Promise<void> | undefined,
        timer = 0,
        deadline = 0,
        wait = 0;
    function summary() {
        const end = events.value.findIndex((e) => e.type === 'ended');
        return end < 0 ? '' : transcript(events.value.slice(end + 1));
    }
    function hasSummary() {
        return !!summary().replace(/评审完毕[。.!！\s]*$/u, '').trim();
    }
    function emit(signal: Signal) {
        if (!alive || log.events.at(-1)?.type === 'session.closed' || !log.push(signal)) return;
        events.value = log.events.slice();
        seconds.value = log.seconds;
        if (signal.type === output && state.value === '等待评语') {
            if (/\S[\s\S]*评审完毕[。.!！\s]*$/.test(summary())) void stop('complete');
        }
    }
    async function flush() {
        if (write) await write;
        while (saved < log.events.length) {
            if (write) {
                await write;
                continue;
            }
            const batch = log.events.slice(saved, saved + 10);
            while (batch.length > 1 && new Blob([JSON.stringify(batch)]).size > 48000) batch.pop();
            write = api('/runs/' + runId + '/events', { events: batch })
                .then(() => {
                    saved += batch.length;
                })
                .finally(() => {
                    write = undefined;
                });
            await write;
        }
    }
    function progress(us: number) {
        if (state.value !== '播放中') return;
        const at = Math.min(length, us);
        if (lastAnchor < 0 || at - lastAnchor >= 500000) {
            emit({ type: lastAnchor < 0 ? 'first' : 'progress', media_us: at });
            lastAnchor = at;
        }
        current?.progress(at);
    }
    function mark(us: number) {
        emit({ type: 'marker', media_us: Math.min(length, us) });
    }
    async function run(
        id: number,
        duration: number,
        limit: number,
        factory: (emit: Listener, fail: (why: string) => void) => ReviewTransport,
    ) {
        runId = id;
        log = new Journal();
        saved = 0;
        micBusy.value = false;
        seconds.value = 0;
        events.value = [];
        detail.value = undefined;
        length = duration;
        lastAnchor = -1;
        closing = false;
        alive = true;
        const token = log;
        state.value = '协商中';
        try {
            current = factory(
                (s) => {
                    if (log === token) emit(s);
                },
                (why) => {
                    if (log === token) void stop(why);
                },
            );
            if (limit) deadline = window.setTimeout(() => stop('limit'), limit * 1000);
            await current.open();
            if (!alive || closing || log !== token) return;
            state.value = '就绪';
            await flush();
            if (!alive || closing || log !== token) return;
            timer = window.setInterval(() => {
                flush().catch(() => stop('error'));
            }, 1500);
            state.value = '播放中';
            await player().play(1);
        } catch (e) {
            if (log === token && !closing) {
                report(String(e));
                await stop('error');
            }
        }
    }
    async function end() {
        if (state.value !== '播放中') return;
        emit({ type: 'ended', media_us: length });
        state.value = '等待评语';
        wait = window.setTimeout(() => stop('timeout'), 45000);
        try {
            await current?.end();
        } catch {
            await stop('error');
        }
    }
    async function stop(reason = 'stop') {
        if (!alive || closing) return;
        closing = true;
        finishReason = reason;
        if (state.value === '等待评语') emit({ type: 'answer_end' });
        if (['stall', 'pause'].includes(reason)) emit({ type: reason, media_us: Math.max(lastAnchor, 0) });
        state.value = '收尾中';
        player().stop();
        clearInterval(timer);
        clearTimeout(deadline);
        clearTimeout(wait);
        try {
            await current?.close();
        } catch {
            report('未确认会话关闭，请核对用量。');
        } finally {
            current?.dispose();
            current = undefined;
            mic.value = false;
            alive = false;
        }
        await save();
    }
    async function save() {
        try {
            await flush();
            detail.value = await api<Detail>('/runs/' + runId + '/finish', { reason: finishReason });
        } catch {
            report('记录未全部封存。请检查连接，重试保存或在历史中处理未完成轮次。');
            state.value = '保存失败';
            return;
        }
        state.value = '';
        await reload();
    }
    async function retry() {
        if (state.value === '保存失败') {
            state.value = '收尾中';
            report('');
            await save();
        }
    }
    async function voice(on: boolean) {
        if (micBusy.value || state.value !== '等待评语' || !current?.voice) return;
        const token = log;
        micBusy.value = true;
        try {
            const enabled = await current.voice(on);
            if (log === token) mic.value = enabled && alive && !closing;
        } catch {
            if (log === token && alive && !closing) {
                mic.value = false;
                report('麦克风不可用，未发出语音口令。');
            }
        } finally {
            if (log === token) micBusy.value = false;
        }
    }
    function manual() {
        if (state.value !== '等待评语' || !hasSummary()) return;
        emit({ type: 'manual' });
        void stop('complete');
    }
    function leave() {
        if (!alive) return;
        void stop('leave');
        // pagehide may suspend all timers. Preserve the last unsaved packet as
        // best effort. Never synthesize session.closed or release a reservation.
        if (saved < log.events.length)
            void api('/runs/' + runId + '/events', { events: log.events.slice(saved, saved + 10) }).catch(
                () => {},
            );
        current?.dispose();
    }
    return {
        state,
        events,
        detail,
        mic,
        micBusy,
        seconds,
        run,
        progress,
        mark,
        end,
        stop,
        retry,
        voice,
        manual,
        hasSummary,
        leave,
    };
}
