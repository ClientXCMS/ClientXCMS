<?php

namespace Tests\Fixtures;

use App\Models\Provisioning\Service;

class UnsavedService extends Service
{
    public function save(array $options = []): bool
    {
        return true;
    }
}
