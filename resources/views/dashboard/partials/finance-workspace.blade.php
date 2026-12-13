<section aria-labelledby="finance-summary-heading" class="rounded-lg border border-border bg-card p-4 sm:p-5">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <h2 id="finance-summary-heading" class="text-lg font-semibold text-foreground">Ringkasan jurnal</h2>
            <p class="text-sm text-muted-foreground">Status posting di cabang ini. Jurnal tanpa cabang tidak termasuk.</p>
        </div>
        @if (in_array(auth()->user()?->role?->name, ['Owner', 'Manager', 'Finance', 'Admin'], true))
            <a href="{{ route('finance.journals.index') }}" wire:navigate class="inline-flex min-h-11 items-center rounded-lg bg-primary px-3 text-sm font-semibold text-primary-foreground focus-visible:ring-2 focus-visible:ring-ring">
                Buka modul jurnal
            </a>
        @endif
    </div>
    @if ($financeData === null)
        <p class="mt-4 text-sm text-muted-foreground">Ringkasan belum tersedia karena perusahaan aktif belum ditetapkan.</p>
    @else
    <dl class="my-4 flex flex-wrap gap-x-8 gap-y-3 border-y border-border py-3">
        <div><dt class="text-sm text-muted-foreground">Sudah diposting</dt><dd class="text-xl font-semibold tabular-nums">{{ $financeData['posted'] }}</dd></div>
        <div><dt class="text-sm text-muted-foreground">Draf / menunggu persetujuan</dt><dd class="text-xl font-semibold tabular-nums">{{ $financeData['awaiting'] }}</dd></div>
    </dl>
    @if ($financeData['recent']->isEmpty())
        <p class="text-sm text-muted-foreground">Belum ada jurnal pada cabang ini untuk perusahaan aktif.</p>
    @else
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="text-muted-foreground"><tr>
                    <th scope="col" class="p-2">Jurnal terbaru</th>
                    <th scope="col" class="p-2">Tanggal posting</th>
                    <th scope="col" class="p-2">Status</th>
                </tr></thead>
                <tbody class="divide-y divide-border">
                    @foreach ($financeData['recent'] as $journal)
                        <tr><td class="p-2 font-medium">{{ $journal->journal_number }}</td>
                            <td class="p-2 tabular-nums">{{ $journal->posting_date?->translatedFormat('d M Y') ?? '—' }}</td>
                            <td class="p-2">{{ $journal->status->value }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
    @endif
</section>
