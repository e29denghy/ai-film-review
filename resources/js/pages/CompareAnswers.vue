<script setup lang="ts">
import { computed, ref } from 'vue';
import { api, type Stub, type Detail, type Mode } from '../review/core';

const props = defineProps<{ rounds: Stub[]; mode: Mode }>();
const result = ref<Detail[]>([]),
    error = ref(''),
    loading = ref(false);
const latest = computed(() => {
    const eligible = props.rounds.filter(
        (r) => r.mode === props.mode && r.sealed_at && r.comparison && r.round >= 1 && r.round <= 3,
    );
    for (const key of new Set(eligible.map((r) => r.comparison))) {
        const group = [1, 2, 3].map((n) => eligible.find((r) => r.round === n && r.comparison === key));
        if (group.every(Boolean)) return group;
    }
    return [];
});
async function show() {
    if (result.value.length) {
        result.value = [];
        return;
    }
    loading.value = true;
    try {
        result.value = await Promise.all(latest.value.map((r) => api<Detail>('/runs/' + r!.id)));
    } catch (e) {
        error.value = String(e);
    } finally {
        loading.value = false;
    }
}
</script>
<template>
    <section v-if="latest.length === 3" class="stack section-title">
        <div class="row">
            <button :disabled="loading" @click="show">
                {{ result.length ? '收起对照' : '对照三轮 P1 首答' }}
            </button>
            <small>同条件预设各取最近一次封存记录 · {{ mode.toUpperCase() }}</small>
        </div>
        <p role="alert" v-if="error">{{ error }}</p>
        <div v-if="result.length" class="answers">
            <article class="panel pad stack" v-for="({ run }, i) in result">
                <strong>{{ ['A 原速', 'B 慢放', 'C 定格'][i] }} · #{{ run.id }}</strong>
                <small
                    >{{ run.valid ? '有效' : '技术无效，不计漏检' }}
                    {{ run.intervened ? '人工干预' : '' }}</small
                >
                <div class="transcript">{{ run.first_answer || '没有答复' }}</div>
                <p v-for="f in run.findings">
                    {{ f.question || f.kind }} · {{ run.valid ? f.score : '不计分' }} /
                    {{ f.verdict || '待复核' }}
                </p>
            </article>
        </div>
    </section>
</template>
