<?php

namespace App\Providers;

use App\Models\Clip;
use App\Models\Film;
use App\Models\Finding;
use App\Models\ReviewRun;
use App\Models\Version;
use App\Policies\ReviewPolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        foreach ([Film::class, Version::class, Clip::class, ReviewRun::class, Finding::class] as $class) {
            Gate::policy($class, ReviewPolicy::class);
        }
        if (app()->runningUnitTests()) {
            Http::preventStrayRequests();
        }
    }
}
