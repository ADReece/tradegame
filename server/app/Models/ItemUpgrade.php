<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Gold a character has spent upgrading one item, and the highest +N announced for it. */
class ItemUpgrade extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['gold_spent' => 'integer', 'announced_plus' => 'integer'];
}
