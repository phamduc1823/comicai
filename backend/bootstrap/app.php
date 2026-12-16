<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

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
        $middleware->trustProxies(
            headers: Request::HEADER_X_FORWARDED_FOR |
                Request::HEADER_X_FORWARDED_HOST |
                Request::HEADER_X_FORWARDED_PORT |
                Request::HEADER_X_FORWARDED_PROTO
        );
        $middleware->prependToGroup('api', \App\Http\Middleware\RequestIdMiddleware::class);
        $middleware->prependToPriorityList(
            [
                \Illuminate\Routing\Middleware\ThrottleRequests::class,
                \Illuminate\Routing\Middleware\ThrottleRequestsWithRedis::class,
                \Illuminate\Auth\Middleware\Authenticate::class,
                \App\Http\Middleware\EnsureUserIsActive::class,
                \App\Http\Middleware\EnsureRole::class,
            ],
            \App\Http\Middleware\RequestIdMiddleware::class
        );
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
                $requestId = \App\Http\Middleware\RequestIdMiddleware::resolveOrAssignForRequest($request);

                \Illuminate\Support\Facades\Log::error("[{$errorRef}] {$e->getMessage()}", [
                    'error_reference' => $errorRef,
                    'request_id' => $requestId,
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

        $exceptions->respond(function (\Symfony\Component\HttpFoundation\Response $response, \Throwable $e, \Illuminate\Http\Request $request) {
            if ($request->is('api/*')
                || $request->expectsJson()
                || $request->attributes->has(\App\Http\Middleware\RequestIdMiddleware::ATTRIBUTE_KEY)
            ) {
                $requestId = \App\Http\Middleware\RequestIdMiddleware::resolveOrAssignForRequest($request);
                if (! $response->headers->has(\App\Http\Middleware\RequestIdMiddleware::HEADER_NAME)) {
                    $response->headers->set(\App\Http\Middleware\RequestIdMiddleware::HEADER_NAME, $requestId);
                }
            }

            return $response;
        });
    })->create();
