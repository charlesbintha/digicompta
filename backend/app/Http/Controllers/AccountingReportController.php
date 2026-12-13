<?php

namespace App\Http\Controllers;

use App\Support\Ledger;
use App\Support\Tenant;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AccountingReportController extends Controller
{
    public function index(Request $request): JsonResponse|StreamedResponse
    {
        Tenant::authorize($request, 'accounting.read');
        $data = $request->validate([
            'from' => 'required|date_format:Y-m-d',
            'to' => 'required|date_format:Y-m-d|after_or_equal:from',
            'report' => ['required', Rule::in(['balance', 'ledger', 'result', 'position', 'vat'])],
            'account' => ['required_if:report,ledger', 'nullable', 'regex:/^[1-9][0-9]{2,11}$/'],
            'format' => 'nullable|in:csv',
            'page' => 'nullable|integer|min:1',
        ]);
        $company = Tenant::company($request)->id;
        $accounts = Tenant::table($request, 'ledger_accounts')->orderBy('code')->pluck('name', 'code');
        $lines = Tenant::table($request, 'journal_entries')
            ->join('journal_lines', 'journal_lines.entry_id', '=', 'journal_entries.id')
            ->where('entry_date', '<=', $data['to']);
        $period = (clone $lines)->where('entry_date', '>=', $data['from']);
        $pagination = null;

        if ($data['report'] === 'ledger') {
            abort_unless($accounts->has($data['account']), 404);
            [$headers, $rows, $pagination] = $this->ledger($lines, $period, $data);
        } else {
            $totals = $lines->select('account_code')
                ->selectRaw('SUM(CASE WHEN entry_date < ? THEN CAST(debit AS DECIMAL(20,0)) - credit ELSE 0 END) AS opening', [$data['from']])
                ->selectRaw('SUM(CASE WHEN entry_date >= ? THEN debit ELSE 0 END) AS debit', [$data['from']])
                ->selectRaw('SUM(CASE WHEN entry_date >= ? THEN credit ELSE 0 END) AS credit', [$data['from']])
                ->groupBy('account_code')->get()->keyBy('account_code');
            $balance = $accounts->map(function ($name, $code) use ($totals) {
                $sum = $totals[$code] ?? null;
                $opening = (int) ($sum->opening ?? 0);
                $debit = (int) ($sum->debit ?? 0);
                $credit = (int) ($sum->credit ?? 0);

                return [(string) $code, $name, $opening, $debit, $credit, $opening + $debit - $credit];
            })->values();
            [$headers, $rows] = match ($data['report']) {
                'balance' => [['Compte', 'Intitulé', 'Solde initial XOF', 'Débit XOF', 'Crédit XOF', 'Solde final XOF'], $balance],
                'result' => $this->result($balance),
                'position' => $this->position($balance),
                'vat' => $this->vat($balance, Ledger::mapping($company)),
            };
        }

        if (($data['format'] ?? null) === 'csv') {
            return response()->streamDownload(function () use ($headers, $rows) {
                $output = fopen('php://output', 'w');
                fwrite($output, "\xEF\xBB\xBF");
                fputcsv($output, $headers, ';', '"', '');
                foreach ($rows as $row) {
                    $row = array_map(fn ($value) => is_string($value) && preg_match('/^[=+@\-\s]/', $value) ? "'".$value : $value, $row);
                    fputcsv($output, $row, ';', '"', '');
                }
                fclose($output);
            }, sprintf('%s-%s-%s.csv', $data['report'], $data['from'], $data['to']), ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        return response()->json(compact('headers', 'rows', 'pagination') + ['accounts' => $accounts->map(fn ($name, $code) => ['code' => (string) $code, 'name' => $name])->values()]);
    }

    private function ledger(Builder $lines, Builder $period, array $data): array
    {
        $opening = (int) $lines->where('account_code', $data['account'])->where('entry_date', '<', $data['from'])
            ->selectRaw('COALESCE(SUM(CAST(debit AS DECIMAL(20,0)) - credit), 0) AS balance')->value('balance');
        $order = 'entry_date, journal_entries.id, journal_lines.id';
        $period->where('account_code', $data['account'])->select('entry_date', 'journal', 'label', 'debit', 'credit')
            ->selectRaw("SUM(CAST(debit AS DECIMAL(20,0)) - credit) OVER (ORDER BY $order ROWS UNBOUNDED PRECEDING) AS running")
            ->orderBy('entry_date')->orderBy('journal_entries.id')->orderBy('journal_lines.id');
        $page = ($data['format'] ?? null) === 'csv' ? null : $period->paginate(50);
        $rows = $page ? $page->items() : $period->cursor();
        $output = function () use ($rows, $opening, $page) {
            if (! $page || $page->currentPage() === 1) {
                yield ['', '', 'Solde initial', 0, 0, $opening];
            }
            foreach ($rows as $row) {
                yield [$row->entry_date, $row->journal, $row->label, (int) $row->debit, (int) $row->credit, $opening + (int) $row->running];
            }
        };

        return [
            ['Date', 'Journal', 'Libellé', 'Débit XOF', 'Crédit XOF', 'Solde XOF'],
            $page ? iterator_to_array($output()) : $output(),
            $page ? ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage()] : null,
        ];
    }

    private function result(iterable $balance): array
    {
        $groups = [
            'Classe 6 · Charges des activités ordinaires' => 0,
            'Classe 7 · Produits des activités ordinaires' => 0,
            'Classe 8 · Autres charges et produits, solde net' => 0,
        ];
        foreach ($balance as [$code, , , $debit, $credit]) {
            $key = match ($code[0]) {
                '6' => 'Classe 6 · Charges des activités ordinaires',
                '7' => 'Classe 7 · Produits des activités ordinaires',
                '8' => 'Classe 8 · Autres charges et produits, solde net',
                default => null,
            };
            if ($key !== null) {
                $groups[$key] += $credit - $debit;
            }
        }
        $groups['Résultat de la période'] = array_sum($groups);

        return [['Rubrique', 'Montant XOF'], $this->rows($groups)];
    }

    private function position(iterable $balance): array
    {
        $groups = ['Actif immobilisé net' => 0, 'Stocks nets' => 0, 'Créances et autres soldes débiteurs' => 0, 'Trésorerie active nette' => 0,
            'Capitaux propres et dettes financières' => 0, 'Dettes et autres soldes créditeurs' => 0, 'Trésorerie passive' => 0, 'Résultat cumulé non affecté' => 0, 'Soldes hors classes 1 à 8' => 0];
        foreach ($balance as [$code, , , , , $closing]) {
            $prefix = substr($code, 0, 2);
            $key = match ($code[0]) {
                '1' => 'Capitaux propres et dettes financières',
                '2' => 'Actif immobilisé net',
                '3' => 'Stocks nets',
                '4' => $prefix === '49' || $closing >= 0 ? 'Créances et autres soldes débiteurs' : 'Dettes et autres soldes créditeurs',
                '5' => $prefix === '59' || $closing >= 0 ? 'Trésorerie active nette' : 'Trésorerie passive',
                '6', '7', '8' => 'Résultat cumulé non affecté',
                default => 'Soldes hors classes 1 à 8',
            };
            $groups[$key] += $closing;
        }

        return [['Rubrique', 'Solde net XOF (débit + / crédit −)'], $this->rows($groups)];
    }

    private function vat(iterable $balance, array $mapping): array
    {
        $collected = 0;
        $deductible = 0;
        foreach ($balance as [$code, , , $debit, $credit]) {
            if ($code === $mapping['tax_collected'] || str_starts_with($code, '443')) {
                $collected += $credit - $debit;
            }
            if ($code === $mapping['tax_deductible'] || str_starts_with($code, '445')) {
                $deductible += $debit - $credit;
            }
        }

        return [['Rubrique', 'Mouvements nets XOF'], [
            ['TVA facturée comptabilisée', $collected], ['TVA récupérable comptabilisée', $deductible], ['Écart comptable de la période', $collected - $deductible],
        ]];
    }

    private function rows(array $groups): array
    {
        return array_map(fn ($name, $amount) => [$name, $amount], array_keys($groups), array_values($groups));
    }
}
