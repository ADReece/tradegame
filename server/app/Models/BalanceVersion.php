<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A set of balance overrides (dot paths under config game.*): a draft, or a published version. */
class BalanceVersion extends Model
{
    public const DRAFT = 'draft';

    public const PUBLISHED = 'published';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['overrides' => 'array', 'published_at' => 'datetime'];
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
