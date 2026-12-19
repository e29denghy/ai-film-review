<?php

namespace Tests;

use App\Models\ReviewRun;
use App\Models\User;
use App\Review\Experiment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    // RefreshDatabase runs inside parent::setUp(), before our HTTP fakes.
    protected function beforeRefreshingDatabase(): void
    {
        $db = config('database.connections.sqlite');
        if (app()->configurationIsCached() || ! app()->environment('testing')
            || config('database.default') !== 'sqlite' || ($db['driver'] ?? null) !== 'sqlite'
            || ($db['database'] ?? null) !== ':memory:' || ! empty($db['url'])
            || isset($db['read']) || isset($db['write'])
            || config('review.enabled') || filled(config('review.key'))) {
            throw new \RuntimeException('测试拒绝刷新数据库。请清除配置缓存，使用 testing、SQLite :memory: 并关闭 Live。');
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    protected function draft(int $round = 1, string $mode = 'mock'): ReviewRun
    {
        if (! auth()->check()) {
            $this->actingAs(User::factory()->create());
        }
        $film = auth()->user()->films()->create(['title' => '秘密片名']);
        $v = $film->versions()->create(['label' => 'V1', 'hypotheses' => '隐藏假设']);
        $role = Experiment::MATRIX[$round][0];
        $c = $v->clips()->create(['role' => $role, 'duration_us' => Experiment::DURATIONS[$role], 'synthetic' => false]);
        $data = ['round' => $round, 'mode' => $mode, 'width' => 960, 'height' => 540, 'driver' => 'frame'];
        if ($round === 6) {
            $data += ['hypotheses' => '明确问题', 'confirmed' => true];
        }
        $id = $this->postJson("/clips/$c->id/runs", $data)->assertSuccessful()->json('id');

        return ReviewRun::findOrFail($id);
    }
}
