<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Version extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['hypotheses'];

    public function film()
    {
        return $this->belongsTo(Film::class);
    }

    public function clips()
    {
        return $this->hasMany(Clip::class);
    }

    public function runs()
    {
        return $this->hasManyThrough(ReviewRun::class, Clip::class);
    }
}
