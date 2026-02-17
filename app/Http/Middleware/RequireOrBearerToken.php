<?php

namespace App\Http\Middleware;

use App\Services\OrApiTokenValidator;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RequireOrBearerToken
{
    public function __construct(private OrApiTokenValidator $validator)
    {
    }

    public function handle(Request $request, Closure $next): mixed
    {
        $token = $this->extractBearerToken($request->header('Authorization'));

        if ($token === null) {
            return $this->unauthorized('Missing bearer token.');
        }

        if (! $this->validator->isValid($token)) {
            return $this->unauthorized('Invalid API token.');
        }

        return $next($request);
    }

    private function extractBearerToken(?string $header): ?string
    {
        if (! is_string($header)) {
            return null;
        }

        if (! preg_match('/^Bearer\s+(.+)$/i', $header, $matches)) {
            return null;
        }

        $token = trim($matches[1]);

        return $token === '' ? null : $token;
    }

    private function unauthorized(string $message): JsonResponse
    {
        return response()->json([
            'error' => 'unauthorized',
            'message' => $message,
        ], 401);
    }
}
