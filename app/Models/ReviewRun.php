<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ReviewRun extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['instructions', 'request_id', 'session_id', 'active_owner'];

    protected $casts = ['rates' => 'array', 'sampling' => 'array', 'media_valid' => 'boolean', 'valid' => 'boolean', 'early' => 'boolean', 'settled' => 'boolean', 'intervened' => 'boolean', 'ack' => 'boolean', 'sealed_at' => 'datetime'];

    public function clip()
    {
        return $this->belongsTo(Clip::class);
    }

    public function events()
    {
        return $this->hasMany(ReviewEvent::class)->orderBy('seq');
    }

    public function findings()
    {
        return $this->hasMany(Finding::class);
    }
}
