<?php

namespace Tests\Fixtures;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controllers\HasMiddleware;

class InlineMiddlewareController implements HasMiddleware
{
    public static function middleware(): array
    {
        return [fn ($request, $next) => $next($request)];
    }

    public function __invoke(): JsonResponse
    {
        return response()->json(['ok' => true]);
    }
}
