<?php

namespace Tests\Feature;

use App\Models\User;
use App\Review\EventLog;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class IntegrityTest extends TestCase
{
    public function test_only_one_interactive_owner_can_be_created(): void
    {
        $password = bin2hex(random_bytes(16));
        $this->artisan('review:owner')
            ->expectsQuestion('登录邮箱', 'owner@example.test')
            ->expectsQuestion('口令（至少 12 位）', $password)
            ->expectsQuestion('再次输入口令', $password)
            ->assertSuccessful();
        $this->assertTrue(Hash::check($password, User::sole()->password));
        $this->artisan('review:owner')->assertFailed();
        $this->assertDatabaseCount('users', 1);
    }

    public function test_event_boundary_and_interrupt_preserve_evidence(): void
    {
        $run = $this->draft();
        $url = "/runs/{$run->id}";
        $this->postJson("$url/start")->assertSuccessful();
        $this->postJson("$url/events", ['events' => [['type' => 'progress', 'seq' => 1, 'event_id' => 'x', 'media_us' => 10, 'clock_us' => 1]]])->assertConflict();
        $this->postJson("$url/events", ['events' => [['type' => 'session.started', 'seq' => 1, 'event_id' => 'x', 'clock_us' => 1, 'sdp' => 'x']]])->assertUnprocessable();
        $events = [];
        foreach (['session.started', 'first', EventLog::OUTPUT, EventLog::OUTPUT, 'stall'] as $i => $type) {
            $events[] = ['seq' => $i + 1, 'event_id' => 'id'.$i, 'type' => $type, 'clock_us' => $i] + match ($i) {
                1,4 => ['media_us' => $i],2,3 => ['start_ms' => $i, 'end_ms' => $i + 1, 'delta' => $i === 2 ? '提前发言' : '  '],default => []
            };
        }
        $this->postJson("$url/events", compact('events'))->assertSuccessful();
        $this->postJson("$url/finish", ['reason' => 'stall'])->assertJsonPath('run.first_answer', '提前发言  ')
            ->assertJsonPath('run.valid', false)->assertJsonPath('run.early', true)->assertJsonPath('run.media_valid', false)
            ->assertJsonPath('run.reply', 'truncated');
    }

    public function test_mode_and_round_are_server_owned(): void
    {
        $run = $this->draft();
        $data = ['round' => 1, 'mode' => 'mock', 'width' => 960, 'height' => 540, 'driver' => 'frame'];
        $url = "/clips/{$run->clip_id}/runs";
        $this->postJson($url, ['hypotheses' => '泄漏'] + $data)->assertUnprocessable();
        $this->postJson($url, ['instructions' => '注入'] + $data)->assertUnprocessable();
        $this->postJson($url, ['round' => 6, 'hypotheses' => '测试', 'confirmed' => false] + $data)->assertUnprocessable();
        $this->postJson($url, ['mode' => 'live'] + $data)->assertForbidden();
        $this->getJson("/runs/{$run->id}")->assertJsonPath('hypotheses',null);
    }
}
