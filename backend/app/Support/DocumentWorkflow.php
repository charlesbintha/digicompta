<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DocumentWorkflow
{
    public static function configuration(int $company, string $kind): array
    {
        $row = DB::table('document_workflows')->where('company_id', $company)->where('kind', $kind)->first();

        return $row ? ['enabled' => (bool) $row->enabled, 'threshold' => (int) $row->threshold, 'prevent_self_approval' => (bool) $row->prevent_self_approval, 'distinct_approvers' => (bool) $row->distinct_approvers, 'steps' => json_decode($row->steps, true)] : ['enabled' => false, 'threshold' => 0, 'prevent_self_approval' => false, 'distinct_approvers' => true, 'steps' => [['role' => 'accountant', 'name' => 'Contrôle comptable']]];
    }

    public static function forCreation(Request $request, string $kind, int $amount): ?string
    {
        $company = Tenant::company($request)->id;
        $config = self::configuration($company, $kind);
        if (! $config['enabled']) {
            return null;
        }
        $steps = $amount >= $config['threshold'] ? $config['steps'] : InvoiceWorkflow::fallback()['steps'];
        $members = DocumentAccess::eligibleApprovers($company, $kind, DocumentAccess::creationEstablishment($request))->get()
            ->filter(fn ($m) => in_array($kind.'.approve', Tenant::permissions($m->role, $company)))
            ->filter(fn ($m) => ! $config['prevent_self_approval'] || $m->user_id !== $request->user()->id);
        foreach (collect($steps)->countBy('role') as $role => $count) {
            $eligible = $role === 'any' ? $members : $members->where('role', $role);
            abort_if($eligible->count() < ($config['distinct_approvers'] ? $count : 1), 422, 'Circuit irréalisable : affectez suffisamment de validateurs actifs aux rôles requis.');
        }

        return json_encode(['steps' => $steps, 'prevent_self_approval' => $config['prevent_self_approval'], 'distinct_approvers' => $config['distinct_approvers']], JSON_THROW_ON_ERROR);
    }

    public static function canDecide(Request $request, string $kind, object $record): bool
    {
        if (! Tenant::allows($request, $kind.'.approve') || ! in_array($record->status, ['draft', 'pending'])) {
            return false;
        }
        if (! $record->approval_snapshot) {
            return true;
        }
        $snapshot = json_decode($record->approval_snapshot, true);
        $step = $snapshot['steps'][$record->approval_step] ?? null;
        if (! $step || ($step['role'] !== 'any' && $step['role'] !== Tenant::role($request)) || ($snapshot['prevent_self_approval'] && $record->created_by === $request->user()->id)) {
            return false;
        }

        return ! $snapshot['distinct_approvers'] || ! DB::table('document_approvals')->where('kind', $kind)->where('document_id', $record->id)->where('user_id', $request->user()->id)->exists();
    }

    /** Called within the document transaction; true means the final approval was reached. */
    public static function decide(Request $request, string $kind, object $record, string $action = 'approve'): bool
    {
        if (! $record->approval_snapshot) {
            return true;
        }
        $data = $request->validate(['step' => 'required|integer|min:0', 'comment' => $action === 'reject' ? 'required|string|min:3|max:1000' : 'nullable|string|max:1000']);
        abort_unless((int) $data['step'] === $record->approval_step, 409, 'Cette validation a déjà évolué. Actualisez la liste.');
        abort_unless(self::canDecide($request, $kind, $record), 403, 'Vous ne pouvez pas valider cette étape.');
        $snapshot = json_decode($record->approval_snapshot, true);
        $step = $snapshot['steps'][$record->approval_step];
        DB::table('document_approvals')->insert(['company_id' => $record->company_id, 'kind' => $kind, 'document_id' => $record->id, 'user_id' => $request->user()->id, 'step' => $record->approval_step, 'step_name' => $step['name'], 'action' => $action, 'comment' => $data['comment'] ?? null, 'created_at' => now()]);
        Tenant::audit($request, ($action === 'reject' ? 'Étape rejetée : ' : 'Étape validée : ').$step['name'], $kind, $record->id);
        if ($action === 'approve' && $record->approval_step + 1 < count($snapshot['steps'])) {
            Tenant::table($request, $kind)->where('id', $record->id)->update(['approval_step' => $record->approval_step + 1, 'updated_at' => now()]);

            return false;
        }

        return true;
    }

    public static function present(Request $request, string $kind, object $record): void
    {
        $record->can_approve = self::canDecide($request, $kind, $record);
        $snapshot = $record->approval_snapshot ? json_decode($record->approval_snapshot, true) : null;
        $record->approval_label = $snapshot ? 'Étape '.($record->approval_step + 1).'/'.count($snapshot['steps']).' · '.($snapshot['steps'][$record->approval_step]['name'] ?? '') : null;
    }
}
