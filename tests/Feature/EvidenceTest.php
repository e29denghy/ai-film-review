<?php

namespace Tests\Feature;

use App\Models\ReviewRun;
use App\Review\EventLog;
use App\Review\Experiment;
use App\Review\Seal;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class EvidenceTest extends TestCase
{
    private function playback(ReviewRun $run, array $items, string $reason = 'complete'): ReviewRun
    {
        $run->update(['status' => 'playing']);
        $events = [];
        foreach ($items as $i => $item) {
            [$type, $fields] = match ($item) {
                'session.started', 'manual', 'answer_end' => [$item, []],
                'first' => [$item, ['media_us' => 0]],
                'ended' => [$item, ['media_us' => $run->clip->duration_us]],
                default => [EventLog::OUTPUT, ['start_ms' => $i, 'end_ms' => $i + 1, 'delta' => $item]],
            };
            $events[] = ['seq' => $i + 1, 'event_id' => 'id'.$i, 'clock_us' => $i, 'type' => $type] + $fields;
        }
        EventLog::append($run, $events);
        Seal::finish($run, $reason);

        return $run->refresh();
    }

    public static function answers(): array
    {
        return [
            [[' 结论。评审', '完毕。'], ' 结论。评审完毕。', 'complete', 'complete'],
            [[' 人工确认的答复 ', 'manual'], ' 人工确认的答复 ', 'complete', 'complete'],
            [['答到一半', 'answer_end'], '答到一半', 'timeout', 'truncated'],
            [['answer_end'], '', 'timeout', 'none'],
            [['评审完毕。', 'manual'], '评审完毕。', 'stop', 'truncated'],
        ];
    }

    #[DataProvider('answers')]
    public function test_late_transcript_is_archived_outside_first_answer(array $answer, string $text, string $reason, string $reply): void
    {
        $run = $this->playback($this->draft(), ['session.started', 'first', 'ended', ...$answer, '收尾补充。'], $reason);
        $this->assertSame($text, $run->first_answer);
        $this->assertSame($reply, $run->reply);
        $this->assertSame($reason === 'complete', $run->valid);
        $late = $run->events->last();
        $this->assertSame('收尾补充。', $late->delta);
        $this->assertLessThan($late->seq, $run->answer_through);
        $this->postJson("/runs/$run->id/findings", ['event_id' => $late->event_id, 'kind' => '假设',
            'score' => '主动指出', 'severity' => '中'])->assertUnprocessable();
        $this->get('/versions/'.$run->clip->version_id.'/report?format=md')->assertSee('收尾补充，不计首答');
    }

    public function test_p3_reminders_are_citable_but_not_a_summary(): void
    {
        $items = ['session.started', 'first', '实时提醒', 'ended'];
        $r = $this->playback($this->draft(5), $items, 'timeout');
        $this->assertSame('none', $r->reply);
        $this->assertFalse($r->valid);
        $this->postJson("/runs/$r->id/findings", ['event_id' => 'id2', 'kind' => '假设',
            'score' => '主动指出', 'severity' => '低'])->assertCreated()->assertJsonPath('quote', '实时提醒');
        $r = $this->playback($this->draft(5), [...$items, '仅汇总。评审完毕。']);
        $this->assertSame('仅汇总。评审完毕。', $r->first_answer);
        $this->assertTrue($r->valid);
    }

    public function test_replacing_without_digest_creates_an_independent_clip_and_keeps_exact_duration(): void
    {
        $r = $this->draft();
        $v = $r->clip->version;
        $v->update(['fps_num' => 48, 'fps_den' => 1]);
        $url = "/versions/$v->id/clips";
        $payload = ['role' => 'A', 'duration_us' => 11960000, 'synthetic' => false, 'mapping' => 'preset48', 'digest' => null];
        $a = $this->postJson($url, $payload)->assertCreated()->assertJsonPath('duration_us', 11960000)->json('id');
        $b = $this->postJson($url, $payload)->assertCreated()->json('id');
        $this->assertNotEquals($a, $b);
        $this->postJson($url, ['duration_us' => 11900000] + $payload)->assertUnprocessable();
        $payload['digest'] = str_repeat('a', 64);
        $verified = $this->postJson($url, $payload)->assertCreated()->json('id');
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('id', $verified);
    }

    public function test_custom_material_does_not_enter_preset_comparison_or_sample_count(): void
    {
        $r = $this->draft();
        $r->clip->update(['duration_us' => 1700000]);
        $r = $this->playback($r, ['session.started', 'first', 'ended', '总结。评审完毕。']);
        $this->assertTrue($r->valid);
        $this->assertNull(Experiment::comparison($r->clip, $r));
        $this->get('/versions/'.$r->clip->version_id.'/report?format=md')
            ->assertSee('独立有效样本 0')->assertSee('自定义素材，不计入预设样本')->assertDontSee('独立有效样本 1');
    }

    public function test_pairing_requires_same_p4_prompt_sampling_and_material_conditions(): void
    {
        $r = $this->draft(6);
        Seal::finish($r, 'stop');
        $v = $r->clip->version->film->versions()->create(['label' => 'V2']);
        $c = $v->clips()->create(['role' => 'C', 'duration_us' => 24000000, 'synthetic' => false]);
        $other = $r->replicate();
        $other->clip_id = $c->id;
        $other->save();
        $row = ['kind' => '假设', 'score' => '证据不足', 'severity' => '低'];
        $f = $other->findings()->create($row);
        $this->getJson("/runs/$r->id/pairs")->assertJsonCount(1);
        $deny = function () use ($r, $row, $f) {
            $this->getJson("/runs/$r->id/pairs")->assertJsonCount(0);
            $this->postJson("/runs/$r->id/findings", $row + ['paired_id' => $f->id, 'shot' => '镜头'])->assertUnprocessable();
        };
        $other->update(['prompt_hash' => hash('sha256', '另一个假设')]);
        $deny();
        $other->update(['prompt_hash' => $r->prompt_hash, 'sampling' => ['width' => 320] + $r->sampling]);
        $deny();
        $other->update(['sampling' => $r->sampling]);
        $c->update(['duration_us' => 23000000]);
        $deny();
        $c->update(['duration_us' => 24000000, 'synthetic' => true]);
        $deny();
    }
}
