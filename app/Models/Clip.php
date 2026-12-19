<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Clip extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['synthetic' => 'boolean'];

    public function version()
    {
        return $this->belongsTo(Version::class);
    }

    public function runs()
    {
        return $this->hasMany(ReviewRun::class);
    }
}
