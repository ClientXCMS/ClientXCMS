<?php

/*
 * This file is part of the CLIENTXCMS project.
 * It is the property of the CLIENTXCMS association.
 *
 * Personal and non-commercial use of this source code is permitted.
 * However, any use in a project that generates profit (directly or indirectly),
 * or any reuse for commercial purposes, requires prior authorization from CLIENTXCMS.
 *
 * To request permission or for more information, please contact our support:
 * https://clientxcms.com/client/support
 *
 * Learn more about CLIENTXCMS License at:
 * https://clientxcms.com/eula
 *
 * Year: 2025
 */

namespace App\Exceptions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\ViewException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Mailer\Exception\TransportException;
use Throwable;

class Handler extends ExceptionHandler
{
    private const RENDERED_STATUSES = [401, 403, 404, 419, 422, 429, 500, 503];

    private const CLIENT_API_NOT_FOUND = [
        'invoice' => 'client.invoices.not_found',
        'service' => 'provisioning.services.not_found',
        'ticket' => 'helpdesk.support.not_found',
    ];

    /**
     * The list of the inputs that are never flashed to the session on validation exceptions.
     *
     * @var array<int, string>
     */
    protected $dontFlash = [
        'client_secret',
        'current_password',
        'currentpassword',
        'currentpassword_sq',
        'password',
        'password_confirmation',
        'setup_secret',
    ];

    protected $dontReport = [
        TransportException::class,
    ];

    /**
     * Register the exception handling callbacks for the application.
     */
    public function register(): void
    {
        $this->reportable(function (Throwable $e) {
            if (app()->bound('sentry')) {
                app('sentry')->captureException($e);
            }
        });
    }

    public function render($request, Throwable $exception)
    {
        // Let Laravel turn validation failures into redirects (or 422 JSON
        // responses) before the generic branded 500-page handling below.
        if ($exception instanceof ValidationException) {
            return parent::render($request, $exception);
        }

        // A resource that is refused as not found answers exactly like one that does not exist.
        if ($exception instanceof AuthorizationException && $exception->status() === 404) {
            $exception = new NotFoundHttpException(previous: $exception);
        }
        if ($exception instanceof NotFoundHttpException && ($error = $this->clientApiError($request)) !== null) {
            return response()->json(['error' => $error], 404);
        }

        if ($exception instanceof ThrottleRequestsException && $request->routeIs('front.profile.export')) {
            $retryAfter = max(1, (int) ($exception->getHeaders()['Retry-After'] ?? 60));

            return redirect()->to(route('front.profile.index').'#pane-export')
                ->with('error', __('client.gdpr.export.throttled', [
                    'minutes' => (int) ceil($retryAfter / 60),
                ]));
        }

        if ($exception instanceof ViewException && \Str::contains($exception->getMessage(), 'Vite manifest not found at')) {
            return response("Vite manifest not found. Please execute 'npm install && npm run build'", 404);
        }
        $response = parent::render($request, $exception);
        $status = $response->getStatusCode();
        $canRenderBrandedPage = in_array($status, self::RENDERED_STATUSES, true)
            && ! $request->expectsJson()
            && ($this->isHttpException($exception) || ! config('app.debug'));

        if ($canRenderBrandedPage) {
            try {
                $data = [
                    'exception' => $exception,
                    'statusCode' => $status,
                ];

                if ($view = $this->errorView($request, $status, $data)) {
                    return response($view, $status);
                }

                return response()->view('errors.'.$status, $data, $status);
            } catch (\Throwable $renderError) {
                logger()->warning('Unable to render the branded error page.', [
                    'status' => $status,
                    'error' => $renderError->getMessage(),
                ]);
            }
        }

        return $response;
    }

    private function clientApiError($request): ?string
    {
        $resource = $request->is('api/client/*') ? array_key_first($request->route()?->originalParameters() ?? []) : null;

        return isset(self::CLIENT_API_NOT_FOUND[$resource]) ? __(self::CLIENT_API_NOT_FOUND[$resource]) : null;
    }

    private function errorView($request, int $status, array $data): mixed
    {
        if ($this->isAdminRequest($request) && view()->exists('admin.errors.'.$status)) {
            return view('admin.errors.'.$status, $data);
        }

        if ($this->isAdminRequest($request)) {
            return null;
        }

        if ($status === 404) {
            $defaultThemeView = resource_path('themes/default/views/errors/404.blade.php');

            if (File::isFile($defaultThemeView)) {
                return view()->file($defaultThemeView, $data);
            }
        }

        $themeView = app('theme')->themePath("views/errors/{$status}.blade.php");

        return $themeView && File::isFile($themeView)
            ? view()->file($themeView, $data)
            : null;
    }

    private function isAdminRequest($request): bool
    {
        if ($request->routeIs('admin.*')) {
            return true;
        }

        try {
            return $request->is(admin_prefix('*'));
        } catch (\Throwable) {
            return false;
        }
    }

    public function report(Throwable $exception)
    {
        parent::report(self::withoutQueryValues($exception));
    }

    /**
     * Keep the query and the error code of a database failure in its messages, without the values of the query.
     */
    public static function withoutQueryValues(Throwable $exception): Throwable
    {
        $messages = [];
        for ($failure = $exception; $failure !== null; $failure = $failure->getPrevious()) {
            if ($failure instanceof QueryException) {
                // The database server quotes the values it refuses: its text is kept up to the first quote.
                $refusal = (string) $failure->getPrevious()?->getMessage();
                $known = strcspn($refusal, '\'"');
                $messages[$refusal] = $known === strlen($refusal) ? $refusal : substr($refusal, 0, $known).SentryEventScrubber::FILTERED;
                $messages[Str::replaceArray('?', $failure->getBindings(), $failure->getSql())] = $failure->getSql();
            }
        }
        for ($failure = $messages === [] ? null : $exception; $failure !== null; $failure = $failure->getPrevious()) {
            $message = new \ReflectionProperty($failure instanceof \Error ? \Error::class : \Exception::class, 'message');
            $message->setValue($failure, strtr($failure->getMessage(), $messages));
        }

        return $exception;
    }
}
