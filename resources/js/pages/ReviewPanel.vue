<script setup lang="ts">
import { ref, computed, onMounted } from 'vue';
import ShotPair from './ShotPair.vue';
import { api, candidate, output, sourceFrame, type Finding, type Run, type Clip } from '../review/core';
const props = defineProps<{ run: Run; clip: Clip; us: number }>();
const emit = defineEmits<{ seek: [us: number]; saved: [items: Finding[]] }>();
type Pair = Finding & { version: string; valid: boolean; clip_id: number };
const pairs = ref<Pair[]>([]);
const error = ref(''),
    saving = ref(false);
const draft = (): Finding => ({
    event_id: null,
    quote: null,
    question: '',
    media_us: null,
    source_in_us: null,
    source_out_us: null,
    score: '证据不足',
    kind: '假设',
    severity: '中',
    verdict: null,
    evidence: '',
    notes: '',
    paired_id: null,
    shot: '',
});
const form = ref<Finding>(draft());
const lines = computed(() =>
    props.run.events.filter(
        (e) => e.type === output && (props.run.answer_through == null || e.seq <= props.run.answer_through),
    ),
);
const selected = computed(() => pairs.value.find((f) => f.id === form.value.paired_id));
const frame = computed(() =>
    form.value.media_us === null
        ? null
        : sourceFrame(props.clip.role, form.value.media_us, !!props.clip.mapping, props.clip.duration_us),
);
function seconds(us: number | null) {
    return us == null ? '' : us / 1e6;
}
function time(e: Event) {
    const text = (e.target as HTMLInputElement).value;
    return text === '' ? null : Math.round(+text * 1e6);
}
function cite() {
    const e = lines.value.find((e) => e.event_id === form.value.event_id);
    form.value.media_us = e ? candidate(props.run.events, e) : null;
    if (form.value.media_us !== null) emit('seek', form.value.media_us);
}
function edit(f: Finding) {
    const next = draft();
    for (const key of Object.keys(next) as (keyof Finding)[]) Object.assign(next, { [key]: f[key] });
    form.value = { ...next, id: f.id };
    if (f.media_us !== null) emit('seek', f.media_us);
}
async function save() {
    saving.value = true;
    error.value = '';
    try {
        const { id, quote, ...data } = form.value;
        const item = await api<Finding>(
            id ? '/findings/' + id : '/runs/' + props.run.id + '/findings',
            data,
            id ? 'PATCH' : 'POST',
        );
        emit(
            'saved',
            id ? props.run.findings.map((f) => (f.id === id ? item : f)) : [...props.run.findings, item],
        );
        edit(item);
    } catch (e) {
        error.value = String(e);
    } finally {
        saving.value = false;
    }
}
onMounted(async () => {
    try {
        pairs.value = await api<Pair[]>('/runs/' + props.run.id + '/pairs');
    } catch (e) {
        error.value = String(e);
    }
});
</script>
<template>
    <section class="stack review">
        <div class="row">
            <h2>人工复核</h2>
            <small>共 {{ run.findings.length }} 条</small><span class="grow" /><button
                @click="form = draft()"
            >
                新增
            </button>
        </div>
        <p v-if="!run.valid" class="warn">技术无效，仅作留档，不计为漏检。</p>
        <button v-for="f in run.findings" class="finding" @click="edit(f)">
            #{{ f.id }} · {{ f.kind }} · {{ f.score }} / {{ f.verdict || '待复核' }} {{ f.shot }}
        </button>
        <form class="stack" @submit.prevent="save">
            <label
                >首答原话{{ run.round === 5 ? '与片中提醒' : '' }} · 会话时间
                <select v-model="form.event_id" @change="cite">
                    <option :value="null">无引用</option>
                    <option v-for="e in lines" :value="e.event_id">
                        {{ e.start_ms }}–{{ e.end_ms }} ms · {{ e.delta }}
                    </option>
                </select></label
            >
            <label
                >待核实问题<input v-model="form.question" placeholder="人物、动作或假设" maxlength="2000"
            /></label>
            <div class="fields">
                <label
                    >分类<select v-model="form.kind">
                        <option>假设</option>
                        <option>额外发现</option>
                        <option>误报</option>
                    </select></label
                >
                <label
                    >首答判断<select v-model="form.score">
                        <option>主动指出</option>
                        <option>相关描述</option>
                        <option>未提及</option>
                        <option>证据不足</option>
                    </select></label
                >
            </div>
            <div class="row">
                <label class="grow"
                    >素材候选（秒）<input
                        type="number"
                        :value="seconds(form.media_us)"
                        step="0.000001"
                        min="0"
                        :max="(clip.duration_us - 1) / 1e6"
                        @input="form.media_us = time($event)"
                /></label>
                <button type="button" :disabled="us >= clip.duration_us" @click="form.media_us = us">
                    取当前点
                </button>
                <button
                    type="button"
                    :disabled="form.media_us === null"
                    @click="emit('seek', form.media_us!)"
                >
                    定位
                </button>
            </div>
            <small
                >{{
                    frame !== null
                        ? '候选源帧 ' + frame + ' · ' + (frame / 48).toFixed(6) + ' 秒'
                        : '未确定源帧'
                }}。请人工核实原片范围。</small
            >
            <div class="fields">
                <label
                    >原片入点（秒）<input
                        type="number"
                        :value="seconds(form.source_in_us)"
                        min="0"
                        step="0.000001"
                        @input="form.source_in_us = time($event)"
                /></label>
                <label
                    >原片出点（秒）<input
                        type="number"
                        :value="seconds(form.source_out_us)"
                        min="0"
                        step="0.000001"
                        @input="form.source_out_us = time($event)"
                /></label>
                <label
                    >复核意见<select v-model="form.verdict">
                        <option :value="null">待复核</option>
                        <option>确认需改</option>
                        <option>保留风格</option>
                        <option>无法判断</option>
                    </select></label
                >
                <label
                    >影响程度<select v-model="form.severity">
                        <option>低</option>
                        <option>中</option>
                        <option>高</option>
                    </select></label
                >
            </div>
            <label>画面证据<textarea v-model="form.evidence" maxlength="3000"></textarea></label>
            <label>备注与修改建议<textarea v-model="form.notes" maxlength="3000"></textarea></label>
            <label
                >按镜头手动配对 · 同轮其他版本
                <select v-model="form.paired_id">
                    <option :value="null">暂不配对</option>
                    <option v-for="p in pairs" :value="p.id">
                        {{ p.version }} #{{ p.id }} · {{ p.question || p.evidence || p.score }}
                    </option>
                </select></label
            >
            <template v-if="selected">
                <label>配对镜头与动作<input v-model="form.shot" required maxlength="150" /></label>
                <div class="comparison fields">
                    <div v-for="item in [selected, form]">
                        <strong>{{ 'version' in item ? item.version : '当前版本' }}</strong>
                        <small v-if="'valid' in item && !item.valid">技术无效</small>
                        <p>{{ item.quote || item.question }}</p>
                        <small>素材 {{ item.media_us == null ? '—' : seconds(item.media_us) }} s</small>
                        <p>原片 {{ seconds(item.source_in_us) }}–{{ seconds(item.source_out_us) }} s</p>
                        <p>{{ item.score }} / {{ item.verdict }}</p>
                        <p>{{ item.evidence }}</p>
                        <p>{{ item.notes }}</p>
                    </div>
                </div>
                <ShotPair
                    v-if="
                        selected.source_in_us != null &&
                        selected.source_out_us != null &&
                        form.source_in_us != null &&
                        form.source_out_us != null
                    "
                    :key="selected.id"
                    :first="form.source_in_us"
                    :last="form.source_out_us"
                    :other-first="selected.source_in_us"
                    :other-last="selected.source_out_us"
                    :version="selected.version"
                />
            </template>
            <span v-if="error" role="alert">{{ error }}</span>
            <button class="primary" :disabled="saving">{{ form.id ? '保存修正' : '保存复核' }}</button>
        </form>
    </section>
</template>
