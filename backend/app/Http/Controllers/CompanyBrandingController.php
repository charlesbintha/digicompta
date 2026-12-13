<?php

namespace App\Http\Controllers;

use App\Support\CompanyBranding;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class CompanyBrandingController extends Controller
{
    public function update(Request $request): JsonResponse
    {
        Tenant::authorize($request, 'settings.write');
        $data = $request->validate([
            'accent_color' => ['required', 'regex:/^#[0-9a-f]{6}$/iD'],
            'invoice_template' => ['required', Rule::in(array_keys(CompanyBranding::TEMPLATES))],
            'document_footer' => ['nullable', 'string', 'max:400'],
            'logo' => ['sometimes', 'required', 'file', 'mimes:png,jpg,jpeg,webp', 'max:2048', 'prohibited_if:remove_logo,1'],
            'remove_logo' => ['sometimes', 'boolean'],
        ]);
        $companyId = Tenant::company($request)->id;
        $values = [
            'accent_color' => strtolower($data['accent_color']),
            'invoice_template' => $data['invoice_template'],
            'document_footer' => $data['document_footer'] ?? null,
        ];
        if ($request->hasFile('logo')) {
            $values['logo_png'] = CompanyBranding::normalizeLogo($request->file('logo')->getRealPath());
            $values['logo_version'] = substr(hash('sha256', $values['logo_png']), 0, 24);
        } elseif ($request->boolean('remove_logo')) {
            $values['logo_png'] = null;
            $values['logo_version'] = null;
        }
        DB::transaction(function () use ($request, $companyId, $values) {
            DB::table('companies')->where('id', $companyId)->lockForUpdate()->first();
            Tenant::authorize($request, 'settings.write');
            DB::table('company_branding')->upsert(['company_id' => $companyId, ...$values], ['company_id'], array_keys($values));
            Tenant::audit($request, 'Identité visuelle modifiée', 'companies', $companyId);
        });

        return response()->json(CompanyBranding::metadata($companyId));
    }

    public function logo(Request $request): Response
    {
        $logo = CompanyBranding::logo(Tenant::company($request)->id);
        abort_unless($logo, 404);

        return response(base64_decode($logo), 200, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
