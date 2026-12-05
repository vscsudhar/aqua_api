<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Dealer Statement - {{ $dealer['name'] ?? 'Dealer' }}</title>
    <style>
        @page {
            size: A4 portrait;
            margin: 12mm 10mm 16mm 10mm;
            @bottom-left {
                content: "Generated on {{ $generated_at ?? '' }} | {{ $company['name'] ?? 'Marina Aqua' }}";
                font-family: 'Noto Sans', sans-serif;
                font-size: 7.5pt;
                color: #64748b;
            }
            @bottom-right {
                content: "Page " counter(page) " of " counter(pages);
                font-family: 'Noto Sans', sans-serif;
                font-size: 7.5pt;
                font-weight: bold;
                color: #334155;
            }
        }
        @font-face {
            font-family: 'Noto Sans';
            font-style: normal;
            font-weight: normal;
            src: url('{{ str_replace('\\', '/', public_path('fonts/NotoSans-Regular.ttf')) }}') format('truetype');
        }
        @font-face {
            font-family: 'Noto Sans';
            font-style: normal;
            font-weight: bold;
            src: url('{{ str_replace('\\', '/', public_path('fonts/NotoSans-Bold.ttf')) }}') format('truetype');
        }
        body {
            font-family: 'Noto Sans', 'Helvetica Neue', Helvetica, Arial, sans-serif;
            font-size: 8.5pt;
            color: #0f172a;
            margin: 0;
            padding: 0;
            background: #ffffff;
            line-height: 1.35;
        }
        .header-box {
            border-bottom: 2px solid #003366;
            padding-bottom: 8px;
            margin-bottom: 10px;
        }
        .header-table {
            width: 100%;
            border-collapse: collapse;
        }
        .header-table td {
            vertical-align: middle;
            padding: 0;
        }
        .company-name {
            font-size: 15pt;
            font-weight: bold;
            color: #003366;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            margin: 0;
        }
        .company-meta {
            font-size: 7.8pt;
            color: #475569;
            margin-top: 2px;
        }
        .doc-title-box {
            text-align: right;
        }
        .doc-title {
            font-size: 13pt;
            font-weight: bold;
            color: #003366;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            margin: 0;
        }
        .doc-period {
            font-size: 8.5pt;
            font-weight: bold;
            color: #0284c7;
            margin-top: 3px;
        }
        .info-grid {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 10px;
        }
        .info-card {
            background-color: #f8fafc;
            border: 1px solid #cbd5e1;
            border-radius: 4px;
            padding: 8px 10px;
            vertical-align: top;
        }
        .info-label {
            font-size: 7pt;
            text-transform: uppercase;
            color: #64748b;
            font-weight: bold;
            letter-spacing: 0.4px;
            margin-bottom: 3px;
        }
        .dealer-name {
            font-size: 10.5pt;
            font-weight: bold;
            color: #0f172a;
        }
        .dealer-meta {
            font-size: 8pt;
            color: #334155;
            margin-top: 2px;
        }
        .kpi-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 12px;
        }
        .kpi-cell {
            width: 25%;
            border: 1px solid #cbd5e1;
            background-color: #f8fafc;
            padding: 6px 8px;
            text-align: center;
        }
        .kpi-label {
            font-size: 7pt;
            text-transform: uppercase;
            color: #64748b;
            font-weight: bold;
        }
        .kpi-value {
            font-size: 10pt;
            font-weight: bold;
            color: #0f172a;
            margin-top: 2px;
        }
        .kpi-debit { color: #dc2626; }
        .kpi-credit { color: #16a34a; }
        .ledger-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 8.2pt;
        }
        .ledger-table thead {
            display: table-header-group;
        }
        .ledger-table tr {
            page-break-inside: avoid;
        }
        .ledger-table th {
            background-color: #003366;
            color: #ffffff;
            font-weight: bold;
            text-transform: uppercase;
            font-size: 7.5pt;
            letter-spacing: 0.3px;
            padding: 6px 7px;
            border: 1px solid #003366;
        }
        .ledger-table td {
            border: 1px solid #cbd5e1;
            padding: 5.5px 7px;
            vertical-align: top;
        }
        .row-opening {
            background-color: #f1f5f9;
            font-weight: bold;
        }
        .row-even {
            background-color: #ffffff;
        }
        .row-odd {
            background-color: #f8fafc;
        }
        .row-total {
            background-color: #e6f0fa;
            font-weight: bold;
            border-top: 2px solid #003366;
            font-size: 8.8pt;
        }
        .text-left { text-align: left; }
        .text-center { text-align: center; }
        .text-right { text-align: right; }
        .sub-note {
            font-size: 7.2pt;
            color: #64748b;
            margin-top: 1px;
        }
        .empty-box {
            border: 1px solid #cbd5e1;
            background-color: #f8fafc;
            padding: 20px;
            text-align: center;
            color: #64748b;
            font-size: 9pt;
            margin-top: 6px;
        }
    </style>
</head>
<body>
@php
    $fmt = fn($val) => '₹' . number_format((float) $val, 2);
    $startFormatted = !empty($period['start_date'])
        ? \Carbon\Carbon::parse($period['start_date'])->format('d-m-Y')
        : '-';
    $endFormatted = !empty($period['end_date'])
        ? \Carbon\Carbon::parse($period['end_date'])->format('d-m-Y')
        : '-';
    $openingBal = (float) ($summary['opening_balance'] ?? 0);
    $totalDebit = (float) ($summary['total_debit'] ?? 0);
    $totalCredit = (float) ($summary['total_credit'] ?? 0);
    $closingBal = (float) ($summary['closing_balance'] ?? 0);
@endphp

    <!-- COMPANY HEADER -->
    <div class="header-box">
        <table class="header-table">
            <tr>
                @if(!empty($company_logo))
                    <td style="width: 68px; padding-right: 10px;">
                        <img src="{{ $company_logo }}" alt="Logo" style="max-height: 52px; max-width: 64px; object-fit: contain;">
                    </td>
                @endif
                <td>
                    <div class="company-name">{{ $company['name'] ?? 'Marina Aqua' }}</div>
                    @if(!empty($company['tagline']))
                        <div class="company-meta" style="font-style: italic;">{{ $company['tagline'] }}</div>
                    @endif
                    <div class="company-meta">
                        @if(!empty($company['address'])){{ $company['address'] }}@endif
                        @if(!empty($company['phone'])) &bull; Ph: {{ $company['phone'] }}@endif
                        @if(!empty($company['email'])) &bull; {{ $company['email'] }}@endif
                        @if(!empty($company['gstin'])) &bull; GSTIN: {{ $company['gstin'] }}@endif
                    </div>
                </td>
                <td class="doc-title-box" style="width: 195px;">
                    <div class="doc-title">Dealer Statement</div>
                    <div class="doc-period">Period: {{ $startFormatted }} to {{ $endFormatted }}</div>
                </td>
            </tr>
        </table>
    </div>

    <!-- DEALER & PERIOD DETAILS -->
    <table class="info-grid">
        <tr>
            <td class="info-card" style="width: 62%;">
                <div class="info-label">Dealer Details</div>
                <div class="dealer-name">
                    {{ $dealer['name'] ?? '' }}
                    @if(!empty($dealer['code']))
                        <span style="font-size: 8.5pt; color: #475569; font-weight: normal;">({{ $dealer['code'] }})</span>
                    @endif
                </div>
                <div class="dealer-meta">
                    @if(!empty($dealer['contact_person']))Contact: {{ $dealer['contact_person'] }} &nbsp;|&nbsp; @endif
                    @if(!empty($dealer['phone']))Ph: {{ $dealer['phone'] }}@endif
                    @if(!empty($dealer['email'])) &nbsp;|&nbsp; {{ $dealer['email'] }}@endif
                </div>
                @if(!empty($dealer['address']) || !empty($dealer['gstin']))
                    <div class="dealer-meta">
                        @if(!empty($dealer['address'])){{ $dealer['address'] }}@endif
                        @if(!empty($dealer['gstin'])) &nbsp;|&nbsp; GSTIN: {{ $dealer['gstin'] }}@endif
                    </div>
                @endif
            </td>
            <td style="width: 2%;"></td>
            <td class="info-card" style="width: 36%;">
                <div class="info-label">Statement Summary</div>
                <div class="dealer-meta"><strong>From Date:</strong> {{ $startFormatted }}</div>
                <div class="dealer-meta"><strong>To Date:</strong> {{ $endFormatted }}</div>
                <div class="dealer-meta"><strong>Transactions:</strong> {{ count($transactions ?? []) }}</div>
            </td>
        </tr>
    </table>

    <!-- BALANCE KPI STRIP -->
    <table class="kpi-table">
        <tr>
            <td class="kpi-cell">
                <div class="kpi-label">Opening Balance</div>
                <div class="kpi-value">{{ $fmt($openingBal) }}</div>
            </td>
            <td class="kpi-cell">
                <div class="kpi-label">Total Debit</div>
                <div class="kpi-value kpi-debit">{{ $fmt($totalDebit) }}</div>
            </td>
            <td class="kpi-cell">
                <div class="kpi-label">Total Credit</div>
                <div class="kpi-value kpi-credit">{{ $fmt($totalCredit) }}</div>
            </td>
            <td class="kpi-cell">
                <div class="kpi-label">Closing Balance</div>
                <div class="kpi-value" style="color: {{ $closingBal > 0 ? '#dc2626' : '#16a34a' }};">{{ $fmt($closingBal) }}</div>
            </td>
        </tr>
    </table>

    <!-- DATE-WISE TRANSACTION LEDGER TABLE -->
    <table class="ledger-table">
        <thead>
            <tr>
                <th class="text-left" style="width: 14%;">Date</th>
                <th class="text-left" style="width: 41%;">Description / Particulars</th>
                <th class="text-right" style="width: 15%;">Debit (₹)</th>
                <th class="text-right" style="width: 15%;">Credit (₹)</th>
                <th class="text-right" style="width: 15%;">Running Bal (₹)</th>
            </tr>
        </thead>
        <tbody>
            <tr class="row-opening">
                <td class="text-left">{{ $startFormatted }}</td>
                <td class="text-left">Opening Balance (Brought Forward)</td>
                <td class="text-right">-</td>
                <td class="text-right">-</td>
                <td class="text-right">{{ $fmt($openingBal) }}</td>
            </tr>

            @forelse(($transactions ?? []) as $idx => $trx)
                @php
                    $trxDate = !empty($trx['entry_date'])
                        ? \Carbon\Carbon::parse($trx['entry_date'])->format('d-m-Y')
                        : '-';
                    $debit = (float) ($trx['debit'] ?? 0);
                    $credit = (float) ($trx['credit'] ?? 0);
                    $balance = (float) ($trx['balance'] ?? 0);
                    $typeLabel = $trx['type_label'] ?? ucfirst((string) ($trx['entry_type'] ?? 'Transaction'));
                    $refNo = $trx['reference_no'] ?? '';
                    $narration = trim((string) ($trx['narration'] ?? ''));
                @endphp
                <tr class="{{ $idx % 2 === 0 ? 'row-even' : 'row-odd' }}">
                    <td class="text-left">{{ $trxDate }}</td>
                    <td class="text-left">
                        <strong>{{ $typeLabel }}</strong>@if($refNo) ({{ $refNo }})@endif
                        @if($narration !== '')
                            <div class="sub-note">{{ $narration }}</div>
                        @endif
                    </td>
                    <td class="text-right" style="color: {{ $debit > 0 ? '#dc2626' : '#64748b' }};">
                        {{ $debit > 0 ? $fmt($debit) : '-' }}
                    </td>
                    <td class="text-right" style="color: {{ $credit > 0 ? '#16a34a' : '#64748b' }};">
                        {{ $credit > 0 ? $fmt($credit) : '-' }}
                    </td>
                    <td class="text-right" style="font-weight: bold;">{{ $fmt($balance) }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="5" class="text-center" style="padding: 18px; color: #64748b;">
                        No transactions found for the selected date range ({{ $startFormatted }} to {{ $endFormatted }}).
                    </td>
                </tr>
            @endforelse
        </tbody>
        <tfoot>
            <tr class="row-total">
                <td colspan="2" class="text-left">TOTAL / CLOSING BALANCE</td>
                <td class="text-right kpi-debit">{{ $fmt($totalDebit) }}</td>
                <td class="text-right kpi-credit">{{ $fmt($totalCredit) }}</td>
                <td class="text-right" style="color: {{ $closingBal > 0 ? '#dc2626' : '#16a34a' }};">{{ $fmt($closingBal) }}</td>
            </tr>
        </tfoot>
    </table>
</body>
</html>
