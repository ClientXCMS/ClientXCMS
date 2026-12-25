<?php

namespace App\Support;

use App\DTO\Store\ProductDataDTO;
use App\Models\Store\Product;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * Order form of a product, filled with the answers already saved: a chosen password is not
 * written in it, and the field sent back empty keeps it.
 */
final class OrderForm
{
    /**
     * @param  array<string, mixed>  $saved
     * @param  array<string, mixed>  $context  added to the saved answers for the product type
     */
    public static function render(Product $product, array $saved, array $context = []): View|string
    {
        $shown = self::withoutPasswords($saved);
        $form = $product->productType()->data($product)->render(new ProductDataDTO($product, $shown + $context, [], []));

        return $shown === $saved ? $form : view('shared/order-form', ['form' => $form]);
    }

    /**
     * Request input where every password sent empty holds the saved one, ready to be validated.
     * The request itself is left as sent: its input goes to the session when a form is rejected.
     *
     * @param  array<string, mixed>  $saved
     * @return array<string, mixed>
     */
    public static function input(Request $request, array $saved): array
    {
        $input = $request->all();
        $handler = app(ExceptionHandler::class);
        if ($handler instanceof Handler) {
            $handler->dontFlash(array_filter(array_keys(Arr::dot($input)), fn ($path) => self::isPassword(Str::afterLast($path, '.'))));
        }

        return self::keepPasswords($input, $saved);
    }

    private static function keepPasswords(array $input, array $saved): array
    {
        foreach (array_intersect_key($saved, $input) as $name => $value) {
            if (is_array($value) && is_array($input[$name])) {
                $input[$name] = self::keepPasswords($input[$name], $value);
            } elseif (self::isPassword($name) && blank($input[$name])) {
                $input[$name] = $value;
            }
        }

        return $input;
    }

    private static function withoutPasswords(array $data): array
    {
        foreach ($data as $name => $value) {
            if (is_array($value)) {
                $data[$name] = self::withoutPasswords($value);
            } elseif (self::isPassword($name) && filled($value)) {
                unset($data[$name]);
            }
        }

        return $data;
    }

    private static function isPassword(int|string $name): bool
    {
        return preg_match('/passw|passphrase|rootpass/i', (string) $name) === 1;
    }
}
