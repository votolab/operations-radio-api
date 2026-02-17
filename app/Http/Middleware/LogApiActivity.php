<?php

namespace App\Http\Middleware;

use App\Models\ActivityLog;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class LogApiActivity
{
    public function handle(Request $request, Closure $next): mixed
    {
        try {
            /** @var Response $response */
            $response = $next($request);
        } catch (Throwable $exception) {
            $this->writeLog($request, null, $exception);

            throw $exception;
        }

        $this->writeLog($request, $response);

        return $response;
    }

    private function writeLog(Request $request, ?Response $response, ?Throwable $exception = null): void
    {
        try {
            $statusCode = $response?->getStatusCode() ?? 500;

            ActivityLog::query()->create([
                'endpoint' => $this->formatEndpoint($request),
                'params' => $this->collectParams($request),
                'email' => $this->resolveUserField($request, 'email'),
                'name' => $this->resolveUserField($request, 'name'),
                'ip_address' => $this->resolveClientIp($request),
                'user_agent' => $request->userAgent(),
                'status' => $this->determineStatus($statusCode, $exception),
                'status_code' => $statusCode,
            ]);
        } catch (Throwable $loggingException) {
            report($loggingException);
        }
    }

    private function formatEndpoint(Request $request): string
    {
        $path = '/'.ltrim($request->path(), '/');

        return sprintf('%s %s', strtoupper($request->getMethod()), $path === '//' ? '/' : $path);
    }

    private function collectParams(Request $request): array
    {
        $routeParameters = [];
        $route = $request->route();

        if ($route && method_exists($route, 'parameters')) {
            $routeParameters = $route->parameters();
        }

        return [
            'query' => $request->query(),
            'body' => $request->request->all(),
            'route' => $routeParameters,
        ];
    }

    private function resolveUserField(Request $request, string $field): ?string
    {
        $user = $request->attributes->get(RequireOrBearerToken::REQUEST_USER_KEY);

        if (is_array($user)) {
            return $user[$field] ?? null;
        }

        if (is_object($user) && isset($user->{$field})) {
            return $user->{$field};
        }

        return null;
    }

    private function determineStatus(int $statusCode, ?Throwable $exception): string
    {
        if ($statusCode === 401) {
            return 'denied';
        }

        if ($statusCode >= 200 && $statusCode < 300 && $exception === null) {
            return 'ok';
        }

        return 'invalid';
    }

    private function resolveClientIp(Request $request): ?string
    {
        $forwardedFor = $request->headers->get('X-Forwarded-For');

        if (is_string($forwardedFor) && $forwardedFor !== '') {
            $candidates = array_filter(array_map('trim', explode(',', $forwardedFor)));
            if (! empty($candidates)) {
                return reset($candidates) ?: null;
            }
        }

        $realIp = $request->headers->get('X-Real-IP');
        if (is_string($realIp) && trim($realIp) !== '') {
            return trim($realIp);
        }

        $remoteAddr = $request->server('REMOTE_ADDR');
        if (is_string($remoteAddr) && trim($remoteAddr) !== '') {
            return trim($remoteAddr);
        }

        return $request->ip();
    }
}
