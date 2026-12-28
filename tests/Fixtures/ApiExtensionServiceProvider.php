<?php

namespace Tests\Fixtures;

use App\Extensions\BaseAddonServiceProvider;
use App\Http\Middleware\WithoutCredentials;
use Illuminate\Support\Facades\Route;

// Each route is declared the way an extension does it. The provider says nothing about credentials: it stands for an existing extension.
class ApiExtensionServiceProvider extends BaseAddonServiceProvider
{
    public const PATH = 'probe-silent';

    public const ANSWER = ['name' => 'vm-12', 'password' => 'kept-out-1', 'disks' => [['size' => 20, 'access_token' => 'kept-out-2']], 'password_expires' => false];

    public function boot(): void
    {
        $answer = fn () => response()->json(self::ANSWER);
        Route::middleware('api')->prefix('api/application/'.static::PATH)->group(function () use ($answer) {
            Route::get('show', $answer);
            Route::post('show', $answer);
            Route::get('plain', fn () => response()->json(['name' => 'vm-12']));
            Route::get('refused', fn () => response()->json(self::ANSWER, 403));
            Route::get('key', $answer)->withoutMiddleware(WithoutCredentials::class);
        });
        Route::get('api/client/'.static::PATH.'/ungrouped', $answer);
        Route::middleware('api')->get(static::PATH.'/elsewhere', $answer);
        Route::middleware('web')->get(static::PATH.'/page', $answer);
    }
}
