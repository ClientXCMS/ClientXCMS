<?php

namespace Tests\Fixtures;

use App\Exceptions\ExtensionException;
use App\Extensions\ExtensionManager;
use Illuminate\Filesystem\Filesystem;

class UpdatedExtensionManager extends ExtensionManager
{
    /** @var array<string, array<string, string>> Files the new version writes, by "type/uuid" then relative path. */
    public array $newFiles = [];

    /** @var string[] Uuids whose download fails. */
    public array $unreachable = [];

    public function update(string $type, string $extension)
    {
        if (in_array($extension, $this->unreachable, true)) {
            throw new ExtensionException('Extension not found in the API');
        }
        $files = new Filesystem;
        foreach ($this->newFiles[$type.'/'.$extension] ?? [] as $path => $content) {
            $target = base_path($type.'/'.$extension.'/'.$path);
            $files->ensureDirectoryExists(dirname($target));
            $files->put($target, $content);
        }
    }
}
