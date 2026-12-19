<?php

namespace App\Review;

use App\Models\ReviewRun;
use App\Models\User;

final class Budget
{
    public static function enabled(): bool
    {
        return config('review.enabled') && filled(config('review.key')) && ! config('app.debug')
            && config('review.model') === 'gpt-live-1.2' && min(config('review.rates')) > 0;
    }

    public static function cost(array $rates, int $totalSeconds, int $videoMs, int $pausedSeconds = 0): int
    {
        $paused = min($totalSeconds, $pausedSeconds) * 1000;
        $active = $totalSeconds * 1000 - $paused;
        $video = min($videoMs, $active);
        $weighted = $rates['video'] * $video + $rates['audio'] * ($active - $video) + $rates['standby'] * $paused;

        return intdiv($weighted + 30000, 60000);
    }

    public static function snapshot(User $user): array
    {
        $active = ReviewRun::where('active_owner', $user->id)->first();

        return ['enabled' => self::enabled(), 'budget' => config('review.budget'), 'spent' => $user->spent_micro,
            'reserved' => $active?->reserved_micro ?? 0, 'pending' => $active?->id, 'limit' => config('review.limit'),
            'estimate' => self::cost(config('review.rates'), config('review.limit'), config('review.limit') * 1000)];
    }
}
