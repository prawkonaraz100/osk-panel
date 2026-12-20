<?php

namespace App\Modules\SalesCrm;

use App\Modules\IdentityTenant\TenantAuthorizer;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class SalesCrmOrganizationAccess
{
    public function __construct(
        private readonly TenantAuthorizer $authorizer,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $sessionId = $request->session()->get('auth_session_id');
        if (! is_string($sessionId) || $sessionId === '') {
            return response()->json(['error' => ['code' => 'UNAUTHENTICATED', 'message' => 'Authenticated application session required.']], 401);
        }

        $membership = $this->authorizer->activeMembershipForSession($sessionId);
        $enabled = DB::table('organization_feature_access')
            ->where('organization_id', $membership['organization_id'])
            ->where('feature_code', 'sales_crm')
            ->where('enabled', true)
            ->exists();
        if (! $enabled) {
            return response()->json([
                'error' => [
                    'code' => 'FEATURE_DISABLED',
                    'message' => 'Sales CRM has not been explicitly enabled for this organization.',
                ],
            ], 403);
        }

        return $next($request);
    }
}
