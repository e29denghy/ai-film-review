import { api, output, type Signal } from './core';
export interface ReviewTransport {
    open(): Promise<void>;
    progress(us: number): void;
    end(): Promise<void>;
    close(): Promise<void>;
    dispose(): void;
    voice?(on: boolean): Promise<boolean>;
}
export type Listener = (s: Signal) => void;
export class MockTransport implements ReviewTransport {
    private reminded = false;
    constructor(
        private id: number,
        private round: number,
        private emit: Listener,
        private durationUs: number,
    ) {}
    async open() {
        await api('/runs/' + this.id + '/start', {});
        this.emit({ type: 'session.started' });
    }
    progress(us: number) {
        const reminderUs = Math.min(18750000, Math.floor(this.durationUs / 2));
        if (this.round === 5 && us >= reminderUs && !this.reminded) {
            this.reminded = true;
            this.emit({
                type: output,
                delta: '【MOCK 实时】请复核这一段运动。',
                start_ms: Math.floor(us / 1000),
                end_ms: Math.floor(Math.min(us + 1000000, this.durationUs) / 1000),
            });
        }
    }
    async end() {
        this.emit({ type: 'session.instructions.appended' });
        const summary = [
            '诊断演练，不代表模型看见了画面。',
            '独立观察示例，请回放核实动作衔接。',
            '独立观察示例，请回放核实动作衔接。',
            '独立观察示例，请回放核实动作衔接。',
            '上肢专项示例，手部细节暂无法判断。',
            '片后汇总示例，请与实时提醒分开复核。',
            '假设复核示例，无法判断，请补充证据。',
        ][this.round];
        const start = Math.round(this.durationUs / 1000);
        ['【MOCK】' + summary, ' 评审完毕。'].forEach((delta, i) =>
            this.emit({ type: output, delta, start_ms: start + i * 500, end_ms: start + (i + 1) * 500 }),
        );
    }
    async close() {
        this.emit({ type: 'session.closed', seconds: 0, reason: 'close_requested' });
    }
    dispose() {}
}
