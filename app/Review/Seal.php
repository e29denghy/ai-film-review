<?php

namespace App\Review;

use App\Models\ReviewEvent;
use App\Models\ReviewRun;
use Illuminate\Support\Collection;

final class Seal
{
    // Playback coverage is independent of sender attachment time and billing.
    private static function covered(Collection $events, ReviewEvent $first, ReviewEvent $end): bool
    {
        $start = $events->firstWhere('type', 'video_started');
        $stop = $events->firstWhere('type', 'video_stopped');
        if (! $start || ! $stop || $start->seq >= $first->seq || $stop->seq <= $end->seq) {
            return false;
        }
        $last = $first->clock_us;
        $count = 0;
        foreach ($events->where('type', 'sent') as $sample) {
            if ($sample->seq <= $first->seq || $sample->seq >= $end->seq || $sample->clock_us - $last > 4000000) {
                return false;
            }
            $last = $sample->clock_us;
            $count++;
        }

        return $count >= 2 && $end->clock_us - $last <= 4000000;
    }

    // Preserve raw deltas through close, but stop scoring at the first end
    // phrase, manual confirmation or start of shutdown (including timeout).
    private static function answer(Collection $events, bool $realtime): array
    {
        $before = $summary = '';
        $ended = $complete = false;
        $through = 0;
        foreach ($events as $event) {
            if ($event->type === 'ended') {
                $ended = true;
            }
            if ($event->type === 'answer_end' || $event->type === 'manual') {
                $complete = $event->type === 'manual' && trim(preg_replace('/评审完毕[。.!！\s]*$/u', '', $summary)) !== '';
                break;
            }
            if ($event->type !== EventLog::OUTPUT) {
                continue;
            }
            $through = $event->seq;
            if (! $ended) {
                $before .= $event->delta;

                continue;
            }
            $summary .= $event->delta;
            if (preg_match('/评审完毕[。.!！\s]*$/u', $summary, $match, PREG_OFFSET_CAPTURE)
                && trim(substr($summary, 0, $match[0][1])) !== '') {
                $complete = true;
                break;
            }
        }
        $text = $realtime ? $summary : $before.$summary;

        return [
            'first_answer' => $text,
            'answer_through' => $through,
            'early' => ! $realtime && trim($before) !== '',
            'reply' => $complete ? 'complete' : (trim($text) === '' ? 'none' : 'truncated'),
        ];
    }

    public static function finish(ReviewRun $run, string $reason): void
    {
        if ($run->sealed_at) {
            return;
        }
        $events = $run->events;
        $byType = $events->keyBy('type');
        $end = $byType->get('ended');
        $first = $byType->get('first');
        $closed = $byType->get('session.closed');
        $answer = self::answer($events, $run->template === 'P3');
        $live = $run->mode === 'live';
        $media = $first && $end && $byType->has('session.started') && $first->seq < $end->seq
           && $end->media_us === $run->clip->duration_us && ! $byType->has('stall') && ! $byType->has('pause')
           && (! $live || (abs($end->clock_us - $first->clock_us - $end->media_us) <= 1000000
               && self::covered($events, $first, $end)));
        $valid = $reason === 'complete' && $media && $answer['reply'] === 'complete' && ! $answer['early'] && (! $closed || $closed->reason === 'close_requested');
        $seconds = (int) $events->max('seconds');
        // A final counter from the browser is useful for estimation only.
        $paused = $closed && $closed->seconds === $seconds ? ($closed->paused_seconds ?? 0) : 0;
        $start = $byType->get('video_started');
        // If a page disappeared, use the last media anchor, not the later closing usage.
        $stop = $byType->get('video_stopped') ?? $events->whereIn('type', ['sent', 'first', 'progress', 'ended'])->last() ?? $start;
        $ms = $start ? (int) round(max(0, $stop->clock_us - $start->clock_us) / 1000) : 0;
        $cost = $live ? Budget::cost($run->rates, $seconds, $ms, $paused) : 0;
        $run->fill($answer + [
            'status' => $valid ? 'complete' : 'incomplete', 'reason' => $reason, 'close_reason' => $closed?->reason,
            'sealed_at' => now(), 'media_valid' => $media, 'valid' => $valid,
            'ack' => $byType->has('session.instructions.appended'), 'intervened' => $byType->has('voice') || $byType->has('manual'),
            'settled' => false, 'seconds' => $seconds, 'video_ms' => min($ms, ($seconds - $paused) * 1000), 'standby_seconds' => $paused,
            'cost_micro' => $cost,
        ]);
        // Only the owner console may release a paid reservation after checking the bill.
        if ($live && $run->active_owner) {
            $run->reserved_micro = max($cost, $run->reserved_micro);
        }
        $run->save();
    }
}
