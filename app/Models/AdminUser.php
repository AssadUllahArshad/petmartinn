<?php

namespace App\Models;

use Illuminate\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AdminUser extends LegacyModel implements \Illuminate\Contracts\Auth\Authenticatable
{
    use Authenticatable;
    use HasFactory;

    public function getAuthPasswordName(): string
    {
        return 'passwordHash';
    }

    public function getRememberTokenName(): string
    {
        return '';
    }

    protected $table = 'AdminUser';

    protected $primaryKey = 'id';

    public const CREATED_AT = 'createdAt';

    public const UPDATED_AT = 'updatedAt';

    protected $hidden = ['passwordHash'];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'createdAt' => 'immutable_datetime',
            'updatedAt' => 'immutable_datetime',
        ];
    }

    public function audits(): HasMany
    {
        return $this->hasMany(AuditLog::class, 'adminId', 'id');
    }
}
