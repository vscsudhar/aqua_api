@php
    $firstPayload = $invoicePayloads[0] ?? null;
    $invoiceCount = count($invoicePayloads);
@endphp
@if($firstPayload)
@include('invoices.pdf', [
    'stylesOnly' => true,
    'contentOnly' => false,
    'invoice' => $firstPayload['invoice'],
    'isHtmlView' => $isHtmlView,
    'bulkTitle' => "Marina Aqua Invoices ({$invoiceCount})",
])
<body>
    @if(!empty($isHtmlView))
    <div class="screen-toolbar no-print">
        <div class="toolbar-info">
            <span class="invoice-badge">Bulk Print Preview: {{ $invoiceCount }} Invoice{{ $invoiceCount === 1 ? '' : 's' }} ({{ $copyLabel ?? 'ORIGINAL FOR BUYER' }})</span>
        </div>
        <div class="toolbar-actions">
            <button type="button" onclick="window.print()" class="btn btn-primary">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="margin-right: 6px;"><path d="M6 9V2h12v7"></path><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"></path><rect x="6" y="14" width="12" height="8"></rect></svg>
                Print A4 ({{ $invoiceCount }})
            </button>
            @if(!empty($bulkDownloadUrl))
            <a href="{{ $bulkDownloadUrl }}" target="_blank" class="btn btn-secondary">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="margin-right: 6px;"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="7 10 12 15 17 10"></polyline><line x1="12" y1="15" x2="12" y2="3"></line></svg>
                Download Combined PDF
            </a>
            @endif
        </div>
    </div>
    @endif

    @foreach($invoicePayloads as $payload)
        @include('invoices.pdf', [
            'invoice' => $payload['invoice'],
            'settings' => $payload['settings'],
            'logoUrl' => $payload['logoUrl'],
            'amountInWords' => $payload['amountInWords'],
            'copyType' => $payload['copyType'],
            'isHtmlView' => $isHtmlView,
            'contentOnly' => true,
            'stylesOnly' => false,
            'isLastInvoiceInBulk' => $loop->last,
        ])
    @endforeach

    @if(!empty($isHtmlView) && request()->boolean('print'))
    <script>
        window.addEventListener('load', function () {
            setTimeout(function () {
                window.print();
            }, 250);
        });
    </script>
    @endif
</body>
</html>
@endif
