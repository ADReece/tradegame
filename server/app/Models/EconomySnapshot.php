<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Hourly money supply and average levels, humans vs bots. */
class EconomySnapshot extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = ['taken_at' => 'datetime'];
}
