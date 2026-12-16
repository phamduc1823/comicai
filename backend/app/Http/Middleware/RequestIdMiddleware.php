<?php

namespace App\Http\Middleware;

use App\Services\AI\AiUsageTracker;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Normalizes, validates, propagates, and echoes X-Request-Id across HTTP -> Services -> Queue -> Logs.
 * Rejects malformed or injection/secret-like client headers and replaces them with a safe UUID.
 */
class RequestIdMiddleware
{
    public const ATTRIBUTE_KEY = 'ai_request_id';
    public const HEADER_NAME = 'X-Request-Id';

    public function __construct(
        protected AiUsageTracker $usageTracker
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $requestId = self::resolveOrAssignForRequest($request, $this->usageTracker);

        /** @var Response $response */
        $response = $this->usageTracker->runWithRequestId($requestId, static fn () => $next($request));

        if (! $response->headers->has(self::HEADER_NAME)) {
            $response->headers->set(self::HEADER_NAME, $requestId);
        }

        return $response;
    }

    /**
     * Resolve an existing correlation ID from request attributes, or validate/generate once and store it.
     */
    public static function resolveOrAssignForRequest(Request $request, ?AiUsageTracker $tracker = null): string
    {
        $tracker ??= app(AiUsageTracker::class);

        $existing = $request->attributes->get(self::ATTRIBUTE_KEY);
        if (is_string($existing) && trim($existing) !== '' && $tracker->isValidRequestId($existing)) {
            return trim($existing);
        }

        $rawHeader = $request->header(self::HEADER_NAME);
        $requestId = self::resolveSafeRequestId(is_string($rawHeader) ? $rawHeader : null, $tracker);
        $request->attributes->set(self::ATTRIBUTE_KEY, $requestId);

        return $requestId;
    }

    protected static function resolveSafeRequestId(?string $candidate, AiUsageTracker $tracker): string
    {
        if ($candidate !== null && mb_check_encoding($candidate, 'UTF-8')) {
            $trimmed = trim($candidate);
            if ($trimmed !== ''
                && ! preg_match('/[\r\n\x00-\x1F\x7F]/', $candidate)
                && $tracker->isValidRequestId($trimmed)
            ) {
                return $trimmed;
            }
        }

        return (string) Str::uuid();
    }
}
