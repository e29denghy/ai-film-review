<?php

return [
    'enabled' => filter_var(env('FILM_REVIEW_LIVE_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    'key' => env('OPENAI_API_KEY'),
    'model' => env('FILM_REVIEW_MODEL', 'gpt-live-1.2'),
    'budget' => (int) round((float) env('FILM_REVIEW_BUDGET_USD', 5) * 1_000_000),
    'limit' => min(3600, max(1, (int) env('FILM_REVIEW_SESSION_SECONDS', 180))),
    'rates' => [
        'video' => (int) env('FILM_REVIEW_VIDEO_MICRO', 70000),
        'audio' => (int) env('FILM_REVIEW_AUDIO_MICRO', 50000),
        'standby' => (int) env('FILM_REVIEW_STANDBY_MICRO', 20000),
    ],
];
