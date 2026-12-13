<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DocumentAccess
{
    public const DOCUMENTS = ['invoices', 'quotes', 'purchases', 'expenses'];

    public static function membership(Request $request, int $company): object
    {
        return $request->attributes->get('document_membership') ?? self::loadMembership($request, $company);
    }

    private static function loadMembership(Request $request, int $company): object
    {
        $member = DB::table('memberships')->where('company_id', $company)->where('user_id', $request->user()->id)->where('is_active', true)->first();
        abort_unless($member, 403);
        $request->attributes->set('document_membership', $member);

        return $member;
    }

    public static function limit(Builder $query, string $kind, int $company, object $member): Builder
    {
        if ($member->role === 'owner') {
            return $query;
        }
        if (in_array($kind, self::DOCUMENTS, true)) {
            return $query->when($member->establishment_id !== null, fn (Builder $q) => $q->where($kind.'.establishment_id', $member->establishment_id))
                ->where(fn (Builder $q) => $q->where($kind.'.restricted', false)->orWhereExists(
                    fn (Builder $access) => $access->from('document_access_members')->selectRaw('1')
                        ->where('company_id', $company)->where('kind', $kind)->where('user_id', $member->user_id)
                        ->whereColumn('document_id', $kind.'.id'),
                ));
        }

        $parent = match ($kind) {
            'payments', 'refunds', 'credit_notes', 'invoice_approvals' => ['invoices', 'invoice_id'],
            'purchase_payments' => ['purchases', 'purchase_id'],
            default => null,
        };
        if ($parent) {
            [$table, $key] = $parent;
            $query->whereIn($kind.'.'.$key, self::limit(DB::table($table)->select('id')->where('company_id', $company), $table, $company, $member));
        }

        return $query;
    }

    public static function eligibleApprovers(int $company, string $kind, ?int $establishment, ?int $restrictedDocument = null): Builder
    {
        return DB::table('memberships')->where('memberships.company_id', $company)->where('is_active', true)
            ->where(function (Builder $query) use ($company, $kind, $establishment, $restrictedDocument) {
                $query->where('role', 'owner')->orWhere(function (Builder $members) use ($company, $kind, $establishment, $restrictedDocument) {
                    $members->where(fn (Builder $scope) => $scope->whereNull('establishment_id')->orWhere('establishment_id', $establishment));
                    if ($restrictedDocument !== null) {
                        $members->whereIn('user_id', DB::table('document_access_members')->select('user_id')
                            ->where('company_id', $company)->where('kind', $kind)->where('document_id', $restrictedDocument));
                    }
                });
            });
    }

    public static function creationEstablishment(Request $request): ?int
    {
        return self::membership($request, Tenant::company($request)->id)->establishment_id;
    }

    public static function hasLimitedVisibility(Request $request, int $company, object $member): bool
    {
        if ($member->role === 'owner') {
            return false;
        }
        if ($member->establishment_id !== null) {
            return true;
        }
        $cached = $request->attributes->get('limited_document_visibility');
        if ($cached !== null) {
            return $cached;
        }
        $limited = collect(self::DOCUMENTS)->contains(fn (string $kind) => DB::table($kind)->where('company_id', $company)->where('restricted', true)
            ->whereNotExists(fn (Builder $access) => $access->from('document_access_members')->selectRaw('1')
                ->where('company_id', $company)->where('kind', $kind)->where('user_id', $member->user_id)->whereColumn('document_id', $kind.'.id'))
            ->exists());
        $request->attributes->set('limited_document_visibility', $limited);

        return $limited;
    }
}
