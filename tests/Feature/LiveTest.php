<?php

namespace Tests\Feature;

use App\Models\User;
use App\Review\EventLog;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LiveTest extends TestCase
{
    const OFFER = "v=0\r\nm=audio 9 UDP/TLS/RTP/SAVPF 111\r\na=sendrecv\r\na=candidate:test 1 udp 100 127.0.0.1 9000 typ host\r\nm=video 9 UDP/TLS/RTP/SAVPF 96\r\na=sendonly\r\na=rtpmap:96 H264/90000\r\nm=application 9 UDP/DTLS/SCTP webrtc-datachannel\r\n";

    protected function setUp(): void
    {
        parent::setUp();
        config(['review.key' => 'fixture-only', 'review.enabled' => true, 'app.debug' => false]);
    }

    private function payload(): array
    {
        return ['authorized' => true, 'request_id' => (string) Str::uuid(), 'sdp' => self::OFFER, 'estimate' => 210000];
    }

    private function success()
    {
        Http::fake(['https://api.openai.com/v1/live/sessions' => Http::response([
            'session' => ['id' => 'test-session'], 'transport' => ['sdp' => 'v=0 answer'], 'token' => 'do-not-return',
        ], 201)]);
    }

    public function test_authorization_budget_offer_and_configuration(): void
    {
        $r = $this->draft(1, 'live');
        $url = "/runs/$r->id/connect";
        $p = $this->payload();
        $this->postJson($url, ['sdp' => 'v=0'] + $p)->assertUnprocessable();
        $this->postJson($url, ['authorized' => false] + $p)->assertUnprocessable();
        $this->postJson($url, ['model' => 'other'] + $p)->assertUnprocessable();
        config(['review.budget' => 209999]);
        $this->postJson($url, $p)->assertStatus(402);
        config(['review.key' => null]);
        $this->postJson($url, $p)->assertForbidden();
        $this->actingAs(User::factory()->create());
        $this->postJson($url, $p)->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_single_use_owner_lock_and_cumulative_charge(): void
    {
        $this->success();
        $r = $this->draft(1, 'live');
        $s = $this->draft(2, 'live');
        $url = "/runs/$r->id";
        $p = $this->payload();
        $this->postJson("$url/connect", $p)->assertOk()->assertExactJson(['sdp' => 'v=0 answer'])->assertHeader('Cache-Control', 'no-store, private');
        $this->postJson("$url/connect", $p)->assertConflict();
        $this->postJson("/runs/$s->id/connect", $this->payload())->assertConflict();
        Http::assertSentCount(1);
        Http::assertSent(fn ($req) => $req->hasHeader('Authorization', 'Bearer fixture-only') && $req['session']['store'] === false
            && $req['session']['instructions'] === $r->instructions && $req['transport']['type'] === 'webrtc' && ! $req['session']['store']);
        $this->assertSame(210000, $r->refresh()->reserved_micro);
        $this->deleteJson('/films/'.$r->clip->version->film_id)->assertConflict();
        $events = [];
        foreach ([12, 15, 15] as $i => $seconds) {
            $events[] = ['type' => $i === 2 ? 'session.closed' : 'session.usage.updated', 'event_id' => 'e'.$i, 'seq' => $i + 1, 'seconds' => $seconds, 'clock_us' => $i] + ($i === 2 ? ['reason' => 'close_requested'] : []);
        }
        $this->postJson("$url/events", compact('events'))->assertSuccessful();
        for ($i = 0; $i < 2; $i++) {
            $this->postJson("$url/finish", ['reason' => 'stop'])->assertJsonPath('run.seconds', 15)->assertJsonPath('run.valid', false)->assertJsonPath('run.settled', false)->assertJsonPath('run.cost_micro', 12500)->assertDontSee('fixture-only')->assertDontSee('test-session');
        }
        $this->assertSame(0, auth()->user()->refresh()->spent_micro);
        $this->assertSame(210000, $r->refresh()->reserved_micro);
        $this->postJson("/runs/$s->id/connect", $this->payload())->assertConflict();
        $this->artisan("review:reconcile $r->id")
            ->expectsConfirmation('已在平台核实会话结束且取得实际费用？此操作会解除本地预留。', 'yes')
            ->expectsQuestion('本轮实际费用（整数微美元，1 美元 = 1000000）', '13000')->assertSuccessful();
        $this->postJson("$url/finish", ['reason' => 'stop'])->assertJsonPath('run.settled', true)
            ->assertJsonPath('run.cost_micro', 12500)->assertJsonPath('run.billed_micro', 13000);
        $this->assertSame(13000, auth()->user()->refresh()->spent_micro);
        $this->assertNull($r->refresh()->active_owner);
    }

    public function test_zero_second_browser_close_cannot_release_budget_or_owner(): void
    {
        $this->success();
        $r = $this->draft(1, 'live');
        $this->postJson("/runs/$r->id/connect", $this->payload())->assertOk();
        $this->postJson("/runs/$r->id/events", ['events' => [[
            'seq' => 1, 'event_id' => 'close', 'clock_us' => 0, 'type' => 'session.closed',
            'reason' => 'close_requested', 'seconds' => 0,
        ]]])->assertSuccessful();
        $this->postJson("/runs/$r->id/finish", ['reason' => 'stop'])
            ->assertJsonPath('run.settled', false)->assertJsonPath('run.reserved_micro', 210000);
        $this->assertSame(auth()->id(), $r->refresh()->active_owner);
        $this->deleteJson('/films/'.$r->clip->version->film_id)->assertConflict();
    }

    public function test_stop_while_connect_is_in_flight_never_reopens_late_success(): void
    {
        $r = $this->draft(1, 'live');
        Http::fake(function () use ($r) {
            $this->assertSame('connecting', $r->refresh()->status);
            $this->postJson("/runs/$r->id/finish", ['reason' => 'stop'])
                ->assertOk()->assertJsonPath('run.status', 'cancelling');

            return Http::response(['session' => ['id' => 'late'], 'transport' => ['sdp' => 'v=0 answer']], 201);
        });
        $this->postJson("/runs/$r->id/connect", $this->payload())->assertOk();
        $this->assertSame('unknown', $r->refresh()->status);
        $this->assertSame('stop', $r->reason);
        $this->assertSame(210000, $r->reserved_micro);
        $this->assertNotNull($r->sealed_at);
        $this->assertNotNull($r->active_owner);
        Http::assertSentCount(1);
    }

    public function test_disconnected_sender_stops_charging_video_before_close_usage(): void
    {
        $this->success();
        $r = $this->draft(1, 'live');
        $this->postJson("/runs/$r->id/connect", $this->payload())->assertOk();
        $events = [];
        foreach ([0 => 'session.started', 1 => 'video_started', 3 => 'first', 4 => 'sent', 5 => 'video_stopped', 12 => 'session.closed'] as $second => $type) {
            $events[] = ['seq' => count($events) + 1, 'event_id' => 'e'.$second, 'clock_us' => $second * 1000000, 'type' => $type] + match ($type) {
                'first' => ['media_us' => 0],
                'session.closed' => ['reason' => 'connection_lost', 'seconds' => 12],
                default => [],
            };
        }
        $this->postJson("/runs/$r->id/events", compact('events'))->assertSuccessful();
        $this->postJson("/runs/$r->id/finish", ['reason' => 'disconnect'])
            ->assertJsonPath('run.video_ms', 4000)->assertJsonPath('run.cost_micro', 11333)
            ->assertJsonPath('run.media_valid', false)->assertJsonPath('run.reserved_micro', 210000);
    }

    public static function samples(): array
    {
        return [[[3], false], [[3, 4, 12, 13], false], [[3, 6, 9, 12], true]];
    }

    #[DataProvider('samples')]
    public function test_continuous_outbound_coverage_and_sender_time(array $samples, bool $valid): void
    {
        $this->success();
        $r = $this->draft(1, 'live');
        $this->postJson("/runs/$r->id/connect", $this->payload())->assertOk();
        $events = [];
        $add = function ($type, $time, $extra = []) use (&$events) {
            $n = count($events) + 1;
            $events[] = ['type' => $type, 'clock_us' => $time * 1000000, 'seq' => $n, 'event_id' => 'e'.$n] + $extra;
        };
        $add('session.started', 0);
        $add('video_started', 0);
        $add('first', 2, ['media_us' => 0]);
        foreach ($samples as $s) {
            $add('sent', $s);
        }
        $add('ended', 14, ['media_us' => 12000000]);
        $add('video_stopped', 14);
        $add(EventLog::OUTPUT, 15, ['start_ms' => 14000, 'end_ms' => 15000, 'delta' => '总结。评审完毕。']);
        $add('session.closed', 20, ['reason' => 'close_requested', 'seconds' => 20, 'paused_seconds' => 2]);
        foreach (array_chunk($events, 4) as $batch) {
            $this->postJson("/runs/$r->id/events", ['events' => $batch])->assertSuccessful();
        }
        $this->postJson("/runs/$r->id/finish", ['reason' => 'complete'])
            ->assertJsonPath('run.media_valid', $valid)->assertJsonPath('run.valid', $valid)
            ->assertJsonPath('run.video_ms', 14000)->assertJsonPath('run.standby_seconds', 2)
            ->assertJsonPath('run.cost_micro', 20333)->assertJsonPath('run.settled', false);
    }

    public static function failures(): array
    {
        return [[401, false], [429, false], [503, true], [0, true], [201, true]];
    }

    #[DataProvider('failures')]
    public function test_uncertain_outcomes_keep_reservation(int $code, bool $held): void
    {
        Http::fake(['*' => $code ? Http::response(['error' => 'private-error'], $code) : Http::failedConnection()]);
        $r = $this->draft(1, 'live');
        $p = $this->payload();
        $this->postJson("/runs/$r->id/connect", $p)->assertStatus(502)->assertDontSee('private-error')->assertDontSee('fixture-only');
        $this->postJson("/runs/$r->id/connect", $p)->assertConflict();
        $this->assertSame($held ? 210000 : 0, $r->refresh()->reserved_micro);
        $this->assertSame($held, $r->active_owner !== null);
    }

    public function test_disconnect_unsettled_and_reconcile(): void
    {
        $this->success();
        $r = $this->draft(1, 'live');
        $this->postJson("/runs/$r->id/connect", $this->payload())->assertSuccessful();
        $this->postJson("/runs/$r->id/finish", ['reason' => 'leave'])->assertJsonPath('run.settled', false)->assertJsonPath('run.reply', 'none');
        $this->assertSame(210000, $r->refresh()->reserved_micro);
        $this->artisan("review:reconcile $r->id")->expectsConfirmation('已在平台核实会话结束且取得实际费用？此操作会解除本地预留。', 'yes')->expectsQuestion('本轮实际费用（整数微美元，1 美元 = 1000000）', '8000')->assertSuccessful();
        $this->assertNull($r->refresh()->active_owner);
        $this->assertSame(8000, auth()->user()->refresh()->spent_micro);
    }
}
