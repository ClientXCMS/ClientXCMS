<?php

namespace Tests\Feature\Architecture;

use Illuminate\Support\Facades\File;
use PhpToken;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TestEnvironmentIsolationTest extends TestCase
{
    private const WRITES = '/(?<![\w>:$])putenv\s*\(|\$_(?:ENV|SERVER)\s*(?:\[[^\]]*\]\s*)*(?:\?\?|\.)?=(?![=>])|\bunset\s*\([^;]*\$_(?:ENV|SERVER)\b|\bgetRepository\s*\(\s*\)\s*->\s*(?:set|clear)\s*\(/';

    // The variables of a process are shared by every test it runs: setEnvValue() gives them back when the test ends.
    public function test_a_test_sets_a_variable_of_the_environment_through_the_test_case_only(): void
    {
        $files = collect(File::allFiles(base_path('tests')))
            ->filter(fn ($file) => $file->getExtension() === 'php' && $this->writes($file->getContents()))
            ->map(fn ($file) => $file->getRelativePathname());

        $this->assertSame(['TestCase.php'], $files->values()->all(), 'Use $this->setEnvValue($key, $value), or null to remove the variable.');
    }

    public function test_the_variables_set_by_a_test_are_given_back_as_they_were(): void
    {
        [$known, $partial, $missing] = ['TEST_ENV_KNOWN', 'TEST_ENV_PARTIAL', 'TEST_ENV_MISSING'];
        $this->setEnvValue($known, 'before');
        $this->setEnvValue($partial, 'before');
        $this->setEnvValue($partial, null);
        $before = [$this->read($known), $this->read($partial), $this->read($missing)];
        $this->assertSame([['before', 'before', 'before'], [false, null, null], [false, null, null]], $before);
        $test = new class('probe') extends TestCase
        {
            public function setValues(array $values): void
            {
                foreach ($values as $key => $value) {
                    $this->setEnvValue($key, $value);
                }
            }

            public function end(): void
            {
                $this->tearDown();
            }
        };

        $test->setValues([$known => 'first', $partial => '', $missing => 'first']);
        $test->setValues([$known => null, $missing => 'second']);

        $this->assertSame([[false, null, null], ['', '', ''], ['second', 'second', 'second']], [$this->read($known), $this->read($partial), $this->read($missing)]);
        $this->assertSame('second', env($missing));
        $test->end();
        $this->assertSame($before, [$this->read($known), $this->read($partial), $this->read($missing)]);
        $this->assertArrayNotHasKey($missing, $_ENV);
        $this->assertArrayNotHasKey($missing, $_SERVER);
    }

    #[DataProvider('statements')]
    public function test_a_write_to_the_environment_is_told_from_a_read(string $statement, bool $writes): void
    {
        $this->assertSame($writes, $this->writes('<?php '.$statement));
    }

    public static function statements(): array
    {
        return [
            'process' => ['putenv("KEY=value");', true],
            'process, qualified' => ['\putenv ($pair);', true],
            'array' => ['$_ENV["KEY"] = "value";', true],
            'array with a computed key' => ['$_SERVER[$key] = $value;', true],
            'default value' => ['$_ENV["KEY"] ??= "value";', true],
            'whole array' => ['$_ENV = [];', true],
            'removal' => ['unset($other, $_SERVER["KEY"]);', true],
            'repository' => ['Env::getRepository()->set("KEY", "value");', true],
            'helper of the test case' => ['$this->setEnvValue("KEY", "value");', false],
            'read' => ['$value = $_ENV["KEY"] ?? getenv("KEY");', false],
            'comparison' => ['return $_ENV["KEY"] === "value";', false],
            'pair of an array' => ['$pairs = [$_ENV["KEY"] => 1];', false],
            'text' => ['$code = "putenv(KEY)";', false],
            'comment' => ['// putenv("KEY=value");', false],
        ];
    }

    private function read(string $key): array
    {
        return [getenv($key), $_ENV[$key] ?? null, $_SERVER[$key] ?? null];
    }

    private function writes(string $source): bool
    {
        $code = '';
        foreach (PhpToken::tokenize($source) as $token) {
            $code .= $token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_COMMENT, T_DOC_COMMENT]) ? "''" : $token->text;
        }

        return preg_match(self::WRITES, $code) === 1;
    }
}
