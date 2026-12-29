<?php

namespace Tests\Fixtures;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\RetrievesMultipleKeys;
use Illuminate\Contracts\Cache\Store;

/** A cache driver that cannot lock, like apc. */
class LocklessCacheStore implements Store
{
    use RetrievesMultipleKeys;

    private ArrayStore $store;

    public function __construct()
    {
        $this->store = new ArrayStore;
    }

    public function get($key)
    {
        return $this->store->get($key);
    }

    public function put($key, $value, $seconds)
    {
        return $this->store->put($key, $value, $seconds);
    }

    public function increment($key, $value = 1)
    {
        return $this->store->increment($key, $value);
    }

    public function decrement($key, $value = 1)
    {
        return $this->store->decrement($key, $value);
    }

    public function forever($key, $value)
    {
        return $this->store->forever($key, $value);
    }

    public function forget($key)
    {
        return $this->store->forget($key);
    }

    public function flush()
    {
        return $this->store->flush();
    }

    public function getPrefix()
    {
        return '';
    }
}
