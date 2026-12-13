@if (!empty($executiveData['glTrustIndicator']))
    @php
        $glTrust = $executiveData['glTrustIndicator'];
        $variance = $glTrust['reconciliation_variance'] ?? null;
        $border = match ($glTrust['status_state']) {
            'matched' => 'border-l-positive',
            'variance_detected' => 'border-l-destructive',
            'audit_pending', 'incomplete' => 'border-l-warning',
            default => 'border-l-border',
        };
    @endphp

    <section aria-label="Perbandingan penjualan POS dan buku besar"
        class="rounded-lg border border-border border-l-2 {{ $border }} bg-card px-3 py-2.5 text-xs">
        <p class="font-semibold text-foreground">{{ $glTrust['status_badge'] }}</p>
        <p class="text-muted-foreground">
            {{ $executiveData['date_range_label'] ?? '' }} · {{ $glTrust['status_text'] }}
        </p>
        @if ($variance !== null)
            <p class="text-muted-foreground tabular-nums">
                POS Rp {{ number_format((float) $glTrust['net_pos_sales'], 2, ',', '.') }} ·
                GL Rp {{ number_format((float) $glTrust['sales_journal_balance'], 2, ',', '.') }} ·
                Selisih Rp {{ number_format((float) $variance, 2, ',', '.') }}
            </p>
        @endif
        @if ($variance !== null && empty($glTrust['posting_complete']))
            <p class="text-muted-foreground">Angka GL bersifat sementara; cakupan dan kelengkapan posting belum terbukti.</p>
        @endif
    </section>
@endif
