<script setup lang="ts">
import { ref, computed, onMounted, onBeforeUnmount, shallowReactive } from 'vue';
import CompareAnswers from './CompareAnswers.vue';
import ReviewPanel from './ReviewPanel.vue';
import { router } from '@inertiajs/vue3';
import {
    Clapperboard,
    LogOut,
    Plus,
    Play,
    Pause,
    Square,
    StepBack,
    StepForward,
    Bookmark,
    Upload,
    FileDown,
    Trash2,
    MonitorPlay,
    Check,
    FlaskConical,
    AudioLines,
} from '@lucide/vue';
import {
    api,
    usd,
    draftFields,
    sourceFrame,
    transcript,
    output,
    input,
    candidate,
    duration,
    names,
    type Clip,
    type Role,
    type Mode,
    type Library,
    type Detail,
    type Entry,
} from '../review/core';
import { readLocal, Player, type LocalFile } from '../review/player';
import { OpenAILiveTransport, capability } from '../review/live';
import { MockTransport } from '../review/transport';
import { useSession } from '../review/session';
const replies: Record<string, string> = { none: '无答复', truncated: '截断', complete: '已答复' };
const statusNames: Record<string, string> = {
    complete: '已完成',
    incomplete: '无效',
    reconciled: '已核账',
    unknown: '待核账',
    rejected: '已拒绝',
    draft: '草稿',
    connected: '未封存',
    playing: '未封存',
    connecting: '协商中',
    cancelling: '建连已取消，待核对',
};
const reasons: Record<string, string> = {
    complete: '已完成',
    pause: '暂停',
    stop: '手动停止',
    stall: '缓冲中断',
    disconnect: '连接中断',
    error: '异常',
    no_video: '无出站视频',
    uncertain: '上游状态不明',
    limit: '已到时限',
    leave: '离开页面',
    timeout: '等待超时',
};
const library = ref<Library>(),
    filmId = ref(0),
    versionId = ref(0),
    round = ref(1),
    mode = ref<Mode>('mock');
const film = computed(() => library.value?.films.find((f) => f.id === filmId.value));
const version = computed(() => film.value?.versions.find((v) => v.id === versionId.value));
const role = computed<Role>(() => library.value?.matrix[round.value]?.[0] ?? 'A');
const template = computed(() => library.value?.matrix[round.value]?.[1]);
const budget = computed(() => library.value?.budget);
const loaded = shallowReactive(new Map<number, LocalFile>()),
    clipId = ref(0);
const clip = computed(() => version.value?.clips.find((c) => c.id === clipId.value));
const file = computed(() => loaded.get(clipId.value));
const ready = computed(() => !!clip.value && (!!file.value || clip.value.synthetic));
const rounds = computed(() => version.value?.clips.flatMap((c) => c.runs).sort((a, b) => b.id - a.id) ?? []);
const history = computed(() => rounds.value.filter((r) => r.round === round.value && r.mode === mode.value));
const sourceVideo = ref<HTMLVideoElement>(),
    sourceFile = ref<LocalFile>();
async function chooseSource(event: Event) {
    const input = event.target as HTMLInputElement,
        f = input.files?.[0];
    input.value = '';
    if (!f) return;
    await safely(async () => {
        const info = await readLocal(f, false);
        if (version.value?.source_us && Math.abs(info.us - version.value.source_us) > 50000) {
            URL.revokeObjectURL(info.url);
            throw Error('与登记原片时长不符');
        }
        if (sourceFile.value) URL.revokeObjectURL(sourceFile.value.url);
        sourceFile.value = info;
    });
}
function reviewSource(from: number, to: number) {
    const v = sourceVideo.value;
    if (!v) return;
    v.currentTime = from / 1e6;
    v.ontimeupdate = () => {
        if (v.currentTime >= to / 1e6) {
            v.pause();
            v.ontimeupdate = null;
        }
    };
    void v.play().catch(() => (error.value = '原片回放失败'));
}
const video = ref<HTMLVideoElement>(),
    canvas = ref<HTMLCanvasElement>(),
    us = ref(0),
    playing = ref(false),
    speed = ref(1);
