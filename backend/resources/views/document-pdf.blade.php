<!DOCTYPE html>
<html lang="fr"><head><meta charset="utf-8"><title>{{ $number }}</title>
<style>
@page { margin: 38px; } body { font-family: 'DejaVu Sans', sans-serif; color:#172b4d; font-size:11px; line-height:1.5; } h1 { color:#2563eb; font-size:27px; margin-bottom:0; } h2 { font-size:15px; } .muted { color:#64748b; } .header { border-bottom:3px solid #2563eb; padding-bottom:16px; } table { width:100%; border-collapse:collapse; margin-top:22px; } th { text-align:left; background:#eff6ff; padding:10px 7px; color:#1d4ed8; } td { padding:10px 7px; border-bottom:1px solid #e2e8f0; vertical-align:top; overflow-wrap:break-word; } .right { text-align:right; } .total { font-size:16px; color:#1d4ed8; } .notes { white-space:pre-wrap; margin-top:25px; } tr { page-break-inside:avoid; } thead { display:table-header-group; }
</style></head><body>
<div class="header"><h1>{{ $invoice ? 'FACTURE' : 'DEVIS' }}</h1><strong>{{ $number }}</strong><p class="muted">{{ ['draft'=>'Brouillon','pending'=>'En validation','issued'=>'Émise','paid'=>'Payée','cancelled'=>'Annulée','accepted'=>'Accepté','declined'=>'Refusé','converted'=>'Converti','rejected'=>'Rejetée'][$document->status] ?? $document->status }}</p></div>
<table><tr><td style="width:50%"><h2>{{ $seller->name }}</h2>{{ $seller->address ?? '' }}<br>NINEA : {{ $seller->ninea ?? '—' }}<br>RCCM : {{ $seller->rccm ?? '—' }}</td><td><span class="muted">CLIENT</span><h2>{{ $customer->name ?? 'Client' }}</h2>{{ $customer->address ?? '' }}<br>{{ $customer->email ?? '' }}</td></tr></table>
<p>{{ $invoice ? 'Date d’émission : '.$document->issue_date : 'Date : '.substr($document->created_at, 0, 10) }}<br>{{ $invoice ? 'Échéance : '.$document->due_date : 'Valable jusqu’au : '.$document->valid_until }}</p>
<table><thead><tr><th>Description</th><th class="right">Quantité</th><th class="right">Prix unitaire</th><th class="right">Montant HT</th></tr></thead><tbody>
@foreach($items as $item)
<tr><td style="width:45%">{{ $item->description }}</td><td class="right">{{ $item->quantity }}</td><td class="right">{{ number_format($item->unit_price, 0, ',', ' ') }}</td><td class="right">{{ number_format($item->total ?? $item->quantity * $item->unit_price, 0, ',', ' ') }}</td></tr>
@endforeach
</tbody></table>
<table><tr><td>Total HT</td><td class="right">{{ number_format($document->subtotal, 0, ',', ' ') }} XOF</td></tr><tr><td>Taxe ({{ number_format($document->tax_basis_points / 100, 2, ',', ' ') }} %)</td><td class="right">{{ number_format($document->tax_amount, 0, ',', ' ') }} XOF</td></tr><tr class="total"><td>Total TTC</td><td class="right">{{ number_format($document->total, 0, ',', ' ') }} XOF</td></tr></table>
@if($document->notes)<p class="notes">{{ $document->notes }}</p>@endif
<p class="muted">Montants en francs CFA (XOF).</p>
</body></html>
