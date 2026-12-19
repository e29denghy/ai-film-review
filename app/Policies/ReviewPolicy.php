<?php

namespace App\Policies;

use App\Models\Clip;
use App\Models\Film;
use App\Models\Finding;
use App\Models\ReviewRun;
use App\Models\User;
use App\Models\Version;

class ReviewPolicy
{
    public function access(User $user, Film|Version|Clip|ReviewRun|Finding $resource): bool
    {
        $film = match (true) {
            $resource instanceof Film => $resource,
            $resource instanceof Version => $resource->film,
            $resource instanceof Clip => $resource->version->film,
            $resource instanceof ReviewRun => $resource->clip->version->film,
            $resource instanceof Finding => $resource->run->clip->version->film,
        };

        return $user->id === $film->user_id;
    }
}
