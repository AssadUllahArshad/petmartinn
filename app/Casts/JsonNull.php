<?php

namespace App\Casts;

use JsonSerializable;

/** A root JSON null is distinct from SQL NULL in nullable JSON columns. */
final class JsonNull implements JsonSerializable
{
    public function jsonSerialize(): mixed
    {
        return null;
    }
}
