<?php

namespace App\Review;

use App\Models\ReviewRun;
use App\Models\User;

final class Seal
{
    // Derive the immutable answer from the accepted deltas only. A close event
    // can confirm usage even when a run was interrupted or never answered.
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
        $output = $events->where('type', EventLog::OUTPUT);
        $summary = $output->where('seq', '>', $end?->seq ?? PHP_INT_MAX)->implode('delta', '');
        $early = $run->template !== 'P3' && trim($output->where('seq', '<', $end?->seq ?? PHP_INT_MAX)->implode('delta', '')) !== '';
        $text = trim(preg_replace('/评审完毕[。.!！\s]*$/u', '', $summary), " \t\n\r");
        $complete = $text !== '' && (preg_match('/评审完毕[。.!！\s]*$/u', $summary) || $byType->has('manual'));
        $live = $run->mode === 'live';
        $media = $first && $end && $byType->has('session.started') && $first->seq < $end->seq
           && $end->media_us === $run->clip->duration_us && ! $byType->has('stall') && ! $byType->has('pause')
           && (! $live || $byType->has('sent'));
        $valid = $reason === 'complete' && $media && $complete && ! $early && (! $closed || $closed->reason === 'close_requested');
        $seconds = (int) $events->max('seconds');
        $settled = $closed && $closed->seconds === $seconds;
        $paused = $settled ? ($closed->paused_seconds ?? 0) : 0;
        $stop = $end ?? $byType->get('video_stopped') ?? $events->last();
        $ms = $first ? (int) round(max(0, $stop->clock_us - $first->clock_us) / 1000) : 0;
        $cost = $live ? Budget::cost($run->rates, $seconds, $ms, $paused) : 0;
        $run->fill([
            'status' => $valid ? 'complete' : 'incomplete', 'reason' => $reason, 'close_reason' => $closed?->reason,
            'sealed_at' => now(), 'first_answer' => $output->implode('delta', ''),
            'reply' => $complete ? 'complete' : (trim($output->implode('delta', '')) === '' ? 'none' : 'truncated'),
            'media_valid' => $media, 'valid' => $valid, 'early' => $early,
            'ack' => $byType->has('session.instructions.appended'), 'intervened' => $byType->has('voice') || $byType->has('manual'),
            'settled' => $settled, 'seconds' => $seconds, 'video_ms' => min($ms, ($seconds - $paused) * 1000), 'standby_seconds' => $paused,
            'cost_micro' => $cost,
        ]);
        if ($live && $settled && $run->active_owner) {
            User::whereKey($run->active_owner)->increment('spent_micro', $cost);
            $run->reserved_micro = 0;
            $run->active_owner = null;
        } elseif ($live && $run->active_owner) {
            $run->reserved_micro = max($cost, $run->reserved_micro);
        }
        $run->save();
    }
}
