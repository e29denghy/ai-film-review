<?php

use App\Models\ReviewRun;
use App\Models\User;
use App\Review\Seal;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

Artisan::command('review:owner', function () {
    if (User::exists()) {
        $this->error('已有本地所有者。');

        return 1;
    }
    $email = trim((string) $this->ask('登录邮箱'));
    $password = $this->secret('口令（至少 12 位）', false);
    if (Validator::make(compact('email', 'password'), ['email' => 'required|email|max:254', 'password' => 'required|string|min:12|max:72'])->fails() ||
    strlen($password) > 72 || $this->secret('再次输入口令', false) !== $password) {
        $this->error('请核对邮箱与两次口令（上限 72 字节）。');

        return 1;
    }
    DB::transaction(function () use ($email, $password) {
        if (User::exists()) {
            throw new RuntimeException('已有本地所有者。');
        }
        User::create(['name' => '创作者', 'email' => $email, 'password' => $password]);
    });
    $this->info('已创建本地所有者。');
})->purpose('交互式创建唯一的本地所有者');
Artisan::command('review:reconcile {run}', function () {
    $run = ReviewRun::whereNotNull('active_owner')->findOrFail($this->argument('run'));
    if (in_array($run->status, ['connecting', 'cancelling'], true) && $run->updated_at->gt(now()->subMinute())) {
        $this->error('仍在建连，请稍后核对。');

        return 1;
    }
    if (! $this->confirm('已在平台核实会话结束且取得实际费用？此操作会解除本地预留。')) {
        return 1;
    }
    $amount = $this->ask('本轮实际费用（整数微美元，1 美元 = 1000000）');
    if (! ctype_digit((string) $amount) || strlen((string) $amount) > 12) {
        return 1;
    }
    DB::transaction(function () use ($run, $amount) {
        $run->refresh();
        if (! $run->active_owner) {
            throw new RuntimeException('已经完成核对');
        }
        User::whereKey($run->active_owner)->increment('spent_micro', (int) $amount);
        if (! $run->sealed_at) {
            // Preserve existing fragments, without inventing a remote close.
            $run->active_owner = null;
            Seal::finish($run, 'leave');
        }
        $run->update(['active_owner' => null, 'reserved_micro' => 0, 'status' => 'reconciled', 'settled' => true, 'billed_micro' => (int) $amount]);
    });
    $this->info('已人工核对。');
})->purpose('根据平台账单人工核对未确认会话');
