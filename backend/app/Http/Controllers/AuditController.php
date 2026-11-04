<?php

namespace App\Http\Controllers;

use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuditController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        Tenant::authorize($request, 'audit.read');
        $data = $request->validate(['q' => 'nullable|string|max:120', 'from' => 'nullable|date_format:Y-m-d', 'to' => ['nullable', 'date_format:Y-m-d', ...($request->filled('from') ? ['after_or_equal:from'] : [])], 'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:100']);
        $query = Tenant::table($request, 'audit_logs')->leftJoin('users', 'users.id', '=', 'audit_logs.user_id')->select('audit_logs.*', 'users.name as actor');
        if (! empty($data['q'])) {
            $query->where(fn ($q) => $q->where('action', 'like', '%'.$data['q'].'%')->orWhere('users.name', 'like', '%'.$data['q'].'%'));
        }
        if (! empty($data['from'])) {
            $query->where('audit_logs.created_at', '>=', $data['from'].' 00:00:00');
        }
        if (! empty($data['to'])) {
            $query->where('audit_logs.created_at', '<=', $data['to'].' 23:59:59');
        }

        return response()->json($query->orderByDesc('audit_logs.id')->paginate($data['per_page'] ?? 25));
    }
}
