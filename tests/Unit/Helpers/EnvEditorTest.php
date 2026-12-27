<?php

namespace Tests\Unit\Helpers;

use App\Helpers\EnvEditor;
use Dotenv\Dotenv;
use Tests\TestCase;

class EnvEditorTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->file = tempnam(sys_get_temp_dir(), 'env-editor-');
        file_put_contents($this->file, "APP_NAME=shop\nMAIL_FROM_NAME=shop\nMAIL_HOST=smtp.shop.example\n");
    }

    protected function tearDown(): void
    {
        unlink($this->file);
        parent::tearDown();
    }

    public function test_a_value_is_read_back_as_it_was_typed(): void
    {
        foreach (['shop', 'My shop', 'My "best" shop', 'Shop #1', "L'été", 'a\\b', 'a=b', '5 $', '${APP_NAME}', '$2y$10$abc', ''] as $value) {
            EnvEditor::updateEnv(['MAIL_FROM_NAME' => $value], $this->file);

            $this->assertSame(['APP_NAME' => 'shop', 'MAIL_FROM_NAME' => $value, 'MAIL_HOST' => 'smtp.shop.example'], Dotenv::parse(file_get_contents($this->file)));
        }
    }

    public function test_a_value_holds_on_one_line(): void
    {
        $before = file_get_contents($this->file);
        foreach (["shop\nMAIL_HOST=other", "shop\rother"] as $value) {
            try {
                EnvEditor::updateEnv(['MAIL_FROM_NAME' => $value], $this->file);
                $this->fail('The value should be refused.');
            } catch (\InvalidArgumentException) {
                $this->assertSame($before, file_get_contents($this->file));
            }
        }
    }

    public function test_booleans_numbers_and_null_are_written_as_text(): void
    {
        EnvEditor::updateEnv(['A' => true, 'B' => false, 'C' => 465, 'D' => null], $this->file);

        $this->assertSame(['A' => 'true', 'B' => 'false', 'C' => '465', 'D' => ''], array_slice(Dotenv::parse(file_get_contents($this->file)), 3));
    }
}
