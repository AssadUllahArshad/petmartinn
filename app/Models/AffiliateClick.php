<?php

namespace App\Models;

use App\Casts\PostgresTextArray;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AffiliateClick extends LegacyModel
{
    protected $table = 'AffiliateClick';

    protected $primaryKey = 'id';

    public const CREATED_AT = 'createdAt';

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'categoryNames' => PostgresTextArray::class,
            'createdAt' => 'immutable_datetime',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'productId', 'id');
    }

    public function content(): BelongsTo
    {
        return $this->belongsTo(Content::class, 'contentId', 'id');
    }
}
