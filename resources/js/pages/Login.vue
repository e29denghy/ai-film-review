<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { Clapperboard, ArrowRight } from '@lucide/vue';
const form = useForm({ email: '', password: '' });
</script>
<template>
    <main class="login">
        <form
            class="panel stack"
            @submit.prevent="form.post('/login', { onFinish: () => form.reset('password') })"
        >
            <Clapperboard class="accent" :size="36" />
            <h1>审片工作台</h1>
            <p>登录本地账户，继续审片与复核。</p>
            <label
                >邮箱<input type="email" v-model="form.email" autocomplete="username" required autofocus
            /></label>
            <label
                >口令<input type="password" v-model="form.password" autocomplete="current-password" required
            /></label>
            <span role="alert">{{ form.errors.email || form.errors.password }}</span>
            <button class="primary" :disabled="form.processing">进入工作台 <ArrowRight /></button>
            <small>首次使用请在本机运行 php artisan review:owner</small>
        </form>
    </main>
</template>
