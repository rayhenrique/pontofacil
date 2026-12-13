<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    @php
        $title = $sectorReport ? 'RELATÓRIO SETORIAL DE FREQUÊNCIA' : $reportData['report_type_title'];
        $competence = sprintf('%02d/%04d', $reportData['month'], $reportData['year']);
    @endphp
    <title>{{ $title }} — {{ $competence }}</title>
    <style>
        @page {
            size: A4 landscape;
            margin: 10mm 8mm 10mm 8mm;
        }
        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
            font-size: 8pt;
            color: #111827;
            background: #fff;
            margin: 0;
            padding: 0;
        }
        .header {
            border-bottom: 2px solid #1e1b4b;
            padding-bottom: 8px;
            margin-bottom: 10px;
        }
        .header-top {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
        }
        .company-title {
            font-size: 14pt;
            font-weight: bold;
            color: #1e1b4b;
            text-transform: uppercase;
        }
        .doc-title {
            font-size: 11pt;
            font-weight: bold;
            color: #374151;
            margin-top: 2px;
        }
        .badge {
            display: inline-block;
            padding: 4px 8px;
            font-size: 8pt;
            font-weight: bold;
            border-radius: 4px;
            text-transform: uppercase;
        }
        .badge-official {
            background-color: #d1fae5;
            color: #065f46;
            border: 1px solid #a7f3d0;
        }
        .badge-provisional {
            background-color: #fee2e2;
            color: #991b1b;
            border: 1px solid #fecaca;
        }
        .provisional-alert {
            background-color: #fef2f2;
            border: 1px solid #f87171;
            color: #991b1b;
            padding: 6px 10px;
            font-size: 8pt;
            margin-bottom: 8px;
            border-radius: 4px;
            font-weight: bold;
            text-align: center;
        }
        .meta-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 6px;
            font-size: 7.5pt;
            background-color: #f9fafb;
            padding: 6px 8px;
            border: 1px solid #e5e7eb;
            border-radius: 4px;
            margin-bottom: 8px;
        }
        .meta-item strong {
            color: #4b5563;
        }
        table {
            width: 100%;
            border-collapse: collapse;
            font-size: 7pt;
        }
        th {
            background-color: #f3f4f6;
            color: #374151;
            font-weight: bold;
            text-transform: uppercase;
            padding: 4px 3px;
            border: 1px solid #d1d5db;
            text-align: left;
        }
        td {
            padding: 3.5px 3px;
            border: 1px solid #e5e7eb;
            vertical-align: middle;
        }
        tr:nth-child(even) {
            background-color: #fcfcfd;
        }
        .text-right { text-align: right; }
        .text-center { text-align: center; }
        .font-mono { font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace; }
        .font-bold { font-weight: bold; }
        .text-positive { color: #059669; }
        .text-negative { color: #dc2626; }
        .tfoot-row td {
            background-color: #f3f4f6;
            font-weight: bold;
            border-top: 2px solid #9ca3af;
        }
        .sector-heading { break-after: avoid; }
        .sector-heading th { background: #e0e7ff; }
        tbody tr { break-inside: avoid; }
        tfoot { display: table-row-group; }
        .signatures {
            margin-top: 20px;
            display: flex;
            justify-content: space-between;
            page-break-inside: avoid;
        }
        .sig-box {
            width: 45%;
            text-align: center;
            border-top: 1px solid #374151;
            padding-top: 4px;
            font-size: 8pt;
        }
        .no-print {
            margin-bottom: 12px;
            padding: 8px 12px;
            background: #e0e7ff;
            border: 1px solid #c7d2fe;
            border-radius: 6px;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        @media print {
            .no-print { display: none !important; }
        }
        button.btn-print {
            background-color: #4338ca;
            color: white;
            border: none;
            padding: 6px 14px;
            font-weight: bold;
            font-size: 9pt;
            border-radius: 4px;
            cursor: pointer;
        }
    </style>
</head>
<body>
    <div class="no-print">
        <span><strong>Documento pronto para impressão/salvamento em PDF</strong> (Configuração recomendada: Paisagem A4).</span>
        <div>
            <a href="{{ $csvUrl }}">Baixar CSV</a>
            <button class="btn-print" onclick="window.print()">Imprimir / Salvar como PDF</button>
        </div>
    </div>

    @if ($reportData['is_provisional'])
        <div class="provisional-alert">
            {{ $reportData['provisional_notice'] }}
        </div>
    @endif

    <div class="header">
        <div class="header-top">
            <div>
                <div class="company-title">{{ $reportData['company_name'] }}</div>
                <div class="doc-title">{{ $title }}</div>
                <div style="font-size: 7.5pt; color: #6b7280; margin-top: 2px;">
                    CNPJ: {{ $reportData['company_cnpj'] ?: 'NÃO INFORMADO' }} • Módulo PTRP Frequência
                </div>
            </div>
            <div style="text-align: right;">
                <span class="badge {{ $reportData['is_provisional'] ? 'badge-provisional' : 'badge-official' }}">
                    {{ $reportData['report_badge_label'] }}
                </span>
                <div style="font-size: 7pt; color: #6b7280; margin-top: 4px;">
                    Emissão: {{ \Carbon\Carbon::parse($reportData['generated_at'])->format('d/m/Y H:i') }}
                </div>
            </div>
        </div>
    </div>

    <div class="meta-grid">
        <div class="meta-item"><strong>Competência:</strong> {{ $competence }}</div>
        <div class="meta-item"><strong>Total Servidores:</strong> {{ $reportData['totals']['total_employees'] }}</div>
        <div class="meta-item">
            <strong>Status Mês:</strong> {{ $reportData['is_closed'] ? 'Fechado (Congelado)' : 'Aberto (Em apuração)' }}
        </div>
        <div class="meta-item">
            <strong>Responsável Fechamento:</strong> {{ $reportData['closed_by_name'] ?: 'Pendente' }}
        </div>
        @if ($reportData['is_closed'])
            <div class="meta-item"><strong>Versão Snapshot:</strong> V{{ $reportData['closed_version'] }}</div>
            <div class="meta-item" style="grid-column: span 3; font-family: monospace; font-size: 6.5pt;">
                <strong>Hash Fiscal SHA-256:</strong> {{ $reportData['closed_hash'] }}
            </div>
        @endif
        @if (! empty($reportData['history_unavailable']))
            <div class="meta-item" style="grid-column: span 4;">
                <strong>Atenção:</strong> Histórico indisponível para parte dos servidores — nenhum valor foi apurado ao vivo como definitivo.
            </div>
        @endif
    </div>

    <table>
        <thead>
            <tr>
                <th style="width: 2%;">#</th>
                <th style="width: 16%;">Servidor / Matrícula</th>
                <th style="width: 10%;">Cargo / Regime</th>
                <th style="width: 12%;">Lotação / Escala</th>
                <th class="text-right" style="width: 6%;">Previsto</th>
                <th class="text-right" style="width: 6%;">Trabalhado</th>
                <th class="text-right" style="width: 6%;">Saldo</th>
                <th class="text-right" style="width: 5%;">Faltas</th>
                <th class="text-right" style="width: 5%;">Atrasos</th>
                <th class="text-right" style="width: 5%;">Noturno</th>
                <th class="text-center" style="width: 4%;">Plantões</th>
                <th style="width: 9%;">Conferência / Ocorrências</th>
                <th style="width: 15%;">Ressalvas da Chefia / RH</th>
            </tr>
        </thead>
        @php $count = 1; @endphp
            @forelse ($groups as $group)
                <tbody>
                <tr class="sector-heading">
                    <th scope="rowgroup" colspan="13">{{ $group['name'] }}</th>
                </tr>
                @foreach ($group['rows'] as $r)
                <tr>
                    <td class="text-center">{{ $count++ }}</td>
                    <td>
                        <div class="font-bold">{{ $r['name'] }}</div>
                        <div style="font-size: 6.5pt; color: #6b7280;">Matr.: {{ $r['registration_number'] }} • CPF: {{ $r['cpf'] }}</div>
                    </td>
                    <td>
                        <div>{{ $r['job_title'] }}</div>
                        <div style="font-size: 6.5pt; color: #6b7280;">{{ $r['legal_regime'] }}</div>
                    </td>
                    <td>
                        <div>{{ $r['department'] }}</div>
                        <div style="font-size: 6.5pt; color: #6b7280;">{{ $r['schedule_name'] }}</div>
                    </td>
                    <td class="text-right font-mono">{{ sprintf('%02d:%02d', intdiv($r['scheduled_minutes'], 60), $r['scheduled_minutes'] % 60) }}</td>
                    <td class="text-right font-mono font-bold">{{ sprintf('%02d:%02d', intdiv($r['worked_minutes'], 60), $r['worked_minutes'] % 60) }}</td>
                    <td class="text-right font-mono font-bold">
                        @if ($r['balance_minutes'] > 0)
                            <span class="text-positive">+{{ sprintf('%02d:%02d', intdiv($r['balance_minutes'], 60), $r['balance_minutes'] % 60) }}</span>
                        @elseif ($r['balance_minutes'] < 0)
                            <span class="text-negative">-{{ sprintf('%02d:%02d', intdiv(abs($r['balance_minutes']), 60), abs($r['balance_minutes']) % 60) }}</span>
                        @else
                            00:00
                        @endif
                        @if (($r['coverage_known'] ?? false) && ($r['justified_minutes'] ?? 0) > 0)
                            @php
                                $func = (int) ($r['functional_balance_minutes'] ?? $r['balance_minutes']);
                                $funcStr = ($func > 0 ? '+' : ($func < 0 ? '-' : '')).sprintf('%02d:%02d', intdiv(abs($func), 60), abs($func) % 60);
                                $justStr = sprintf('%02d:%02d', intdiv((int) $r['justified_minutes'], 60), ((int) $r['justified_minutes']) % 60);
                            @endphp
                            <div style="font-size: 6pt; font-weight: normal; color: #4b5563;">Just.: {{ $justStr }} • Func.: {{ $funcStr }}</div>
                        @endif
                    </td>
                    <td class="text-right font-mono">{{ sprintf('%02d:%02d', intdiv($r['absence_minutes'], 60), $r['absence_minutes'] % 60) }}</td>
                    <td class="text-right font-mono">{{ sprintf('%02d:%02d', intdiv($r['delay_minutes'], 60), $r['delay_minutes'] % 60) }}</td>
                    <td class="text-right font-mono">{{ sprintf('%02d:%02d', intdiv($r['night_minutes'], 60), $r['night_minutes'] % 60) }}</td>
                    <td class="text-center">{{ $r['shifts_count'] ?: '—' }}</td>
                    <td class="text-center">
                        <span style="font-size: 6.5pt; font-weight: bold;">{{ $r['review_status_label'] }}</span>
                        @if (! empty($r['occurrences']))
                            <ul style="margin: 3px 0 0; padding-left: 10px; text-align: left;">
                                @foreach ($r['occurrences'] as $occurrence)
                                    <li>{{ $occurrence }}</li>
                                @endforeach
                            </ul>
                        @endif
                    </td>
                    <td style="font-size: 6.5pt; color: #374151;">
                        {{ $r['reservation_notes'] ?: '—' }}
                    </td>
                </tr>
                @endforeach
                @unless ($sectorReport)
                    @include('reports.monthly-frequency-totals', ['t' => $group['totals'], 'totalsLabel' => 'Subtotal — '.$group['name']])
                @endunless
                </tbody>
            @empty
                <tbody>
                <tr>
                    <td colspan="13" class="text-center" style="padding: 15px;">Nenhum registro localizado para os filtros informados.</td>
                </tr>
                </tbody>
            @endforelse
        <tfoot>
            @php $t = $reportData['totals']; @endphp
            @include('reports.monthly-frequency-totals', ['t' => $t, 'totalsLabel' => $sectorReport ? 'TOTAL DO SETOR' : 'TOTAIS GERAIS'])
        </tfoot>
    </table>

    <div class="signatures">
        <div class="sig-box">
            <strong>Responsável pela Apuração e Conferência de Frequência (RH)</strong><br>
            {{ $reportData['generated_by_name'] }}
        </div>
        <div class="sig-box">
            <strong>Ciência / Recebimento do Setor de Pagamento (Folha Salarial)</strong><br>
            Data: _____/_____/_________
        </div>
    </div>
</body>
</html>
