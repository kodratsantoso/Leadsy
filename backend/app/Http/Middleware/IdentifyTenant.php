<?php

namespace App\Http\Middleware;

use App\Services\Security\TenantDatabaseContextService;
use App\Support\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class IdentifyTenant
{
    /**
     * Handle an incoming request.
     *
     * Strict zero-trust tenant isolation:
     * - A user (including a SaaS Superadmin) may ONLY switch into a tenant via
     *   `X-Tenant-ID` if their login email is actively registered on that tenant.
     * - If a user has no tenant_id assigned, fail closed (`-1`) so TenantScope
     *   never falls back to unscoped cross-tenant queries.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $previousTenantId = TenantContext::getTenantId();
        $user = $request->user() ?? auth('sanctum')->user();

        if ($user) {
            if ($request->hasHeader('X-Tenant-ID')) {
                $requestedTenantId = (int) $request->header('X-Tenant-ID');

                if (! $user->hasRegisteredEmailInTenant($requestedTenantId)) {
                    return response()->json([
                        'success' => false,
                        'error' => [
                            'code' => 'TENANT_ACCESS_DENIED',
                            'message' => 'Akses ditolak: email login Anda tidak terdaftar pada tenant yang diminta.',
                        ],
                        'message' => 'Akses ditolak: email login Anda tidak terdaftar pada tenant yang diminta.',
                    ], 403);
                }

                TenantContext::setTenantId($requestedTenantId);
            } elseif ($user->tenant_id) {
                TenantContext::setTenantId((int) $user->tenant_id);
            } else {
                // Fail-closed sentinel so TenantScope never leaks cross-tenant records
                TenantContext::setTenantId(-1);
            }

            TenantDatabaseContextService::apply(TenantContext::getTenantId());
        }

        try {
            return $next($request);
        } finally {
            TenantContext::setTenantId($previousTenantId);
            TenantDatabaseContextService::apply($previousTenantId);
        }
    }
}
