<?php

namespace App\Review;

use App\Models\ReviewRun;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final class EventLog
{
    const OUTPUT = 'session.output_transcript.delta';

    const INPUT = 'session.input_transcript.delta';

    const TYPES = ['session.started', 'video_started', 'video_stopped', 'first', 'progress', 'pause', 'stall', 'ended', 'marker', 'sent', 'voice', 'manual', 'answer_end',
        'session.instructions.appended', 'session.delegation.created', 'session.usage.updated', 'session.closed', self::INPUT, self::OUTPUT];

    public static function append(ReviewRun $run, array $batch): void
    {
        abort_if($run->sealed_at || ! in_array($run->status, ['playing', 'connected']), 409, '本轮不可追加');
        $last = $run->events()->reorder('seq', 'desc')->first();
        $seq = $last?->seq ?? 0;
        $clock = $last?->clock_us ?? 0;
        abort_if(collect($batch)->contains(fn ($e) => ! is_string($e['event_id'] ?? null)), 422);
        $seen = $run->events()->whereIn('event_id', array_column($batch, 'event_id'))->pluck('seq', 'event_id')->all();
        $duration = $run->clip->duration_us;
        $boundaries = ['session.started', 'first', 'ended', 'session.closed', 'session.instructions.appended', 'video_started', 'video_stopped', 'manual', 'answer_end'];
        $state = $run->events()->whereIn('type', $boundaries)->pluck('type')->flip()->all();
        $lastMedia = $run->events()->whereIn('type', ['first', 'progress'])->reorder('seq', 'desc')->value('media_us') ?? 0;
        foreach ($batch as $event) {
            $row = Validator::make($event, [
                'event_id' => ['required', 'string', 'max:128', 'regex:/^[a-zA-Z0-9_.:-]+$/D'],
                'seq' => 'required|integer|between:1,50000',
                'clock_us' => 'required|integer|between:0,86400000000',
                'type' => ['required', Rule::in(self::TYPES)],
                'media_us' => "sometimes|integer|min:0|max:$duration",
                'delta' => 'sometimes|string|max:4096',
                'start_ms' => 'sometimes|integer|between:0,86400000',
                'end_ms' => 'sometimes|integer|gte:start_ms|max:86400000',
                'seconds' => 'sometimes|integer|between:0,86400',
                'paused_seconds' => 'sometimes|integer|min:0|lte:seconds',
                'reason' => 'sometimes|in:close_requested,expired,content,remote_hangup,connection_lost,other',
            ])->validate();
            $required = match ($row['type']) {
                self::OUTPUT,self::INPUT => ['start_ms', 'end_ms', 'delta'],
                'session.closed' => ['reason', 'seconds'],
                'session.usage.updated' => ['seconds'],
                'first','progress','pause','stall','ended','marker' => ['media_us'],
                default => []
            };
            $allowed = ['seq', 'event_id', 'type', 'clock_us', ...$required];
            if (in_array('seconds', $required)) {
                $allowed[] = 'paused_seconds';
            }
            abort_if(array_diff($required, array_keys($row)) || array_diff(array_keys($event), $allowed), 422, '事件字段错误');
            if (isset($seen[$row['event_id']])) {
                abort_unless($seen[$row['event_id']] == $row['seq'], 409);

                continue;
            }
            abort_unless($row['seq'] === $seq + 1 && $row['clock_us'] >= $clock, 409, '事件顺序错误');
            $type = $row['type'];
            abort_if(isset($state['session.closed']) || isset($state[$type]), 409, '重复或迟到的会话边界');
            if (in_array($type, ['first', 'progress', 'ended'], true)) {
                abort_unless(isset($state['session.started']) && ! isset($state['ended']) && $row['media_us'] >= $lastMedia, 409, '素材时间或边界错误');
                if ($type === 'progress') {
                    abort_unless(isset($state['first']), 409);
                }
                $lastMedia = $row['media_us'];
            }
            if (in_array($type, ['video_started', 'sent', 'video_stopped'], true)) {
                abort_unless($run->mode === 'live' && isset($state['session.started']) && ! isset($state['video_stopped']), 409);
                if ($type !== 'video_started') {
                    abort_unless(isset($state['video_started']), 409);
                }
                if ($type === 'sent') {
                    abort_unless(isset($state['first']) && ! isset($state['ended']), 409);
                }
            }
            if (in_array($type, ['voice', 'manual', 'answer_end', 'session.instructions.appended'], true)) {
                abort_unless(isset($state['ended']), 409);
            }
            if (in_array($type, $boundaries, true)) {
                $state[$type] = true;
            }
            $seq = $row['seq'];
            $clock = $row['clock_us'];
            $seen[$row['event_id']] = $seq;
            $run->events()->create($row);
        }
    }
}
