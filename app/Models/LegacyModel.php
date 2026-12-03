<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

abstract class LegacyModel extends Model
{
    use HasFactory;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected $guarded = ['*'];

    public const CREATED_AT = 'createdAt';

    public const UPDATED_AT = 'updatedAt';

    protected static function booted(): void
    {
        static::updating(function (Model $model): void {
            $column = $model->getUpdatedAtColumn();
            if (! $model->usesTimestamps() || ! $column || $model->isDirty($column) || ! $model->getRawOriginal($column)) {
                return;
            }
            $previous = $model->asDateTime($model->getRawOriginal($column));
            $now = $model->freshTimestamp();
            $previousMs = $previous->getTimestamp() * 1000 + (int) $previous->format('v');
            $nowMs = $now->getTimestamp() * 1000 + (int) $now->format('v');
            if ($nowMs <= $previousMs) {
                $model->setUpdatedAt($previous->copy()->addMillisecond());
            }
        });
        static::creating(function (Model $model): void {
            if ($model->getKeyName() === 'id' && ! $model->getKey()) {
                $model->setAttribute('id', 'c'.bin2hex(random_bytes(12)));
            }
        });
    }
}
