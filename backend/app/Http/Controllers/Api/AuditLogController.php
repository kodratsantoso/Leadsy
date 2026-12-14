<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuditLogController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $currentUser = $request->user();
        $allowedTenantIds = $currentUser->registeredTenantIds();
        $query = AuditLog::with('user.role')->orderBy('created_at', 'desc');

        // Zero-trust multi-tenant scoping: EVEN Superadmins can ONLY view audit logs
        // of tenants where their login email is actively registered.
        $scopedTenantId = null;
        if ($request->filled('tenant_id')) {
            $requestedTenantId = (int) $request->tenant_id;
            if (! $currentUser->hasRegisteredEmailInTenant($requestedTenantId)) {
                abort(403, 'Akses ditolak: email login Anda tidak terdaftar pada tenant tersebut.');
            }
            $scopedTenantId = $requestedTenantId;
            $query->where('tenant_id', $scopedTenantId);
        } elseif ($currentUser->isSuperAdmin() && $request->boolean('all_tenants')) {
            if (! empty($allowedTenantIds)) {
                $query->whereIn('tenant_id', $allowedTenantIds);
            } else {
                $query->whereRaw('1 = 0');
            }
        } else {
            $scopedTenantId = (int) (\App\Support\TenantContext::getTenantId() ?? $currentUser->tenant_id ?? -1);
            $query->where('tenant_id', $scopedTenantId);
        }

        if ($request->filled('module') && $request->module !== 'all') {
            $query->where('module', $request->module);
        }
        if ($request->filled('action')) {
            $query->where('action', $request->action);
        }
        if ($request->filled('user_id')) {
            $query->where('user_id', $request->user_id);
        }
        if ($request->filled('risk_level') && $request->risk_level !== 'all') {
            $query->where('risk_level', $request->risk_level);
        }
        if ($request->filled('event_category') && $request->event_category !== 'all') {
            $query->where('event_category', $request->event_category);
        }

        // Search query
        if ($request->filled('search')) {
            $search = trim($request->search);
            $query->where(function ($q) use ($search) {
                $q->where('action', 'ilike', "%{$search}%")
                    ->orWhere('actor_name', 'ilike', "%{$search}%")
                    ->orWhere('actor_email', 'ilike', "%{$search}%")
                    ->orWhere('ip_address', 'ilike', "%{$search}%")
                    ->orWhere('city', 'ilike', "%{$search}%")
                    ->orWhere('module', 'ilike', "%{$search}%");
            });
        }

        $dateFrom = $request->input('date_from', $request->input('from'));
        if ($dateFrom) {
            $query->where('created_at', '>=', $dateFrom . ' 00:00:00');
        }

        $dateTo = $request->input('date_to', $request->input('to'));
        if ($dateTo) {
            $query->where('created_at', '<=', $dateTo . ' 23:59:59');
        }

        $perPage = min(100, max(10, (int) $request->get('per_page', 50)));
        $paginated = $query->paginate($perPage);

        // Compute summary metrics for the current scope
        $statsQuery = clone $query;
        $totalCount = $paginated->total();
        
        $criticalCount = AuditLog::query()
            ->when($scopedTenantId !== null, fn ($q) => $q->where('tenant_id', $scopedTenantId))
            ->when($scopedTenantId === null, function ($q) use ($allowedTenantIds) {
                if (! empty($allowedTenantIds)) {
                    $q->whereIn('tenant_id', $allowedTenantIds);
                } else {
                    $q->whereRaw('1 = 0');
                }
            })
            ->whereIn('risk_level', ['critical', 'high'])
            ->count();

        $response = $paginated->toArray();
        $response['summary'] = [
            'total_events' => $totalCount,
            'high_risk_events' => $criticalCount,
            'scope' => $scopedTenantId === null ? 'registered_tenants' : 'tenant',
            'tenant_id' => $scopedTenantId ?? $currentUser->tenant_id,
        ];

        return response()->json($response);
    }

    public function show(AuditLog $auditLog, Request $request): JsonResponse
    {
        $currentUser = $request->user();
        if (! $auditLog->tenant_id || ! $currentUser->hasRegisteredEmailInTenant((int) $auditLog->tenant_id)) {
            abort(403, 'Akses ditolak: email login Anda tidak terdaftar pada tenant log audit ini.');
        }

        return response()->json(['data' => $auditLog->load('user.role', 'tenant')]);
    }
}
