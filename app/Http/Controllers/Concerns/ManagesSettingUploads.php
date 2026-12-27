<?php

/*
 * This file is part of the CLIENTXCMS project.
 * It is the property of the CLIENTXCMS association.
 *
 * This source code is released under the MIT License.
 * See the LICENSE file distributed with this source code.
 *
 * Year: 2025
 */

namespace App\Http\Controllers\Concerns;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

trait ManagesSettingUploads
{
    protected function deleteSettingUpload(?string $path): void
    {
        $path = $this->normalizeUploadPath($path);

        if ($path && Storage::exists($path)) {
            Storage::delete($path);
        }
    }

    protected function cleanupUnusedUploads(string|array $prefixes, string|array|null $keep = null, string $directory = 'public'): void
    {
        $prefixes = (array) $prefixes;
        $keep = collect((array) $keep)
            ->map(fn ($path) => $this->normalizeUploadPath($path))
            ->filter()
            ->all();

        foreach (Storage::files($directory) as $file) {
            if (in_array($file, $keep, true)) {
                continue;
            }

            $filename = basename($file);
            foreach ($prefixes as $prefix) {
                if ($this->matchesUploadPrefix($filename, $prefix)) {
                    Storage::delete($file);
                    break;
                }
            }
        }
    }

    private function normalizeUploadPath(?string $path): ?string
    {
        if (! $path) {
            return null;
        }

        $path = parse_url($path, PHP_URL_PATH) ?: $path;
        $path = ltrim($path, '/');

        if (Str::startsWith($path, 'storage/')) {
            return 'public/'.Str::after($path, 'storage/');
        }

        if (Str::startsWith($path, 'public/')) {
            return $path;
        }

        return 'public/'.$path;
    }

    private function matchesUploadPrefix(string $filename, string $prefix): bool
    {
        return Str::startsWith($filename, $prefix);
    }
}
