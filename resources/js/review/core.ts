export type Role = 'A' | 'B' | 'C' | 'D';
export type Mode = 'live' | 'mock';
export const duration = { A: 12, B: 48, C: 24, D: 6 };
export const names = { A: '原速', B: '已慢放四倍', C: '逐张定格', D: '色块诊断' };
export const frames = [984, 1026, 1080, 1128, 1137, 1152, 1224, 1272, 1320, 1344, 1374, 1416];

export function sourceFrame(
    role: Role,
    us: number,
    mapped: boolean,
    actualUs = duration[role] * 1e6,
): number | null {
    if (
        !mapped ||
        !Number.isSafeInteger(us) ||
        us < 0 ||
        us >= actualUs ||
        us >= duration[role] * 1e6 ||
        role === 'D'
    )
        return null;
    return role === 'C'
        ? frames[Math.floor(us / 2e6)]
        : 912 + Math.floor((us * 48) / (role === 'B' ? 4e6 : 1e6));
}
export const usd = (micro: number) => '$' + (micro / 1e6).toFixed(4);
export function estimate(
    total: number,
    videoMs: number,
    paused: number,
    rates = { video: 70000, audio: 50000, standby: 20000 },
) {
    const idle = Math.min(total, paused) * 1000,
        active = total * 1000 - idle,
        video = Math.min(active, videoMs);
    return Math.round((rates.video * video + rates.audio * (active - video) + rates.standby * idle) / 60000);
}
export interface Entry {
    type: string;
    event_id: string;
    seq: number;
    clock_us: number;
    media_us?: number | null;
    delta?: string;
    start_ms?: number;
    end_ms?: number;
    seconds?: number;
    paused_seconds?: number;
    reason?: string;
}
export type Signal = Omit<Entry, 'seq' | 'clock_us' | 'event_id'> & { event_id?: string };
export const output = 'session.output_transcript.delta';
export const input = 'session.input_transcript.delta';
export const transcript = (entries: Entry[], type = output) =>
    entries
        .filter((e) => e.type === type)
        .map((e) => e.delta)
        .join('');
export function candidate(events: Entry[], event: Entry) {
    if (event.media_us != null) return event.media_us;
    // Receipt time is only a nearby playback anchor. No extrapolation after the boundary.
    const before = events.filter((e) => e.seq < event.seq);
    if (before.some((e) => e.type === 'ended')) return null;
    return before.findLast((e) => e.type === 'progress' || e.type === 'first')?.media_us ?? null;
}
// The browser never supplies a prompt. P1–P3 have no field carrying an
// author's text, even after switching back from the sixth round.
export function draftFields(round: number, mode: Mode, questions: string, confirmed: boolean) {
    return { round, mode, ...(round === 6 ? { hypotheses: questions, confirmed } : {}) };
}
export interface Stub {
    id: number;
    clip_id: number;
    comparison?: string | null;
    round: number;
    mode: Mode;
    status: string;
    sealed_at: string | null;
    valid: boolean;
}
export interface Clip {
    id: number;
    role: Role;
    duration_us: number;
    mapping: string | null;
    digest: string | null;
    synthetic: boolean;
    runs: Stub[];
}
export interface Version {
    id: number;
    label: string;
    source_us: number | null;
    fps_num: number | null;
    fps_den: number | null;
    clips: Clip[];
}
export interface Film {
    id: number;
    title: string;
    versions: Version[];
}
export interface Budget {
    enabled: boolean;
    spent: number;
    budget: number;
    reserved: number;
    estimate: number;
    limit: number;
    pending: number | null;
}
export interface Library {
    films: Film[];
    budget: Budget;
    matrix: [Role, string][];
}
export interface Finding {
    id?: number;
    event_id: string | null;
    question: string;
    quote: string | null;
    media_us: number | null;
    source_in_us: number | null;
    source_out_us: number | null;
    score: string;
    verdict: string | null;
    kind: string;
    severity: string;
    evidence: string;
    notes: string;
    paired_id: number | null;
    shot: string;
}
export interface Run extends Stub {
    events: Entry[];
    findings: Finding[];
    first_answer: string;
    answer_through: number | null;
    early: boolean;
    ack: boolean;
    intervened: boolean;
    reply: string;
    media_valid: boolean;
    settled: boolean;
    seconds: number;
    cost_micro: number;
    billed_micro: number | null;
    reason: string;
    close_reason: string;
    observation: string | null;
    prompt_hash: string;
}
export interface Detail {
    run: Run;
    hypotheses: string | null;
    questions: string | null;
}
export function csrf() {
    return document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')!.content;
}
export async function api<T = void>(url: string, data?: object, method = data ? 'POST' : 'GET'): Promise<T> {
    const response = await fetch(url, {
        method,
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf() },
        body: data ? JSON.stringify(data) : undefined,
        cache: 'no-store',
        keepalive: url.endsWith('/events') || url.endsWith('/finish'),
        signal: AbortSignal.timeout(25000),
    });
    const result = await response.json().catch(() => null);
    if (!response.ok)
        throw new Error(
            response.status === 419 ? '登录已过期，请刷新' : result?.message || '操作失败，请核对本地状态',
        );
    return result as T;
}
export class Journal {
    events: Entry[] = [];
    private seen = new Set<string>();
    private start = performance.now();
    seconds = 0;
    push(signal: Signal) {
        const event_id = signal.event_id ?? crypto.randomUUID();
        if (this.seen.has(event_id)) return false;
        this.seen.add(event_id);
        this.seconds = Math.max(this.seconds, signal.seconds ?? 0);
        this.events.push({
            ...signal,
            event_id,
            seq: this.events.length + 1,
            clock_us: Math.round((performance.now() - this.start) * 1000),
        });
        return true;
    }
}
