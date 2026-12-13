<p x-show="error" x-cloak role="status" class="mt-2 text-sm text-destructive" x-text="error"></p>
<button x-show="error" x-cloak type="button" @click="retry()"
    class="min-h-11 px-3 text-sm font-medium text-primary focus-visible:ring-2 focus-visible:ring-ring">
    Coba lagi
</button>
<details class="mt-2 border-t border-border">
    <summary class="flex min-h-11 cursor-pointer items-center text-sm font-medium text-primary focus-visible:ring-2 focus-visible:ring-ring">
        Data grafik dan rincian
    </summary>
    <div class="overflow-x-auto" :aria-busy="loading">
        <table class="w-full text-left text-xs text-foreground">
            @if ($chartKind === 'payments')
                <caption class="sr-only">Pembayaran per tanggal capture WIB dan kanal</caption>
                <thead><tr>
                    <th scope="col" class="p-2">Tanggal</th>
                    <template x-for="series in (chartData.stacked_bar?.series || [])" :key="series.key">
                        <th scope="col" class="p-2" x-text="series.name"></th>
                    </template>
                </tr></thead>
                <tbody>
                    <template x-for="(date, index) in (chartData.stacked_bar?.dates || [])" :key="date">
                        <tr>
                            <td role="rowheader" class="p-2 font-medium" x-text="date"></td>
                            <template x-for="series in chartData.stacked_bar.series" :key="series.key">
                                <td>
                                    <button type="button" class="min-h-11 min-w-11 px-2 tabular-nums text-primary underline focus-visible:ring-2 focus-visible:ring-ring"
                                        :aria-label="series.name + ' · ' + date + ' · ' + formatTableNumber(series.data[index], appliedFilters.metricType)"
                                        @click="openPayment(series.key, date)"
                                        x-text="formatTableNumber(series.data[index], appliedFilters.metricType)"></button>
                                </td>
                            </template>
                        </tr>
                    </template>
                </tbody>
            @else
                <caption class="sr-only">{{ $chartKind === 'profit' ? 'Laba kotor dan margin' : 'Penjualan dan pembanding' }}</caption>
                <thead><tr>
                    <th scope="col" class="p-2">Periode</th>
                    @if ($chartKind === 'profit')
                        <th scope="col" class="p-2">Laba kotor</th>
                        <th scope="col" class="p-2">Margin</th>
                    @else
                        <th scope="col" class="p-2">Bruto</th>
                        <th scope="col" class="p-2">Net</th>
                        <th scope="col" class="p-2">Pembanding</th>
                        <th scope="col" class="p-2">Target bulan penuh</th>
                    @endif
                </tr></thead>
                <tbody>
                    <template x-for="point in (chartData.data || [])" :key="point.date">
                        <tr>
                            <td role="rowheader">
                                <button type="button" class="min-h-11 px-2 tabular-nums font-medium text-primary underline focus-visible:ring-2 focus-visible:ring-ring"
                                    @click="openDay(point)"
                                    x-text="point.date === point.end_date ? point.date : point.date + ' – ' + point.end_date"></button>
                            </td>
                            @if ($chartKind === 'profit')
                                <td class="p-2 tabular-nums" x-text="formatTableNumber(point.profit)"></td>
                                <td class="p-2 tabular-nums" x-text="formatTableNumber(point.margin, 'margin')"></td>
                            @else
                                <td class="p-2 tabular-nums" x-text="formatTableNumber(point.gross)"></td>
                                <td class="p-2 tabular-nums" x-text="formatTableNumber(point.net)"></td>
                                <td class="p-2 tabular-nums" x-text="formatTableNumber(point.prev)"></td>
                                <td class="p-2 tabular-nums" x-text="formatTableNumber(point.target)"></td>
                            @endif
                        </tr>
                    </template>
                </tbody>
            @endif
        </table>
    </div>
</details>
