<?php

namespace App\Models\Concerns;

use App\Support\ApiSerializer;

/**
 * Shared behaviour for domain records that use string identifiers and are
 * serialised to the camelCase shape expected by the Vue client.
 */
trait ApiModel
{
    public function getIncrementing(): bool
    {
        return false;
    }

    public function getKeyType(): string
    {
        return 'string';
    }

    public function toApiArray(): array
    {
        return ApiSerializer::camelize($this->toArray());
    }
}
