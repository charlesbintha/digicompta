<?php

namespace App\Http\Controllers;

use App\Support\Tenant;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class DocumentPdfController extends Controller
{
    public function download(Request $request, string $kind, int $id): Response
    {
        Tenant::authorize($request, $kind.'.read');
        $document = Tenant::table($request, $kind)->find($id);
        abort_unless($document, 404);
        $invoice = $kind === 'invoices';
        $seller = $invoice ? json_decode($document->seller_snapshot) : Tenant::company($request);
        $customer = $invoice ? json_decode($document->customer_snapshot) : Tenant::table($request, 'contacts')->find($document->contact_id);
        $items = $invoice ? DB::table('invoice_items')->where('invoice_id', $id)->orderBy('id')->get() : json_decode($document->items);
        $number = $invoice ? ($document->number ?: 'BROUILLON-'.$id) : 'DEV-'.$id;
        $options = new Options;
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setChroot(resource_path('views'));
        $options->setDefaultFont('DejaVu Sans');
        $pdf = new Dompdf($options);
        $pdf->loadHtml(view('document-pdf', compact('document', 'invoice', 'seller', 'customer', 'items', 'number'))->render(), 'UTF-8');
        $pdf->setPaper('A4');
        $pdf->render();

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.($invoice ? 'facture' : 'devis').'-'.$id.'.pdf"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
