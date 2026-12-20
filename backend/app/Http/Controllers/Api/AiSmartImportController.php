<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AI\AiSmartImportService;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AiSmartImportController extends Controller
{
    public function __construct(private AiSmartImportService $service)
    {
    }

    public function analyze(Request $request): JsonResponse
    {
        $data = $request->validate([
            'entity_type' => 'required|string|in:' . implode(',', AiSmartImportService::SUPPORTED_ENTITIES),
            'headers' => 'required|array|min:1|max:100',
            'headers.*' => 'nullable|string|max:255',
            'rows' => 'required|array|min:1|max:1000',
        ]);

        $user = $request->user();
        $tenantId = TenantContext::requireTenantId($user);
        $this->authorizeEntityPermission($user, $data['entity_type']);

        $result = $this->service->analyzeAndPreview(
            $data['entity_type'],
            $data['headers'],
            $data['rows'],
            $tenantId,
            $user?->id
        );

        return response()->json([
            'success' => true,
            'data' => $result,
        ]);
    }

    public function commit(Request $request): JsonResponse
    {
        $data = $request->validate([
            'entity_type' => 'required|string|in:' . implode(',', AiSmartImportService::SUPPORTED_ENTITIES),
            'rows' => 'required|array|min:1|max:1000',
            'mapping' => 'required|array|min:1',
        ]);

        $user = $request->user();
        $tenantId = TenantContext::requireTenantId($user);
        $this->authorizeEntityPermission($user, $data['entity_type']);

        $result = $this->service->commitImport(
            $data['entity_type'],
            $data['rows'],
            $data['mapping'],
            $tenantId,
            $user?->id
        );

        return response()->json([
            'success' => true,
            'data' => $result,
            'message' => "Import selesai: {$result['created_count']} ditambahkan, {$result['updated_count']} diperbarui, {$result['skipped_count']} dilewati.",
        ]);
    }

    private function authorizeEntityPermission($user, string $entityType): void
    {
        if (! $user) {
            abort(401, 'Unauthenticated.');
        }

        if ($user->isSuperAdmin()) {
            return;
        }

        $permission = match ($entityType) {
            'products' => 'products.edit',
            'leads' => 'leads.create',
            'quotations', 'sales_orders' => 'leads.edit',
            default => 'leads.edit',
        };

        if (! $user->hasPermission($permission)) {
            abort(403, "Anda tidak memiliki izin ({$permission}) untuk mengimpor {$entityType}.");
        }
    }
}
