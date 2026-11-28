<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withBroadcasting(
        __DIR__.'/../routes/channels.php',
        [
            'prefix' => 'api',
            'middleware' => ['api', 'auth:sanctum', 'active'],
        ]
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->statefulApi();
        $middleware->alias([
            'guest.api' => \App\Http\Middleware\EnsureGuestApi::class,
            'active' => \App\Http\Middleware\EnsureUserIsActive::class,
            'role' => \App\Http\Middleware\EnsureRole::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $isChatConversationRequest = function (\Illuminate\Http\Request $request): bool {
            return $request->is('api/chat/conversations/*') && ! $request->is('api/chat/conversations/requests-count');
        };

        $chatNotFoundResponse = function () {
            return response()->json([
                'message' => 'Cuộc trò chuyện không tồn tại hoặc bạn không có quyền truy cập.',
            ], 404);
        };

        $exceptions->render(function (\Illuminate\Auth\Access\AuthorizationException $e, \Illuminate\Http\Request $request) use ($isChatConversationRequest, $chatNotFoundResponse) {
            if ($isChatConversationRequest($request)) {
                return $chatNotFoundResponse();
            }
        });

        $exceptions->render(function (\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException $e, \Illuminate\Http\Request $request) use ($isChatConversationRequest, $chatNotFoundResponse) {
            if ($isChatConversationRequest($request)) {
                return $chatNotFoundResponse();
            }
        });

        $exceptions->render(function (\Illuminate\Database\Eloquent\ModelNotFoundException $e, \Illuminate\Http\Request $request) use ($isChatConversationRequest, $chatNotFoundResponse) {
            if ($isChatConversationRequest($request)) {
                return $chatNotFoundResponse();
            }
        });

        $exceptions->render(function (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException $e, \Illuminate\Http\Request $request) use ($isChatConversationRequest, $chatNotFoundResponse) {
            if ($isChatConversationRequest($request)) {
                return $chatNotFoundResponse();
            }
        });

        $exceptions->render(function (\Throwable $e, \Illuminate\Http\Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                if ($e instanceof \Illuminate\Validation\ValidationException
                    || $e instanceof \Illuminate\Auth\AuthenticationException
                    || $e instanceof \Illuminate\Auth\Access\AuthorizationException
                    || $e instanceof \Illuminate\Database\Eloquent\ModelNotFoundException
                    || ($e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface && $e->getStatusCode() < 500)
                ) {
                    return null;
                }

                $errorRef = 'ERR-'.strtoupper(substr(md5(uniqid((string) mt_rand(), true)), 0, 8));

                \Illuminate\Support\Facades\Log::error("[{$errorRef}] {$e->getMessage()}", [
                    'error_reference' => $errorRef,
                    'exception' => get_class($e),
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                    'url' => $request->fullUrl(),
                ]);

                return response()->json([
                    'message' => 'Đã xảy ra lỗi trong quá trình xử lý hệ thống. Vui lòng thử lại sau hoặc gửi phản hồi kèm mã tham chiếu.',
                    'error_reference' => $errorRef,
                ], 500, [
                    'X-Error-Reference' => $errorRef,
                ]);
            }
        });
    })->create();
