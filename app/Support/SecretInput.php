<?php

namespace App\Support;

use App\Models\Admin\Setting;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Http\Request;

/**
 * Server side of the "savedSecret" password field: the page never carries the saved value,
 * so an empty field keeps it, a filled one replaces it, and the ticked box removes it.
 */
final class SecretInput
{
    public const CLEAR = 'clear_secrets';

    /**
     * Request input where every empty secret holds its saved value, ready to be validated.
     * The request itself is left as sent: its input goes to the session when a form is rejected.
     *
     * @param  array<string, mixed>  $saved  field name => saved value
     * @return array<string, mixed>
     */
    public static function fill(Request $request, array $saved): array
    {
        self::neverFlash(array_keys($saved));

        $input = $request->all();
        $cleared = (array) $request->input(self::CLEAR, []);
        foreach ($saved as $field => $value) {
            if (blank($input[$field] ?? null)) {
                $input[$field] = blank($value) || in_array($field, $cleared, true) ? null : (string) $value;
            }
        }

        return $input;
    }

    /** @param  array<int, string>  $names  fields left out of the session when a form is rejected, nested ones with dots */
    public static function neverFlash(array $names): void
    {
        $handler = app(ExceptionHandler::class);
        if ($handler instanceof Handler) {
            $handler->dontFlash($names);
        }
    }

    /**
     * Same as fill(), for fields named after the setting that stores them.
     *
     * @param  list<string>  $names
     * @return array<string, mixed>
     */
    public static function fillSettings(Request $request, array $names): array
    {
        // Read from the table: setting() turns a value made of digits into a number.
        $saved = Setting::whereIn('name', $names)->get()->pluck('value', 'name')->all();

        return self::fill($request, $saved + array_fill_keys($names, null));
    }
}