const length = computed(() => clip.value?.duration_us ?? duration[role.value] * 1e6);
const frame = computed(() => sourceFrame(role.value, us.value, !!clip.value?.mapping, length.value));
const error = ref(''),
    busy = ref(false),
    hash = ref(false),
    mapped = ref(true),
    questions = ref(''),
    accepted = ref(false);
const title = ref(''),
    label = ref('V1'),
    hypotheses = ref(''),
    source = ref<number | null>(null),
    preset = ref(true);
const dialog = ref<HTMLDialogElement>(),
    addingFilm = ref(true),
    markers = ref<number[]>([]);
let player: Player;
const session = useSession(
    () => player,
    (msg) => (error.value = msg),
    refresh,
);
const { state, detail, events, mic, micBusy, seconds } = session;
const locked = computed(() => busy.value || !!state.value);
const entries = computed(() => detail.value?.run.events ?? events.value);
const result = computed(() => detail.value?.run);
async function safely(fn: () => Promise<void>) {
    if (busy.value) return;
    busy.value = true;
    error.value = '';
    try {
        await fn();
    } catch (e) {
        error.value = String(e);
    } finally {
        busy.value = false;
    }
}
async function refresh() {
    library.value = await api<Library>('/library');
    if (!film.value) filmId.value = library.value.films.at(-1)?.id ?? 0;
    if (!version.value) versionId.value = film.value?.versions.at(-1)?.id ?? 0;
}
function clear() {
    detail.value = undefined;
    events.value = [];
    markers.value = [];
    accepted.value = false;
    questions.value = '';
    error.value = '';
}
function load(id: number) {
    clear();
    clipId.value = id;
    player.load(role.value, file.value);
    speed.value = 1;
}
function select(n: number) {
    round.value = n;
    const matches = version.value?.clips.filter((c) => c.role === role.value) ?? [];
    load((matches.findLast((c) => loaded.has(c.id)) ?? matches.at(-1))?.id ?? 0);
}
function changeFilm(id: number) {
    dropSource();
    filmId.value = id;
    versionId.value = film.value?.versions.at(-1)?.id ?? 0;
    select(1);
}
function newProject(add: boolean) {
    addingFilm.value = add;
    label.value = 'V' + (add ? 1 : (film.value?.versions.length ?? 0) + 1);
    title.value = '';
    hypotheses.value = '';
    source.value = null;
    preset.value = true;
    dialog.value?.showModal();
}
async function create(demo = false) {
    if (addingFilm.value || demo) {
        const f = await api<{ id: number }>('/films', { title: demo ? '无标题演练' : title.value });
        filmId.value = f.id;
    }
    const v = await api<{ id: number }>('/films/' + filmId.value + '/versions', {
        label: demo ? 'V1' : label.value,
        source_us: !demo && source.value ? Math.round(source.value * 1e6) : null,
        fps_num: demo || preset.value ? 48 : null,
        fps_den: demo || preset.value ? 1 : null,
        hypotheses: demo ? null : hypotheses.value,
    });
    dropSource();
    versionId.value = v.id;
    await refresh();
    dialog.value?.close();
    select(1);
}
async function remove() {
    if (!confirm('永久删除这部作品、全部版本及复核记录？已用预算仍然保留。')) return;
    await api('/films/' + filmId.value, {}, 'DELETE');
    for (const v of film.value!.versions) for (const c of v.clips) revoke(c.id);
    dropSource();
    await refresh();
    select(1);
}
function revoke(id: number) {
    const f = loaded.get(id);
    if (f) URL.revokeObjectURL(f.url);
    loaded.delete(id);
}
async function attach(r: Role, local?: LocalFile) {
    const mapping =
        r !== 'D' &&
        (!local || mapped.value) &&
        version.value?.fps_num === 48 &&
        (!version.value.source_us || version.value.source_us >= 31000000)
            ? 'preset48'
            : null;
    const expected = duration[r] * 1e6;
    if (local && mapping && Math.abs(local.us - expected) > 50000)
        throw Error('与预设时长不符，请核对素材或取消映射');
    const meta = {
        role: r,
        synthetic: !local,
        mapping,
        digest: local?.digest ?? null,
        duration_us: local?.us ?? expected,
    };
    const c = await api<Clip>('/versions/' + versionId.value + '/clips', meta);
    if (local) {
        revoke(c.id);
        loaded.set(c.id, local);
    }
    return c.id;
}
async function demo() {
    if (!version.value) await create(true);
    for (const r of ['A', 'B', 'C'] as Role[]) await attach(r);
    await refresh();
    mode.value = 'mock';
    for (const c of version.value!.clips) if (!c.synthetic) revoke(c.id);
    round.value = 1;
    load(version.value!.clips.find((c) => c.role === 'A' && c.synthetic)!.id);
}
async function diagnostic() {
    if (!version.value) await create(true);
    const id = await attach('D');
    await refresh();
    round.value = 0;
    load(id);
}
async function pick(ev: Event, replace: boolean) {
    const el = ev.target as HTMLInputElement,
        f = el.files?.[0];
    el.value = '';
    if (!f) return;
    await safely(async () => {
        const local = await readLocal(f, hash.value || (!replace && !!clip.value?.digest));
        try {
            if (!replace && clip.value && !clip.value.synthetic) {
                if (local.us !== length.value || (clip.value.digest && local.digest !== clip.value.digest))
                    throw Error('时长或摘要不符，请重新选择原素材');
                revoke(clipId.value);
                loaded.set(clipId.value, local);
                player.load(role.value, local);
            } else {
                const old = clipId.value;
                const id = await attach(role.value, local);
                await refresh();
                load(id);
                if (old !== id) revoke(old);
            }
        } catch (e) {
            URL.revokeObjectURL(local.url);
            throw e;
        }
    });
}
function seek(at: number) {
    if (!locked.value && ready.value) player.seek(at / 1e6);
}
function toggle() {
    if (!locked.value && ready.value) {
        if (playing.value) player.stop();
        else player.play(speed.value).catch((e) => (error.value = String(e)));
    }
}
function mark() {
    if (!ready.value || us.value >= length.value) return;
    if (state.value === '播放中') session.mark(us.value);
    if (!locked.value || state.value === '播放中') markers.value.push(us.value);
}
function key(e: KeyboardEvent) {
    if (
        e.target instanceof Element &&
        e.target.closest('input,textarea,select,[contenteditable],dialog,video[controls]')
    )
        return;
    if (e.code === 'Space' && e.target instanceof HTMLButtonElement && e.target.matches(':focus-visible'))
        return;
    if (e.ctrlKey || e.metaKey || e.altKey) return;
    if (e.code === 'Space') {
        e.preventDefault();
        toggle();
    }
    if (e.code === 'KeyM') mark();
    if (e.code === 'ArrowLeft') seek(us.value - 100000);
    if (e.code === 'ArrowRight') seek(us.value + 100000);
}
async function openRun(id: number) {
    const d = await api<Detail>('/runs/' + id);
    load(d.run.clip_id);
    detail.value = d;
    markers.value = d.run.events.filter((e) => e.type === 'marker').map((e) => e.media_us!);
}
async function recover(id: number) {
    await api('/runs/' + id + '/finish', { reason: 'leave' });
    await refresh();
    await openRun(id);
}
let cancelled = false;
function stopRun(reason = 'stop') {
    if (state.value === '准备中') cancelled = true;
    else void session.stop(reason);
}
async function start() {
    if (!ready.value || state.value) return;
    const live = mode.value === 'live';
    if (live) {
        const missing = capability();
        if (missing) throw Error(missing);
        if (!budget.value?.enabled || budget.value.pending || (clip.value?.synthetic && round.value !== 0))
            throw Error('请使用本地素材或色块诊断，并先处理未结会话');
        if (
            !confirm(
                '仅授权本轮付费审片。视频画面和本轮指令将发往 OpenAI，预计预留 ' +
                    usd(budget.value.estimate) +
                    '，实际可能更高。确认继续？',
            )
        )
            return;
    }
    const r = round.value;
    sourceVideo.value?.pause();
    player.stop();
    player.seek(0);
    speed.value = 1;
    const w = file.value?.width ?? 960,
        h = file.value?.height ?? 540,
        scale = Math.min(1, 1280 / w, 720 / h);
    const width = Math.max(2, Math.floor((w * scale) / 2) * 2),
        height = Math.max(2, Math.floor((h * scale) / 2) * 2);
    cancelled = false;
    state.value = '准备中';
    let draft: { id: number; limit_seconds: number };
    try {
        draft = await api<typeof draft>('/clips/' + clipId.value + '/runs', {
            ...draftFields(r, mode.value, questions.value, accepted.value),
            width,
            height,
            driver: player.driver,
        });
        if (cancelled || document.hidden) {
            await api('/runs/' + draft.id + '/finish', { reason: 'leave' });
            await refresh();
            return;
        }
    } finally {
        state.value = '';
    }
    clear();
    await session.run(draft.id, length.value, live ? draft.limit_seconds : 0, (emit, fail) =>
        live
            ? new OpenAILiveTransport(
                  draft.id,
                  player.source,
                  width,
                  height,
                  budget.value!.estimate,
                  emit,
                  fail,
              )
            : new MockTransport(draft.id, r, emit, length.value),
    );
}
function jump(e: Entry) {
    const at = candidate(entries.value, e);
    if (at !== null) seek(at);
}
function dropSource() {
    if (sourceFile.value) URL.revokeObjectURL(sourceFile.value.url);
    sourceFile.value = undefined;
}
function leave() {
    cancelled = true;
    dropSource();
    session.leave();
    player?.stop();
    for (const id of loaded.keys()) revoke(id);
}
function visibility() {
    if (document.hidden && state.value) stopRun('leave');
}
onMounted(() => {
    player = new Player(
        video.value!,
        canvas.value!,
        (at, p) => {
            us.value = at;
            playing.value = p;
            if (p) session.progress(at);
        },
        () => session.end(),
        (why) => {
            if (state.value === '播放中') void session.stop(why);
        },
    );
    window.addEventListener('keydown', key);
    window.addEventListener('pagehide', leave);
    document.addEventListener('visibilitychange', visibility);
    void safely(async () => {
        await refresh();
        select(1);
    });
});
onBeforeUnmount(() => {
    leave();
    window.removeEventListener('keydown', key);
    window.removeEventListener('pagehide', leave);
    document.removeEventListener('visibilitychange', visibility);
});
</script>
<template>
    <header>
        <div class="row brand"><Clapperboard class="accent" :size="26" /><strong>审片工作台</strong></div>
        <div class="row">
            <select
                aria-label="作品"
                :disabled="locked"
                :value="filmId"
                @change="changeFilm(+($event.target as HTMLSelectElement).value)"
            >
                <option v-if="!film" value="0">尚无作品</option>
                <option v-for="f in library?.films" :value="f.id">{{ f.title }}</option>
            </select>

            <select
                aria-label="版本"
                :disabled="locked"
                v-model="versionId"
                @change="
                    dropSource();
                    select(1);
                "
            >
                <option v-for="v in film?.versions" :value="v.id">{{ v.label }}</option>
            </select>
            <button title="增加版本" :disabled="!film || locked" @click="newProject(false)"><Plus /></button>
        </div>
        <strong v-if="state" role="status">{{ state }} · {{ seconds }} s</strong
        ><span class="tag" :class="{ live: mode === 'live' }"
            >{{ mode === 'mock' ? 'MOCK 演练' : 'LIVE 付费' }} ·
            {{ round ? '第 ' + round + ' 轮' : '诊断' }}
            {{ clip && !clip.synthetic && !clip.mapping ? ' · 自定义素材' : '' }}</span
        >
        <span class="muted" v-if="budget"
            >已用 {{ usd(budget.spent) }} / {{ usd(budget.budget) }} · 预留
            {{
                usd(mode === 'live' && state ? Math.max(budget.reserved, budget.estimate) : budget.reserved)
            }}</span
        >
        <button class="stop" @click="stopRun()" :disabled="!state || state === '收尾中'">
            <Square />停止
        </button>
        <button title="退出" :disabled="locked" @click="router.post('/logout')"><LogOut /></button>
    </header>
    <main class="studio">
        <div v-if="error" role="alert">
            {{ error }} <button v-if="state === '保存失败'" @click="session.retry()">重试保存</button>
        </div>
        <p v-if="budget?.pending && !state" class="warn">
            会话 #{{ budget.pending }} 待核对，预留未释放。请在平台核对后使用 review:reconcile。
        </p>
        <section class="toolbar row">
            <button class="primary" :disabled="locked" @click="newProject(true)"><Plus />新建作品</button>
            <button :disabled="locked" @click="safely(demo)"><FlaskConical />载入合成演练</button>
            <button :disabled="locked" @click="safely(diagnostic)"><MonitorPlay />色块诊断</button>
            <span class="grow"></span>
            <template v-if="version && !locked">
                <a v-for="fmt in ['html', 'md']" :href="'/versions/' + versionId + '/report?format=' + fmt"
                    ><FileDown />{{ fmt.toUpperCase() }}</a
                >
                <button title="删除作品" @click="safely(remove)"><Trash2 /></button>
            </template>
        </section>
        <div class="workspace">
            <section class="panel player">
                <div class="row pad">
                    <strong>{{ role }} · {{ names[role] }}</strong
                    ><small
                        >{{
                            file
                                ? file.width + ' × ' + file.height
                                : clip?.synthetic
                                  ? '合成画面'
                                  : '本地预览'
                        }}
                        · 静音</small
                    >
                    <span class="grow" />
                    <template v-if="version && round && !locked">
                        <label v-if="clip && !clip.synthetic && !file" class="button"
                            >重新校对<input
                                class="file"
                                type="file"
                                accept="video/*"
                                @change="pick($event, false)"
                        /></label>
                        <label class="button"
                            ><Upload />{{ file ? '更换素材' : '选择素材'
                            }}<input class="file" type="file" accept="video/*" @change="pick($event, true)"
                        /></label>
                    </template>
                </div>
                <div class="screen">
                    <video ref="video" muted playsinline disablepictureinpicture v-show="file"></video>
                    <canvas ref="canvas" width="960" height="540" v-show="!file"></canvas>
                    <div v-if="!ready" class="empty stack">
                        <Clapperboard :size="40" />
                        <h2>{{ clip ? '请重新选择本机素材' : '从一段画面开始' }}</h2>
                        <span>{{
                            clip ? '刷新后需校对时长与已存摘要。' : '新建作品选择视频，或用合成画面试跑六轮。'
                        }}</span>
                        <button v-if="!clip" :disabled="locked" class="primary" @click="safely(demo)">
                            开始合成演练
                        </button>
                    </div>
                    <b v-if="ready && mode === 'mock'">MOCK</b>
                </div>
                <div class="pad stack">
                    <div class="row timing">
                        <strong>{{ (us / 1e6).toFixed(4) }} s</strong
                        ><small>/ {{ (length / 1e6).toFixed(3) }} s</small><span class="grow" /><small
                            v-if="frame !== null"
                            >源帧 {{ frame }} · {{ (frame / 48).toFixed(4) }} s</small
                        ><small>近似定位</small>
                    </div>
                    <input
                        type="range"
                        aria-label="素材时间"
                        :value="us"
                        min="0"
                        :max="length"
                        step="1"
                        :disabled="locked || !ready"
                        @input="seek(+($event.target as HTMLInputElement).value)"
                    />
                    <div class="row">
                        <button :disabled="locked || !ready" title="退 0.1 秒" @click="seek(us - 100000)">
                            <StepBack />
                        </button>
                        <button
                            class="primary"
                            :disabled="locked || !ready"
                            @click="toggle"
                            title="空格播放或暂停"
                        >
                            <Pause v-if="playing" /><Play v-else />
                        </button>
                        <button :disabled="locked || !ready" title="进 0.1 秒" @click="seek(us + 100000)">
                            <StepForward />
                        </button>
                        <select aria-label="播放速度" :disabled="locked || playing" v-model="speed">
                            <option v-for="s in [0.25, 0.5, 1, 1.5, 2]" :value="s">{{ s }}×</option>
                        </select>
                        <button :disabled="!ready || (locked && state !== '播放中')" @click="mark">
                            <Bookmark />标记 M
                        </button>
                        <span class="grow"></span
                        ><small>{{
                            file && player?.driver === 'timer' ? '定时采样降级' : '空格播放 · ← → 微调'
                        }}</small>
                    </div>
                    <div class="row" v-if="markers.length">
                        <button v-for="at in markers" @click="seek(at)" :disabled="locked">
                            {{ (at / 1e6).toFixed(3) }} s
                        </button>
                    </div>
                    <div class="row" v-if="version && !locked && round">
                        <label class="check"
                            ><input type="checkbox" v-model="mapped" :disabled="version.fps_num !== 48" />套用
                            48 fps 预设</label
                        >
                        <label class="check"><input type="checkbox" v-model="hash" />本地 SHA-256 校验</label>
                        <small>仅保存元数据，刷新后重选。</small>
                    </div>
                </div>
                <div class="pad stack review" v-if="result?.sealed_at">
                    <div class="row">
                        <strong>原片回查</strong><small>只在本机播放 · 近似定位</small>
                        <label class="button"
                            >选择原片<input class="file" type="file" accept="video/*" @change="chooseSource"
                        /></label>
                    </div>
                    <video
                        v-if="sourceFile"
                        class="original"
                        :src="sourceFile.url"
                        ref="sourceVideo"
                        controls
                        muted
                        playsinline
                    ></video>
                    <div v-if="sourceFile" class="row">
                        <template v-for="f in result.findings">
                            <button
                                v-if="f.source_in_us !== null && f.source_out_us !== null"
                                @click="reviewSource(f.source_in_us, f.source_out_us)"
                            >
                                回放 #{{ f.id }} · {{ f.source_in_us / 1e6 }}–{{ f.source_out_us / 1e6 }} s
                            </button>
                        </template>
                    </div>
                </div>
            </section>
            <aside class="panel pad stack">
                <div class="row">
                    <h2>
                        {{ template }} ·
                        {{
                            [
                                '媒体通路',
                                '独立审片',
                                '独立审片',
                                '独立审片',
                                '上肢专项',
                                '实时提醒',
                                '假设验证',
                            ][round]
                        }}
                    </h2>
                    <span class="grow" />
                    <select aria-label="模式" v-model="mode" :disabled="locked" @change="clear">
                        <option value="mock">MOCK</option>
                        <option value="live" :disabled="!budget?.enabled">
                            Live {{ budget?.enabled ? '' : '已关闭' }}
                        </option>
                    </select>
                </div>
                <template v-if="!state">
                    <template v-if="round === 6">
                        <label
                            >本轮待核实假设<textarea
                                v-model="questions"
                                maxlength="2000"
                                placeholder="逐项写下假设，仅本轮注入"
                            ></textarea>
                        </label>
                        <label class="check"
                            ><input v-model="accepted" type="checkbox" />确认仅向 P4 提供上述假设</label
                        >
                    </template>
                    <p v-if="mode === 'live'" class="warn">
                        {{ capability() }} 视频将离开本机。限时 {{ budget?.limit }} 秒，预计预留
                        {{ usd(budget?.estimate ?? 0) }}，平台账单为准。
                    </p>
                    <button
                        :class="mode === 'live' ? 'stop' : 'primary'"
                        :disabled="locked || !ready || (round === 6 && (!questions.trim() || !accepted))"
                        @click="safely(start)"
                    >
                        <Play />{{ mode === 'live' ? '开始付费审片' : '开始本轮演练' }}
                    </button>
                    <small
                        >{{
                            mode === 'mock'
                                ? '本机模拟 · 不计费 · 不纳入真实样本'
                                : '仅发送画面 · 每轮独立授权'
                        }}
                        · 全程 1×</small
                    >
                    <select
                        v-if="history.length"
                        aria-label="本轮历史"
                        :value="result?.id ?? 0"
                        @change="safely(() => openRun(+($event.target as HTMLSelectElement).value))"
                    >
                        <option disabled value="0">本轮历史记录</option>
                        <option v-for="r in history" :value="r.id">
                            #{{ r.id }} · {{ !r.sealed_at ? '未封存' : r.valid ? '完成' : '无效' }}
                        </option>
                    </select>
                    <button v-if="result && !result.sealed_at" @click="safely(() => recover(result!.id))">
                        标为中断并封存
                    </button>
                </template>
                <div class="row" aria-live="polite">
                    <AudioLines class="accent" /><strong>{{
                        state || (result?.sealed_at ? '首答已封存' : '本轮转写')
                    }}</strong
                    ><small v-if="state">{{ seconds }} s 累计</small>
                </div>
                <template v-if="state === '等待评语'">
                    <small
                        >{{
                            entries.some((e) => e.type === 'session.instructions.appended')
                                ? '片尾指令已确认'
                                : '片尾指令待确认'
                        }}
                        · 播放结束，请现在按本轮要求给出评审，最后说评审完毕。</small
                    >
                    <button v-if="mode === 'live'" :disabled="micBusy" @click="session.voice(!mic)">
                        {{ mic ? '关闭麦克风' : '无答复，授权麦克风说出口令' }}
                    </button>
                    <button :disabled="!session.hasSummary()" @click="session.manual">
                        人工确认答复结束
                    </button>
                </template>
                <div v-if="entries.some((e) => e.type === output)" class="transcript">
                    <button
                        v-for="e in entries.filter((e) => e.type === output)"
                        :key="e.seq"
                        @click="jump(e)"
                        :title="candidate(entries, e) === null ? '无候选时间' : '跳到附近的播放锚点'"
                    >
                        <small v-if="result && result.answer_through != null && e.seq > result.answer_through"
                            >收尾补充 · 不计首答</small
                        >
                        {{ e.delta }}
                    </button>
                </div>
                <p v-else class="placeholder">
                    {{
                        state
                            ? '等待模型转写…'
                            : '开始后在此记录原话。发言时间只用于查找线索，片尾总结不自动绑定源帧。'
                    }}
                </p>
                <small v-if="transcript(entries, input)">输入转写 · {{ transcript(entries, input) }}</small>
                <template v-if="result?.sealed_at">
                    <strong :class="result.valid ? 'accent' : 'warn'"
                        >{{ result.valid ? '有效' : '技术无效' }} ·
                        {{ reasons[result.reason] ?? result.reason }} {{ result.early ? '提前开口' : '' }}
                        {{ result.intervened ? '有人为干预' : '' }}</strong
                    >
                    <small
                        >画面{{ result.media_valid ? '通路有效' : '未验证' }} · {{ replies[result.reply] }} ·
                        {{ result.ack ? '指令已确认' : '指令未确认' }} ·
                        {{
                            result.mode === 'mock'
                                ? 'MOCK 不计费'
                                : (result.settled && result.billed_micro !== null
                                      ? '已人工核账 ' + usd(result.billed_micro)
                                      : '结算未确认') +
                                  ' · 估计 ' +
                                  usd(result.cost_micro)
                        }}</small
                    >
                    <label v-if="result.mode === 'live'"
                        >模型描述与画面是否相符（人工核实）
                        <select
                            :value="result.observation ?? ''"
                            @change="
                                safely(async () => {
                                    await api('/runs/' + result!.id + '/observation', {
                                        observation: ($event.target as HTMLSelectElement).value,
                                    });
                                    await openRun(result!.id);
                                })
                            "
                        >
                            <option disabled value="">待核实</option>
                            <option value="matched">相符</option>
                            <option value="missed">未观察到</option>
                            <option value="uncertain">无法判断</option>
                        </select></label
                    >
                    <small v-if="result.mode === 'live'"
                        >出站增长{{ entries.some((e) => e.type === 'sent') ? '已确认' : '未确认' }} · 关闭原因
                        {{ result.close_reason || '未知' }} · {{ result.seconds }} 秒</small
                    >
                    <p v-if="detail?.hypotheses">预登记假设 · {{ detail.hypotheses }}</p>
                    <p v-if="detail?.questions">P4 · {{ detail.questions }}</p>
                    <ReviewPanel
                        v-if="clip"
                        :key="result.id"
                        :clip="clip"
                        :run="result"
                        :us="us"
                        @seek="seek"
                        @saved="result!.findings = $event"
                    />
                </template>
            </aside>
        </div>
        <div class="row section-title">
            <h2>六轮实验</h2>
            <small>每轮独立 · {{ mode.toUpperCase() }}</small>
        </div>
        <section class="rounds">
            <button v-for="n in 6" :disabled="locked" :aria-pressed="round === n" @click="select(n)">
                <div class="row">
                    <strong>0{{ n }}</strong
                    ><span class="grow" /><small>{{ library?.matrix[n][1] }}</small>
                </div>
                <span>{{ library?.matrix[n][0] }} · {{ names[library?.matrix[n][0] ?? 'A'] }}</span>
                <small
                    ><Check v-if="rounds.find((r) => r.round === n && r.mode === mode)?.valid" />{{
                        round === n && state
                            ? state
                            : (statusNames[
                                  rounds.find((r) => r.round === n && r.mode === mode)?.status ?? ''
                              ] ?? '待审片')
                    }}</small
                >
            </button>
        </section>
        <CompareAnswers v-if="result?.sealed_at && !locked" :key="result.id" :rounds="rounds" :mode="mode" />
    </main>
    <dialog ref="dialog">
        <form class="stack" @submit.prevent="safely(() => create())">
            <h2>{{ addingFilm ? '新建作品' : '新增版本' }}</h2>
            <label v-if="addingFilm"
                >作品名<input required v-model="title" maxlength="100" placeholder="不要输入文件名或路径"
            /></label>
            <label>版本<input required v-model="label" maxlength="100" /></label>
            <label
                >原片时长（秒，可选）<input type="number" min="0.000001" step="0.000001" v-model="source"
            /></label>
            <label class="check"><input type="checkbox" v-model="preset" />原片为 48 fps，使用预设映射</label>
            <label
                >预登记假设（可选，仅自己可见）<textarea v-model="hypotheses" maxlength="2000"></textarea>
            </label>
            <span v-if="error" role="alert">{{ error }}</span>
            <div class="row">
                <button type="button" @click="dialog?.close()">取消</button
                ><button class="primary" :disabled="busy">保存版本</button>
            </div>
        </form>
    </dialog>
</template>
