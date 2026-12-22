<?php

use App\Http\Middleware\ApiHeaders;
use App\Http\Middleware\OptionalAuthentication;
use App\Http\Middleware\RoleMiddleware;
use App\Support\ApiResponse;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\PackageManifest;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

if (PHP_OS_FAMILY === 'Windows') {
    require_once __DIR__.'/windows-cache-compat.php';
}

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->statefulApi();
        $middleware->appendToGroup('api', ApiHeaders::class);
        $middleware->alias(['role' => RoleMiddleware::class, 'auth.optional' => OptionalAuthentication::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request, Throwable $error) => $request->is('api/*', 'sanctum/*') || $request->expectsJson());
        $exceptions->render(function (Throwable $error, Request $request) {
            if (! $request->is('api/*', 'sanctum/*') && ! $request->expectsJson()) {
                return null;
            }
            if ($error instanceof ValidationException) {
                return ApiResponse::error('Проверьте заполненные поля.', 422, $error->errors());
            }
            $status = match (true) {
                $error instanceof AuthenticationException => 401,
                $error instanceof AuthorizationException => 403,
                $error instanceof ModelNotFoundException => 404,
                $error instanceof TokenMismatchException => 419,
                $error instanceof HttpExceptionInterface => $error->getStatusCode(),
                default => 500,
            };
            $message = match ($status) {
                401 => 'Необходимо войти в аккаунт.',
                403 => 'У вас нет прав на это действие.',
                404 => 'Объект не найден или недоступен.',
                409 => 'Действие конфликтует с текущим состоянием или уже выполнено.',
                419 => 'Сессия формы истекла. Обновите CSRF-токен и повторите действие.',
                429 => 'Слишком много запросов. Повторите позже.',
                default => 'Не удалось выполнить запрос. Попробуйте позже.',
            };
            $response = ApiResponse::error($message, $status);
            if ($error instanceof HttpExceptionInterface) {
                $response->withHeaders($error->getHeaders());
            }
            return $response;
        });
        // Never log request bodies, SQL bindings, password-reset URLs or tokens.
        $exceptions->report(function (Throwable $error) {
            if (! $error instanceof HttpExceptionInterface && ! $error instanceof ValidationException && ! $error instanceof AuthenticationException && ! $error instanceof AuthorizationException) {
                logger()->error('Unhandled backend exception', [
                    'exception_type' => get_class($error),
                    'trace' => array_map(fn ($frame) => array_intersect_key($frame, array_flip(['file', 'line', 'class', 'function'])), array_slice($error->getTrace(), 0, 8)),
                ]);
            }
            return false;
        });
    })->create();

return $app;
