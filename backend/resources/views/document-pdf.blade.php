@php
    $template = $branding['invoice_template'];
    $type = $invoice ? 'FACTURE' : 'DEVIS';
    $status = ['draft'=>'Brouillon','pending'=>'En validation','issued'=>'Émise','paid'=>'Payée','cancelled'=>'Annulée','accepted'=>'Accepté','declined'=>'Refusé','converted'=>'Converti','rejected'=>'Rejetée'][$document->status] ?? $document->status;
    $amount = fn ($value) => number_format($value, 0, ',', ' ').' XOF';
@endphp
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8"><title>{{ $number }}</title>
    <style>
        @page { margin: 39px; }
        body { font-family: 'DejaVu Sans', sans-serif; color: #1f2937; font-size: 10px; line-height: 1.5; }
        h1, h2, p { margin: 0; }
        h1 { color: {{ $ink }}; font-size: 28px; }
        h2 { font-size: 15px; margin: 2px 0 4px; }
        .muted { color: #526076; }
        .eyebrow { font-size: 8px; letter-spacing: 1px; color: {{ $ink }}; font-weight: bold; }
        .right { text-align: right; }
        table { width: 100%; border-collapse: collapse; }
        td, th { vertical-align: top; }
        thead { display: table-header-group; }
        tr, .totals, .notes { page-break-inside: avoid; }
        .header { border-bottom: 3px solid {{ $ink }}; padding-bottom: 14px; }
        .document-meta { vertical-align: middle; }
        .logo { display: block; max-width: 155px; max-height: 57px; width: auto; height: auto; margin-bottom: 8px; }
        .logo, .brand-name, .number { overflow-wrap: break-word; }
        .parties { margin-top: 20px; }
        .parties td { width: 50%; padding: 0 15px 12px 0; }
        .dates { padding: 8px 10px; background-color: #f3f4f6; margin: 12px 0 20px; }
        .dates td { width: 50%; }
        .lines th { background: {{ $ink }}; color: white; padding: 9px 8px; text-align: left; }
        .lines th.right { text-align: right; }
        .lines td { padding: 9px 8px; border-bottom: 1px solid #dce1e8; overflow-wrap: break-word; }
        .lines .description { width: 45%; }
        .totals { margin: 17px 0 0 auto; width: 52%; }
        .totals td { padding: 5px 8px; }
        .total { color: {{ $ink }}; font-size: 14px; font-weight: bold; }
        .total td { border-top: 2px solid {{ $ink }}; }
        .notes { margin-top: 19px; }
        .notes p, .footer-text { white-space: pre-wrap; overflow-wrap: break-word; }
        .footer { margin-top: 22px; border-top: 1px solid #dce1e8; padding-top: 7px; }

        .modern .header { background: {{ $ink }}; color: white; border-bottom: 0; padding: 15px; }
        .modern .header h1, .modern .header .muted { color: white; }
        .modern .logo { background: white; padding: 6px; }
        .modern .parties td { padding: 10px 12px; background: #f3f4f6; }
        .modern .lines tbody tr:nth-child(even) { background: #f3f4f6; }
        .modern .total { background: {{ $ink }}; color: white; }

        .minimal .header { border-bottom: 1px solid #dce1e8; }
        .minimal .lines th { color: {{ $ink }}; background: white; border-bottom: 1px solid {{ $ink }}; padding-left: 0; }
        .minimal .lines td { padding-left: 0; }
        .minimal .dates { padding-left: 0; background: white; }
        .minimal .total td { border-top-width: 1px; }

        .signature .header { border-bottom: 0; border-top: 7px solid {{ $ink }}; padding: 15px 0; }
        .signature h1 { font-family: 'DejaVu Serif', serif; font-size: 30px; }
        .signature .parties { border-left: 4px solid {{ $ink }}; }
        .signature .parties td { padding-left: 11px; }
        .signature .lines th { background: #f3f4f6; color: {{ $ink }}; border-bottom: 2px solid {{ $ink }}; }
        .signature .total { background: #f3f4f6; }

        .compact .header { border-bottom-width: 2px; padding-bottom: 5px; }
        .compact .header h1 { font-size: 21px; }
        .compact .logo { max-height: 40px; }
        .compact h2 { font-size: 12px; }
        .compact .parties { margin-top: 9px; }
        .compact .parties td { padding-bottom: 4px; }
        .compact .dates { margin: 6px 0 9px; padding: 4px 8px; }
        .compact .lines td, .compact .lines th { padding: 4px 6px; }
        .compact .totals { margin-top: 8px; }
        .compact .totals td { padding: 3px 6px; }
    </style>
</head>
<body class="{{ $template }}">
    <div class="header">
        <table>
            <tr>
                <td style="width:54%">
                    @if($logo)
                        <img class="logo" src="data:image/png;base64,{{ $logo }}" alt="Logo de l’entreprise">
                    @else
                        <h2 class="brand-name">{{ $seller->name }}</h2>
                    @endif
                </td>
                <td class="document-meta right">
                    <h1>{{ $type }}</h1>
                    <strong class="number">{{ $number }}</strong><br><span class="muted">{{ $status }}</span>
                </td>
            </tr>
        </table>
    </div>
    <table class="parties">
        <tr>
            <td><span class="eyebrow">ÉMETTEUR</span><h2>{{ $seller->name }}</h2>{{ $seller->address ?? '' }}<br>NINEA : {{ $seller->ninea ?? '—' }}<br>RCCM : {{ $seller->rccm ?? '—' }}</td>
            <td><span class="eyebrow">CLIENT</span><h2>{{ $customer->name ?? 'Client' }}</h2>{{ $customer->address ?? '' }}<br>{{ $customer->email ?? '' }}</td>
        </tr>
    </table>
    <div class="dates">
        <table><tr>
            <td><strong>{{ $invoice ? 'Émise le' : 'Date' }}</strong> {{ $invoice ? $document->issue_date : substr($document->created_at, 0, 10) }}</td>
            <td><strong>{{ $invoice ? 'Échéance' : 'Valable jusqu’au' }}</strong> {{ $invoice ? $document->due_date : $document->valid_until }}</td>
        </tr></table>
    </div>
    <table class="lines">
        <thead><tr><th>Description</th><th class="right">Qté</th><th class="right">Prix unitaire</th><th class="right">Montant HT</th></tr></thead>
        <tbody>
            @foreach($items as $item)
                <tr>
                    <td class="description">{{ $item->description }}</td>
                    <td class="right">{{ $item->quantity }}</td>
                    <td class="right">{{ $amount($item->unit_price) }}</td>
                    <td class="right">{{ $amount($item->total ?? $item->quantity * $item->unit_price) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
    <table class="totals">
        <tr><td>Total HT</td><td class="right">{{ $amount($document->subtotal) }}</td></tr>
        <tr><td>Taxe ({{ number_format($document->tax_basis_points / 100, 2, ',', ' ') }} %)</td><td class="right">{{ $amount($document->tax_amount) }}</td></tr>
        <tr class="total"><td>Total TTC</td><td class="right">{{ $amount($document->total) }}</td></tr>
    </table>
    @if($document->notes)
        <div class="notes"><strong>Notes</strong><p>{{ $document->notes }}</p></div>
    @endif
    <div class="footer muted">
        @if($branding['document_footer'])<p class="footer-text">{{ $branding['document_footer'] }}</p>@endif
        <p>Montants en francs CFA (XOF).</p>
    </div>
</body>
</html>
