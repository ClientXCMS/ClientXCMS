<?php

namespace Tests\Feature\Architecture;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class TranslationKeysExistTest extends TestCase
{
    /** A whole key: one completed by a variable, or that belongs to an extension, is not read. */
    private const CALL = '/(?:\b(?:__|trans|trans_choice)|@lang)\(\s*([\'"])([a-z0-9_-]+(?:\.[A-Za-z0-9_-]+)+)\1\s*[,)]/';

    public function test_every_key_called_by_the_application_exists_in_french(): void
    {
        $texts = [];
        foreach (File::files(lang_path('fr')) as $file) {
            $texts[$file->getFilenameWithoutExtension()] = require $file->getPathname();
        }

        $calls = 0;
        $missing = [];
        foreach ([app_path(), resource_path('views'), resource_path('themes/default/views')] as $folder) {
            foreach (File::allFiles($folder) as $file) {
                preg_match_all(self::CALL, $file->getContents(), $matches);
                $calls += count($matches[2]);
                foreach ($matches[2] as $key) {
                    if (! Arr::has($texts, $key)) {
                        $missing[$key][] = $file->getRelativePathname();
                    }
                }
            }
        }

        $this->assertGreaterThan(2000, $calls);
        $this->assertSame([], $missing);
    }
}
