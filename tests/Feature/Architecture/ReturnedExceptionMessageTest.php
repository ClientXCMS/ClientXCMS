<?php

namespace Tests\Feature\Architecture;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

class ReturnedExceptionMessageTest extends TestCase
{
    /**
     * Files of the HTTP layer that still use the message of an exception outside the log, with their number of lines.
     * This list only gets shorter: a new failure goes through report_failure().
     */
    private const ALLOWED = [
        // A reason written for the person who reads it: validation, business rule, missing configuration.
        'Http/Controllers/Admin/Auth/AuthenticatedSessionController.php' => 2,
        'Http/Controllers/Auth/AuthenticatedSessionController.php' => 2,
        'Http/Controllers/Front/ProfileController.php' => 1,
        'Http/Controllers/Api/Client/ProfileController.php' => 1,
        'Http/Controllers/Api/Customers/CustomerController.php' => 1,
        'Http/Controllers/Admin/Billing/InvoiceController.php' => 1,
        'Http/Controllers/Admin/Store/GatewayController.php' => 1,
        'Http/Controllers/Admin/Security/LicenseController.php' => 2,
        'Http/Controllers/Admin/Security/UpdateController.php' => 1,
        'DTO/Admin/MassActionDTO.php' => 1,
        // Two reasons written for the staff: a missing configuration and a renewal rule.
        'Http/Controllers/Admin/Provisioning/ServiceController.php' => 2,
        // One reason, and the result of a connection test the staff asked for.
        'Http/Controllers/Admin/Provisioning/ServerController.php' => 2,
        'Http/Controllers/Api/Provisioning/ServerController.php' => 2,
        'Http/Controllers/Admin/Settings/SettingsCoreController.php' => 1,
        // The detail is added in debug mode only.
        'Http/Controllers/Admin/Settings/SettingsExtensionController.php' => 2,
        // Kept for the staff dashboard.
        'Http/Controllers/Front/SubUserController.php' => 1,
        'Http/Middleware/LicenseMiddleware.php' => 1,
    ];

    public function test_no_other_failure_hands_back_the_message_of_its_exception(): void
    {
        $found = [];
        foreach (['Http', 'DTO'] as $directory) {
            foreach (File::allFiles(app_path($directory)) as $file) {
                $lines = preg_grep('/getMessage\(\)/', file($file->getPathname()));
                $returned = count(preg_grep('/logger\(\)|Log::|\'exception\' =>/', $lines, PREG_GREP_INVERT));
                if ($returned > 0) {
                    $found[$directory.'/'.$file->getRelativePathname()] = $returned;
                }
            }
        }
        $allowed = self::ALLOWED;
        ksort($allowed);
        ksort($found);

        $this->assertSame($allowed, $found, 'Show report_failure($e) ?? a translated message instead of the message of the exception. When a line is gone, lower its number here.');
    }

    public function test_nothing_stops_a_request_abruptly(): void
    {
        $found = [];
        foreach (File::allFiles(app_path()) as $file) {
            foreach (\PhpToken::tokenize($file->getContents()) as $token) {
                if ($token->is(T_EXIT)) {
                    $found[] = $file->getRelativePathname().':'.$token->line;
                }
            }
        }

        $this->assertSame([], $found, 'Raise an exception, or go on without what is missing: exit and die skip the error page and the log.');
    }
}
