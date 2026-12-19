<?php

namespace Tests\Feature;

use App\Models\User;
use App\Review\Budget;
use App\Review\EventLog;
use App\Review\Experiment;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ReviewTest extends TestCase
{
    public function test_auth_scope_and_csrf(): void
    {
        $this->getJson('/library')->assertUnauthorized();
        $this->postJson('/register')->assertNotFound();
        $r = $this->draft();
        $v = $r->clip->version;
        $this->actingAs(User::factory()->create());
        $this->getJson("/runs/$r->id")->assertForbidden();
        $this->postJson("/runs/$r->id/finish", ['reason' => 'stop'])->assertForbidden();
        $this->getJson("/versions/$v->id/report")->assertForbidden();
        $this->deleteJson("/films/$v->film_id")->assertForbidden();
        $this->app['env'] = 'local';
        $this->postJson('/films', ['title' => 'csrf'])->assertStatus(419);
    }

    public function test_conditions(): void
    {
        $hash = [];
        $fixtures = json_decode(file_get_contents(base_path('docs/film-review/acceptance.json')), true);
        foreach ($fixtures['runs'] as $row) {
            $r = $this->draft($row['round']);
            $this->assertSame($row['prompt'], $r->template);
            $this->assertSame($row['clip'], $r->clip->role);
            $this->assertStringNotContainsString('秘密片名', $r->instructions);
            $this->assertStringNotContainsString('隐藏假设', $r->instructions);
            if ($r->template === 'P1') {
                $hash[] = $r->prompt_hash;
                $this->assertSame(Experiment::COMMON."\n".Experiment::PROMPTS['P1'], $r->instructions);
            }
            $this->assertSame($r->round === 6, str_contains($r->instructions, '明确问题'));
        }
        $this->assertCount(1, array_unique($hash));
        $this->getJson('/library')->assertDontSee('隐藏假设')->assertDontSee('instructions');
        Http::assertNothingSent();
    }

    public function test_event_order_seal_report_and_delete(): void
    {
        $r = $this->draft();
        $url = "/runs/$r->id";
        $this->postJson("$url/start")->assertSuccessful();
        $events = [];
        foreach (['session.started', 'first', 'ended', EventLog::INPUT, EventLog::OUTPUT, EventLog::OUTPUT, 'session.closed'] as $i => $type) {
            $events[] = ['seq' => $i + 1, 'type' => $type, 'event_id' => "e$i", 'clock_us' => 1000 * $i] + match ($i) {
                1 => ['media_us' => 0],2 => ['media_us' => 12000000],
                3,4,5 => ['start_ms' => 1, 'end_ms' => 2, 'delta' => [3 => '作者', 4 => ' <script> 重复 ', 5 => ' 重复 评审完毕。'][$i]],
                6 => ['seconds' => 0, 'reason' => 'close_requested'],default => []
            };
        }
        $this->postJson("$url/events", ['events' => [$events[2]]])->assertConflict();
        for ($i = 0; $i < 2; $i++) {
            $this->postJson("$url/events", compact('events'))->assertSuccessful();
        }
        $this->assertSame(7, $r->events()->count());
        $this->postJson("$url/finish", ['reason' => 'complete'])->assertOk()->assertJsonPath('run.valid', true)->assertJsonPath('run.first_answer', ' <script> 重复  重复 评审完毕。');
        $this->postJson("$url/finish", ['reason' => 'stop'])->assertJsonPath('run.valid', true);
        $this->postJson("$url/events", compact('events'))->assertConflict();
        $v = $r->clip->version;
        foreach (['md', 'html'] as $format) {
            $this->get("/versions/$v->id/report?format=$format")->assertOk()->assertSee('MOCK')->assertDontSee('<script>', false)->assertSee('&lt;script&gt;', false);
        }
        $this->deleteJson("/films/$v->film_id")->assertSuccessful();
        foreach (['versions', 'clips', 'review_runs', 'review_events'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
    }

    public function test_no_upload_or_local_path(): void
    {
        $this->actingAs(User::factory()->create());
        $this->postJson('/films', ['title' => '/Users/abc/a.mp4'])->assertUnprocessable();
        $this->postJson('/films', ['title' => '作品', 'video' => 'binary'])->assertUnprocessable();
        $this->post('/films', ['video' => UploadedFile::fake()->create('example.mp4')])->assertStatus(413);
        $this->assertSame(538000,Budget::cost(config('review.rates'),564,204000));
    }
}
