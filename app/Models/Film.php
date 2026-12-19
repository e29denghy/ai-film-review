<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Film extends Model
{
    protected $guarded = ['id'];

    public function versions()
    {
        return $this->hasMany(Version::class);
    }
}
