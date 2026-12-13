<?php

namespace App\Http\Controllers;

use App\Support\CompanyBranding;
use App\Support\Tenant;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class DocumentPdfController extends Controller
{
    public function download(Request $request, string $kind, int $id): Response
    {
        Tenant::authorize($request, $kind.'.read');
        $document = Tenant::table($request, $kind)->find($id);
        abort_unless($document, 404);
        $invoice = $kind === 'invoices';
        $company = Tenant::company($request);
        $seller = $invoice ? json_decode($document->seller_snapshot) : $company;
        $customer = $invoice ? json_decode($document->customer_snapshot) : Tenant::table($request, 'contacts')->find($document->contact_id);
        $items = $invoice ? DB::table('invoice_items')->where('invoice_id', $id)->orderBy('id')->get() : json_decode($document->items);
        $number = $invoice ? ($document->number ?: 'BROUILLON-'.$id) : 'DEV-'.$id;
        $branding = CompanyBranding::metadata($company->id);
        $logo = CompanyBranding::logo($company->id);
        $filename = ($invoice ? 'facture' : 'devis').'-'.$id.'.pdf';

        return $this->render(
            compact('document', 'invoice', 'seller', 'customer', 'items', 'number', 'branding', 'logo'),
            'attachment; filename="'.$filename.'"',
        );
    }

    public function preview(Request $request): Response
    {
        Tenant::authorize($request, 'settings.read');
        $company = Tenant::company($request);
        $data = $request->validate([
            'template' => ['sometimes', Rule::in(array_keys(CompanyBranding::TEMPLATES))],
            'color' => ['sometimes', 'regex:/^#[0-9a-f]{6}$/iD'],
        ]);
        $branding = CompanyBranding::metadata($company->id);
        $branding['invoice_template'] = $data['template'] ?? $branding['invoice_template'];
        $branding['accent_color'] = $data['color'] ?? $branding['accent_color'];
        $logo = CompanyBranding::logo($company->id);
        $seller = $company;
        $invoice = true;
        $number = 'EXEMPLE-001';
        $customer = (object) ['name' => 'Client exemple', 'address' => 'Dakar, Sénégal'];
        $document = (object) [
            'status' => 'draft', 'issue_date' => today()->toDateString(),
            'due_date' => today()->addDays(30)->toDateString(), 'subtotal' => 150000,
            'tax_basis_points' => 1800, 'tax_amount' => 27000, 'total' => 177000,
            'notes' => 'Exemple de présentation.',
        ];
        $items = [
            (object) ['description' => 'Prestation de service', 'quantity' => 1, 'unit_price' => 110000],
            (object) ['description' => 'Accompagnement', 'quantity' => 2, 'unit_price' => 20000],
        ];

        return $this->render(
            compact('document', 'invoice', 'seller', 'customer', 'items', 'number', 'branding', 'logo'),
            'inline; filename="apercu-facture.pdf"',
        );
    }

    private function render(array $variables, string $disposition): Response
    {
        $variables['ink'] = CompanyBranding::ink($variables['branding']['accent_color']);
        $options = new Options;
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setChroot(resource_path('views'));
        $options->setDefaultFont('DejaVu Sans');
        $pdf = new Dompdf($options);
        $pdf->loadHtml(view('document-pdf', $variables)->render(), 'UTF-8');
        $pdf->setPaper('A4');
        $pdf->render();

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => $disposition,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
