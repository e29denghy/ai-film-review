<?php

namespace App\Providers;

use App\Models\{Film,Version,Clip,ReviewRun,Finding};
use App\Policies\ReviewPolicy;
use Illuminate\Support\Facades\{Gate,Http};
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
 public function boot():void {
  foreach([Film::class,Version::class,Clip::class,ReviewRun::class,Finding::class] as $class) Gate::policy($class, ReviewPolicy::class);
  if(app()->runningUnitTests()) Http::preventStrayRequests();
 }
}
