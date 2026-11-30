<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GoldOrder extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['paid_at' => 'datetime'];
    }
}
