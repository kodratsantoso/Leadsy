<?php

namespace App\Http\Middleware;

use App\Support\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureSuperAdmin
{
    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user() ?? auth('sanctum')->user();

        if (! $user || ! $user->isSuperAdmin()) {
            return response()->json([
                'error' => 'forbidden',
                'message' => 'Unauthorized. SaaS Platform Superadmin privileges required.',
            ], 403);
        }

        // Platform Superadmin panel requests bypass tenant scoping for SaaS-level metadata ONLY,
        // and restore previous bypass state after the response finishes.
        $previousBypass = TenantContext::isBypass();
        TenantContext::setBypass(true);

        try {
            return $next($request);
        } finally {
            TenantContext::setBypass($previousBypass);
        }
    }
}
