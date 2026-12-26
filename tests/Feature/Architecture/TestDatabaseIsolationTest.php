<?php

namespace Tests\Feature\Architecture;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use PhpToken;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TestDatabaseIsolationTest extends TestCase
{
    private const ISOLATION = [RefreshDatabase::class, DatabaseTransactions::class, DatabaseTruncation::class];

    private const WRITES = '/->(performAdminAction|performAction|create\w*Model|createAdminWithPermissions|createCoupon|createSubUser|createBasketForCustomer|seed|insert|insertGetId|firstOrCreate|updateOrCreate)\(|::(factory|updateSettings|insert|firstOrCreate|updateOrCreate)\(|\bRuntimeEnvironment::put\(|(?<![\w$\\\\])(?!\w*Request::|Schema::)[\w\\\\]+::create\(/';

    // A request of a visitor is enough to open a basket. The methods allowed before the verb are those that prepare a request.
    private const REQUESTS = '/\$this(?:\s*->\s*(?:with\w*|actingAs\w*|be|from\w*|followingRedirects|disableCookieEncryption|flushHeaders|flushSession)\s*(\((?:[^()]++|(?1))*+\)))*+\s*->\s*(?:(?:get|post|put|patch|delete|options)(?:Json)?|head|json|call)\s*\(/';

    /** Test classes that write without one of these traits, each with its reason. */
    private const EXCEPTIONS = [
        'Tests\Feature\Architecture\EnvironmentFileRestoreTest' => 'writes a key kept in the environment file, which belongs to the test',
        'Tests\Unit\Services\Billing\FiscalProfilePersistenceTest' => 'writes to an in-memory database that leaves with the test',
    ];

    public function test_each_test_class_that_writes_to_the_database_undoes_it(): void
    {
        $unprotected = collect([...File::allFiles(base_path('tests/Feature')), ...File::allFiles(base_path('tests/Unit'))])
            ->filter(fn ($file) => str_ends_with($file->getFilename(), 'Test.php') && $this->writes($file->getContents()))
            ->map(fn ($file) => 'Tests\\'.str_replace('/', '\\', substr($file->getPathname(), strlen(base_path('tests/')), -4)))
            ->reject(fn (string $class) => array_intersect(self::ISOLATION, class_uses_recursive($class)) !== []);

        $this->assertEqualsCanonicalizing(array_keys(self::EXCEPTIONS), $unprotected->values()->all());
    }

    // This hook runs before the transaction of the test: what it writes stays for every test that follows.
    public function test_no_test_writes_before_its_transaction_starts(): void
    {
        $files = collect(File::allFiles(base_path('tests')))
            ->filter(fn ($file) => preg_match('/function\s+beforeRefreshingDatabase\b/', $file->getContents()) === 1)
            ->map(fn ($file) => $file->getRelativePathname());

        $this->assertSame([], $files->values()->all());
    }

    #[DataProvider('statements')]
    public function test_a_write_is_told_from_a_call_that_only_looks_like_one(string $statement, bool $writes): void
    {
        $this->assertSame($writes, $this->writes('<?php '.$statement));
    }

    public static function statements(): array
    {
        return [
            'staff request' => ['$this->performAdminAction("GET", "/");', true],
            'API request' => ['$this->performAction("GET", "/");', true],
            'model helper' => ['$this->createProductModel();', true],
            'factory' => ['Customer::factory()->create();', true],
            'model' => ['Role::create([]);', true],
            'model with its namespace' => ['\App\Models\Admin\Role::create([]);', true],
            'settings' => ['Setting::updateSettings([]);', true],
            'settings read as environment values' => ['RuntimeEnvironment::put([]);', true],
            'page' => ['$this->get("/");', true],
            'page, once the request is prepared' => ['$this->actingAs($this->user(1), "web")->withSession(["key" => time()])
                ->put("/", ["name" => trim("x")]);', true],
            'page asked in JSON' => ['$response = $this->from("/")->deleteJson("/");', true],
            'page of any verb' => ['$this->call("GET", "/");', true],
            'session of the test' => ['$this->app["session.store"]->put("key", 1);', false],
            'helper that is not a request' => ['$this->catalog()->call("row");', false],
            'reader of another object' => ['$registry->get("local");', false],
            'route of the test' => ['Route::get("/", fn () => null);', false],
            'closure bound to an object' => ['(function () { return $this->name; })->call($manager);', false],
            'HTTP request object' => ['StoreProductRequest::create("/");', false],
            'table definition' => ['Schema::create("probe", fn () => null);', false],
            'name of a call in a text' => ['str_contains($source, "Setting::updateSettings(");', false],
            'name of a call in a comment' => ['// Role::create([])', false],
        ];
    }

    private function writes(string $source): bool
    {
        $code = '';
        foreach (PhpToken::tokenize($source) as $token) {
            $code .= $token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_COMMENT, T_DOC_COMMENT]) ? "''" : $token->text;
        }

        $found = preg_match(self::WRITES, $code) ?: preg_match(self::REQUESTS, $code);
        $this->assertNotFalse($found, preg_last_error_msg());

        return $found === 1;
    }
}
