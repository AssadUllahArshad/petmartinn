<?php

namespace App\Models;

use LogicException;

/** Composite join mutations must constrain every key through the query builder. */
abstract class LegacyCompositeModel extends LegacyModel
{
    public $timestamps = false;

    public function save(array $options = []): bool
    {
        throw new LogicException('Use an explicit query with every composite key column.');
    }

    public function delete(): ?bool
    {
        throw new LogicException('Use an explicit query with every composite key column.');
    }
}
