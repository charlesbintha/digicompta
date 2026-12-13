<?php

namespace App\Http\Controllers;

use App\Support\Entitlements;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class DocumentAccessController extends Controller
{
    private function owner(Request $request): void
    {
        abort_unless(Tenant::role($request) === 'owner', 403);
    }

    public function index(Request $request): JsonResponse
    {
        $this->owner($request);

        return response()->json([
            'establishments' => Tenant::table($request, 'establishments')->orderBy('name')->get(),
            'members' => Tenant::table($request, 'memberships')->where('is_active', true)->where('role', '!=', 'owner')
                ->join('users', 'users.id', '=', 'memberships.user_id')
                ->orderBy('users.name')->get(['memberships.id', 'user_id', 'users.name', 'users.email', 'establishment_id']),
        ]);
    }

    public function createEstablishment(Request $request): JsonResponse
    {
        $this->owner($request);
        $company = Tenant::company($request)->id;
        $data = $request->validate(['name' => ['required', 'string', 'max:120', Rule::unique('establishments')->where('company_id', $company)]]);

        $id = DB::transaction(function () use ($request, $company, $data) {
            Entitlements::write($request);
            $id = DB::table('establishments')->insertGetId([...$data, 'company_id' => $company]);
            Tenant::audit($request, 'Établissement créé', 'establishments', $id);

            return $id;
        });

        return response()->json(['id' => $id], 201);
    }

    public function assignMember(Request $request, int $id): JsonResponse
    {
        $this->owner($request);
        $data = $this->validateEstablishment($request);
        DB::transaction(function () use ($request, $id, $data) {
            Entitlements::write($request);
            $member = Tenant::table($request, 'memberships')->where('role', '!=', 'owner')->where('is_active', true)->lockForUpdate()->find($id);
            abort_unless($member, 404);
            Tenant::table($request, 'memberships')->where('id', $id)->update($data);
            Tenant::audit($request, 'Périmètre du collaborateur modifié', 'memberships', $id);
        });

        return response()->json(['ok' => true]);
    }

    public function documents(Request $request, string $kind): JsonResponse
    {
        $this->owner($request);
        $data = $request->validate(['q' => 'nullable|string|max:120', 'page' => 'nullable|integer|min:1']);
        $label = match ($kind) {
            'invoices' => 'number',
            'quotes' => 'notes',
            'purchases' => 'reference',
            'expenses' => 'description',
        };
        $query = Tenant::table($request, $kind)->select(['id', $label.' as label', 'establishment_id', 'restricted']);
        $term = $data['q'] ?? '';
        if ($term !== '') {
            $query->where(function ($filter) use ($term, $label) {
                $filter->whereRaw("LOWER($label) LIKE ?", ['%'.mb_strtolower($term).'%']);
                if (ctype_digit($term) && strlen($term) <= 18) {
                    $filter->orWhere('id', (int) $term);
                }
            });
        }

        return response()->json($query->orderByDesc('id')->paginate(25));
    }

    public function document(Request $request, string $kind, int $id): JsonResponse
    {
        $this->owner($request);
        $document = Tenant::table($request, $kind)->find($id);
        abort_unless($document, 404);
        $members = Tenant::table($request, 'document_access_members')->where('kind', $kind)->where('document_id', $id)->pluck('user_id');

        return response()->json(['establishment_id' => $document->establishment_id, 'restricted' => (bool) $document->restricted, 'users' => $members]);
    }

    public function updateDocument(Request $request, string $kind, int $id): JsonResponse
    {
        $this->owner($request);
        $data = $this->validateEstablishment($request);
        $access = $request->validate(['restricted' => 'required|boolean', 'users' => 'present|array|max:300', 'users.*' => 'required|integer|distinct']);
        $company = Tenant::company($request)->id;
        DB::transaction(function () use ($request, $kind, $id, $data, $access, $company) {
            Entitlements::write($request);
            abort_unless(Tenant::table($request, $kind)->lockForUpdate()->find($id), 404);
            $users = $access['restricted'] ? $access['users'] : [];
            $eligible = Tenant::table($request, 'memberships')->where('is_active', true)->where('role', '!=', 'owner')->whereIn('user_id', $users)
                ->where(fn ($query) => $query->whereNull('establishment_id')->orWhere('establishment_id', $data['establishment_id']))
                ->count();
            abort_unless($eligible === count($users), 422, 'Choisissez uniquement des collaborateurs actifs autorisés dans cet établissement.');
            Tenant::table($request, $kind)->where('id', $id)->update([...$data, 'restricted' => $access['restricted']]);
            Tenant::table($request, 'document_access_members')->where('kind', $kind)->where('document_id', $id)->delete();
            if ($users) {
                DB::table('document_access_members')->insert(array_map(fn ($user) => ['company_id' => $company, 'kind' => $kind, 'document_id' => $id, 'user_id' => $user], $users));
            }
            Tenant::audit($request, 'Accès au document modifié', $kind, $id);
        });

        return response()->json(['ok' => true]);
    }

    private function validateEstablishment(Request $request): array
    {
        return $request->validate(['establishment_id' => ['present', 'nullable', 'integer', Rule::exists('establishments', 'id')->where('company_id', Tenant::company($request)->id)]]);
    }
}
