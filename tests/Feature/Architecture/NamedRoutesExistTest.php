<?php

namespace Tests\Feature\Architecture;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class NamedRoutesExistTest extends TestCase
{
    /** A whole name: a parameter read from the request is not one. */
    private const CALL = '/(?:(?<![\w>:$])(?:to_)?route|redirect\(\)->route)\(\s*([\'"])([a-z0-9_.-]+)\1\s*[,)]/';

    /** Registered by an extension, or only until the installation is done. */
    private const ELSEWHERE = '/^(?:install|socialauth|admin\.gatekeeper)\./';

    protected function setUp(): void
    {
        putenv('DOMAIN_MANAGEMENT_ENABLED=true'); // feature flag read when routes are registered
        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        putenv('DOMAIN_MANAGEMENT_ENABLED');
    }

    public function test_every_route_named_by_the_application_is_registered(): void
    {
        $calls = 0;
        $unknown = [];
        foreach ([app_path(), resource_path('views'), resource_path('themes/default/views')] as $folder) {
            foreach (File::allFiles($folder) as $file) {
                preg_match_all(self::CALL, $file->getContents(), $matches);
                $calls += count($matches[2]);
                foreach ($matches[2] as $name) {
                    if (! Route::has($name) && ! preg_match(self::ELSEWHERE, $name)) {
                        $unknown[$name][] = $file->getRelativePathname();
                    }
                }
            }
        }

        $this->assertGreaterThan(500, $calls);
        $this->assertSame([], $unknown);
    }
}
