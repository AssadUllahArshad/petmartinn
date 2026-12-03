<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

class EvidenceSource extends LegacyModel
{
    protected $table = 'EvidenceSource';

    protected $primaryKey = 'id';

    public const CREATED_AT = 'createdAt';

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'retrievedAt' => 'immutable_datetime',
            'verifiedAt' => 'immutable_datetime',
            'createdAt' => 'immutable_datetime',
        ];
    }

    public function specs(): HasMany
    {
        return $this->hasMany(ProductSpec::class, 'sourceId', 'id');
    }
}
