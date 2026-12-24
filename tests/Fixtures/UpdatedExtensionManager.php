<?php

namespace Tests\Fixtures;

use App\Extensions\ExtensionManager;
use Illuminate\Filesystem\Filesystem;

class UpdatedExtensionManager extends ExtensionManager
{
    /** @var array<string, array<string, string>> Files the new version writes, by "type/uuid" then relative path. */
    public array $newFiles = [];

    public function update(string $type, string $extension)
    {
        $files = new Filesystem;
        foreach ($this->newFiles[$type.'/'.$extension] ?? [] as $path => $content) {
            $target = base_path($type.'/'.$extension.'/'.$path);
            $files->ensureDirectoryExists(dirname($target));
            $files->put($target, $content);
        }
    }
}
