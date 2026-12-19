<?php

namespace Tests\Feature;

use App\Review\EventLog;
use App\Review\Seal;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PrivacyTest extends TestCase
{
    public static function unsafeSettings(): array
    {
        return [
            ['database.connections.sqlite.database', '/does-not-exist/sentinel.sqlite'],
            ['database.connections.sqlite.url', 'sqlite:///sentinel'],
            ['database.default', 'mysql'],
            ['review.enabled', true],
        ];
    }

    #[DataProvider('unsafeSettings')]
    public function test_guard_rejects_unsafe_resolved_config_before_refresh(string $key, mixed $value): void
    {
        $original = config($key);
        config([$key => $value]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('测试拒绝刷新数据库');
        try {
            $this->beforeRefreshingDatabase();
        } finally {
            config([$key => $original]);
        }
    }

    public function test_configuration_cache_blocks_refresh_even_if_env_says_memory(): void
    {
        $this->app->instance('config_loaded_from_cache', true);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('测试拒绝刷新数据库');
        $this->beforeRefreshingDatabase();
    }

    public function test_both_exports_hide_split_transcript_quotes_paths_json_and_sdp(): void
    {
        $run = $this->draft();
        foreach (['/Us', 'ers/Editor/My Film/scene.mov'] as $i => $delta) {
            $run->events()->create(['type' => EventLog::OUTPUT, 'seq' => $i + 1, 'event_id' => 'q'.$i,
                'delta' => $delta, 'clock_us' => $i, 'start_ms' => 0, 'end_ms' => 1]);
        }
        Seal::finish($run, 'stop');
        $run->findings()->create(['kind' => '假设', 'severity' => '低', 'score' => '证据不足',
            'quote' => 'ers/Editor/My Film/scene.mov', 'event_id' => 'q1',
            'notes' => "v=0\r\no=- 123 1 IN IP4 192.0.2.1\r\nc=IN IP4 192.0.2.2\r\na=rtcp:42 IN IP4 192.0.2.3\n".
                "file:///Users/Editor/My Film/private.mov\n".'{"token": "DUMMY WITH SPACES"}'."\n".'{"sdp":"v=0\r\nc=IN IP4 192.0.2.4"}',
            'evidence' => '可公开的依据']);
        foreach (['md', 'html'] as $format) {
            $this->get('/versions/'.$run->clip->version_id.'/report?format='.$format)
                ->assertOk()->assertSee('可公开的依据')->assertSee('已隐藏')
                ->assertDontSee('192.0.2.')->assertDontSee('DUMMY')->assertDontSee('SPACES')
                ->assertDontSee('Editor')->assertDontSee('private.mov')->assertDontSee('scene.mov');
        }
        $this->assertStringContainsString('scene.mov', $run->refresh()->first_answer);
    }
}
