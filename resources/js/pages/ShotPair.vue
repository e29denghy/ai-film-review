<script setup lang="ts">
import { ref, onBeforeUnmount } from 'vue';
import { readLocal, type LocalFile } from '../review/player';
const props = defineProps<{
    first: number;
    last: number;
    otherFirst: number;
    otherLast: number;
    version: string;
}>();
const left = ref<HTMLVideoElement>(),
    right = ref<HTMLVideoElement>();
const files = ref<(LocalFile | undefined)[]>([]);
const message = ref('');
async function pick(e: Event, i: number) {
    const el = e.target as HTMLInputElement,
        f = el.files?.[0];
    el.value = '';
    if (!f) return;
    try {
        message.value = '';
        const local = await readLocal(f, false);
        if (local.us < (i ? props.last : props.otherLast)) {
            URL.revokeObjectURL(local.url);
            throw Error('所选原片短于证据区间');
        }
        const previous = files.value[i];
        if (previous) URL.revokeObjectURL(previous.url);
        files.value[i] = local;
    } catch (e) {
        message.value = String(e);
    }
}
function replay() {
    const play = (v: HTMLVideoElement, start: number, end: number) => {
        v.currentTime = start / 1e6;
        v.ontimeupdate = () => {
            if (v.currentTime >= end / 1e6) {
                v.pause();
                v.ontimeupdate = null;
            }
        };
        void v.play().catch(() => (message.value = '无法回放，请核对格式'));
    };
    play(left.value!, props.otherFirst, props.otherLast);
    play(right.value!, props.first, props.last);
}
onBeforeUnmount(() =>
    files.value.forEach((f) => {
        if (f) URL.revokeObjectURL(f.url);
    }),
);
</script>
<template>
    <div class="stack">
        <div class="fields">
            <label class="button" v-for="(name, i) in [version, '当前版本']"
                >选取{{ name }}原片<input class="file" type="file" accept="video/*" @change="pick($event, i)"
            /></label>
            <video
                class="original"
                v-show="files[0]"
                ref="left"
                :src="files[0]?.url"
                muted
                playsinline
                controls
            ></video>
            <video
                class="original"
                v-show="files[1]"
                ref="right"
                :src="files[1]?.url"
                muted
                playsinline
                controls
            ></video>
        </div>
        <button type="button" :disabled="!files[0] || !files[1]" @click="replay">
            并排回放证据区间 · 近似定位
        </button>
        <small v-if="message">{{ message }}</small>
    </div>
</template>
