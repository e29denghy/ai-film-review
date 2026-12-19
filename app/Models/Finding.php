<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Finding extends Model
{
    protected $guarded = ['id'];

    public function run()
    {
        return $this->belongsTo(ReviewRun::class, 'review_run_id');
    }

    public function paired()
    {
        return $this->belongsTo(Finding::class, 'paired_id');
    }
}
