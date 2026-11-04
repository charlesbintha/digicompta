<?php

namespace App\Http\Controllers;

use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        Tenant::authorize($request, 'dashboard.read');
        $permissions = Tenant::effectivePermissions($request);
        $can = fn ($p) => in_array($p, $permissions);
        $sum = function (string $table, string $permission, ?string $from, ?string $to, bool $approved = false) use ($request, $can): int {
            if (! $can($permission)) {
                return 0;
            }
            $q = Tenant::table($request, $table);
            if ($approved) {
                $q->where('status', 'approved');
            }
            if ($from) {
                $q->where('paid_at', '>=', $from)->where('paid_at', '<', $to);
            }

            return (int) $q->sum('amount');
        };
        $flow = fn ($from, $to) => [
            'received' => $sum('payments', 'payments.read', $from, $to),
            'spent' => $sum('expenses', 'expenses.read', $from, $to, true) + $sum('refunds', 'payments.read', $from, $to) + $sum('purchase_payments', 'purchases.read', $from, $to),
        ];
        $periods = [];
        foreach (['month', 'all'] as $period) {
            $from = $period === 'month' ? today()->startOfMonth()->toDateString() : null;
            $to = today()->startOfMonth()->addMonth()->toDateString();
            $invoices = Tenant::table($request, 'invoices')->whereIn('status', ['issued', 'paid']);
            if ($from) {
                $invoices->where('issue_date', '>=', $from)->where('issue_date', '<', $to);
            }
            $periods[$period] = [...$flow($from, $to), 'revenue' => $can('invoices.read') ? (int) $invoices->selectRaw('COALESCE(SUM(total - credited),0) as total')->value('total') : 0];
        }
        $months = [];
        for ($i = 5; $i >= 0; $i--) {
            $from = today()->startOfMonth()->subMonths($i);
            $months[] = ['key' => $from->format('Y-m'), ...$flow($from->toDateString(), $from->copy()->addMonth()->toDateString())];
        }
        $unpaid = 0;
        $pending = 0;
        $overdue = 0;
        if ($can('invoices.read')) {
            $pending = Tenant::table($request, 'invoices')->where('status', 'pending')->count();
            $overdue = Tenant::table($request, 'invoices')->where('status', 'issued')->where('due_date', '<', today()->toDateString())->count();
            $paid = Tenant::table($request, 'payments')->selectRaw('invoice_id, SUM(amount) as paid')->groupBy('invoice_id');
            $refunds = Tenant::table($request, 'refunds')->selectRaw('invoice_id, SUM(amount) as refunded')->groupBy('invoice_id');
            $unpaid = (int) Tenant::table($request, 'invoices')->where('status', 'issued')->leftJoinSub($paid, 'p', 'p.invoice_id', '=', 'invoices.id')->leftJoinSub($refunds, 'r', 'r.invoice_id', '=', 'invoices.id')
                ->selectRaw('COALESCE(SUM(CASE WHEN CAST(total AS DECIMAL(20,0)) - credited - COALESCE(p.paid,0) + COALESCE(r.refunded,0) > 0 THEN CAST(total AS DECIMAL(20,0)) - credited - COALESCE(p.paid,0) + COALESCE(r.refunded,0) ELSE 0 END),0) as due')->value('due');
        }

        return response()->json(['periods' => $periods, 'months' => $months, 'unpaid' => $unpaid, 'pending' => $pending, 'overdue' => $overdue]);
    }
}
