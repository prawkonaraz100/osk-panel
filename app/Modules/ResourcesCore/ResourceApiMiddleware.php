<?php

namespace App\Modules\ResourcesCore;

use App\Modules\IdentityTenant\TenantAuthorizer;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class ResourceApiMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $startedAt = hrtime(true);
        $requestId = trim((string) $request->header('X-Request-Id'));
        if ($requestId === '' || strlen($requestId) > 64) {
            $requestId = (string) Str::uuid7();
        }
        $request->attributes->set('request_id', $requestId);

        try {
            $context = $request->header('X-Office-Context');
            if ($context !== null) {
                $session = $request->session()->get('auth_session_id');
                if (! is_string($session)) {
                    throw new AuthenticationException;
                }
                try {
                    $member = app(TenantAuthorizer::class)->activeMembershipForSession($session);
                } catch (AuthorizationException) {
                    throw new ResourceDomainException('OFFICE_CONTEXT_CHANGED', 403, 'Membership no longer active.');
                }
                if (! hash_equals(TenantAuthorizer::officeContext($member), $context)) {
                    throw new ResourceDomainException('OFFICE_CONTEXT_CHANGED', 409, 'Reload the office workspace.');
                }
            }
            $response = $next($request);
        } catch (AuthenticationException) {
            $response = $this->error('UNAUTHENTICATED', 'Authentication required.', 401, $requestId);
        } catch (AuthorizationException) {
            $response = $this->error('FORBIDDEN', 'Operation is not permitted.', 403, $requestId);
        } catch (ValidationException $exception) {
            $response = new JsonResponse([
                'error' => [
                    'code' => 'VALIDATION_FAILED',
                    'message' => 'Request validation failed.',
                    'fields' => $exception->errors(),
                    'request_id' => $requestId,
                ],
            ], 422);
        } catch (ResourceDomainException $exception) {
            $response = $this->error($exception->machineCode, $exception->getMessage(), $exception->httpStatus, $requestId);
        } catch (ModelNotFoundException) {
            $response = $this->error('RESOURCE_NOT_FOUND', 'Resource not found.', 404, $requestId);
        } catch (Throwable $exception) {
            report($exception);
            $response = $this->error('INTERNAL_ERROR', 'Unexpected server error.', 500, $requestId);
        }

        $response->headers->set('X-Request-Id', $requestId);

        Log::info('http_request', [
            'service' => 'osk-panel',
            'module' => 'api',
            'request_id' => $requestId,
            'method' => $request->method(),
            'route' => '/'.$request->path(),
            'status' => $response->getStatusCode(),
            'duration_ms' => round((hrtime(true) - $startedAt) / 1_000_000, 2),
        ]);

        return $response;
    }

    private function error(string $code, string $message, int $status, string $requestId): JsonResponse
    {
        return new JsonResponse([
            'error' => [
                'code' => $code,
                'message' => $message,
                'request_id' => $requestId,
            ],
        ], $status);
    }
}
