<?php

namespace Tests\Feature;

use App\Models\User;
use App\Review\EventLog;
use App\Review\Seal;
use Tests\TestCase;

class FindingTest extends TestCase
{
    public function test_citations_ranges_pair_ownership_and_report_privacy(): void
    {
        $r = $this->draft(5);
        $url = "/runs/$r->id/findings";
        $v = $r->clip->version;
        $payload = ['question' => '肩部', 'kind' => '假设', 'score' => '主动指出', 'severity' => '低', 'event_id' => 'e1',
            'media_us' => 18750000, 'source_in_us' => 23687500, 'source_out_us' => 23700000,
            'notes' => "file:///Users/private/clip.mp4\nBearer fixtureSecret\na=candidate:fake\n<script>alert(1)</script>"];
        $this->postJson($url, $payload)->assertConflict();
        $r->events()->create(['event_id' => 'e1', 'seq' => 1, 'clock_us' => 1, 'type' => EventLog::OUTPUT, 'delta' => ' 原话 ', 'start_ms' => 0, 'end_ms' => 1]);
        Seal::finish($r, 'stop');
        $this->postJson($url, ['media_us' => 48000000] + $payload)->assertUnprocessable();
        $this->postJson($url, ['source_out_us' => 0] + $payload)->assertUnprocessable();
        $this->postJson($url, ['event_id' => 'injected'] + $payload)->assertUnprocessable();
        $this->postJson($url, ['quote' => 'injected'] + $payload)->assertUnprocessable();
        $id = $this->postJson($url, $payload)->assertCreated()->assertJsonPath('quote', ' 原话 ')->json('id');
        $this->patchJson("/findings/$id", ['kind' => '假设', 'score' => '相关描述', 'severity' => '中', 'verdict' => '保留风格'])->assertOk();
        $this->assertSame(' 原话 ', $r->refresh()->events->first()->delta);
        $this->assertSame('', $r->first_answer);
        $this->assertSame('none', $r->reply);
        $v2 = $v->film->versions()->create(['label' => 'V2']);
        $c = $v2->clips()->create(['role' => 'B', 'duration_us' => 48000000, 'synthetic' => false]);
        $second = $r->replicate();
        $second->clip_id = $c->id;
        $second->save();
        $pair = $second->findings()->create(['kind' => '误报', 'score' => '未提及', 'severity' => '高']);
        $this->getJson("/runs/$r->id/pairs")->assertJsonPath('0.version', 'V2');
        $this->patchJson("/findings/$id", ['paired_id' => $pair->id, 'shot' => '手部镜头'] + $payload)->assertOk();
        $this->patchJson("/findings/$id", ['paired_id' => $id, 'shot' => '本轮'] + $payload)->assertUnprocessable();
        foreach (['html', 'md'] as $format) {
            $this->get("/versions/$v->id/report?format=$format")->assertOk()->assertSee('手部镜头')
                ->assertSee('技术无效，不计分')->assertDontSee('/Users/')->assertDontSee('candidate:fake')
                ->assertDontSee('fixtureSecret')->assertDontSee('<script>', false);
        }
        $this->actingAs(User::factory()->create());
        $this->patchJson("/findings/$id", $payload)->assertForbidden();
        $this->getJson("/runs/$r->id/pairs")->assertForbidden();
    }
}
