<x-app-layout>
    <x-slot:header>
        <x-erp.page-header
            title="Peninjauan bukti retur"
            description="Kasus pada cabang dan perusahaan aktif. Penahanan ini belum mencatat penerimaan barang, menyetujui refund, atau memposting jurnal."
            :breadcrumbs="[['label' => 'Finance & Accounting', 'href' => route('finance.index')], ['label' => 'Bukti retur']]"
        />
    </x-slot:header>

    <div class="space-y-5 text-foreground">
        <form action="{{ route('finance.return-evidence.index') }}" method="get" class="flex flex-wrap items-end gap-3">
            <div class="min-w-0 space-y-1">
                <label for="return-reference" class="block text-sm font-medium">Nomor transaksi</label>
                <input id="return-reference" name="order_reference" type="search" maxlength="255" value="{{ $reference }}"
                    class="min-h-[44px] w-full rounded-md border-border bg-background text-foreground focus:ring-ring">
            </div>
            <x-ui.button type="submit" class="min-h-[44px]">Cari transaksi</x-ui.button>
            @if($reference !== null)
                <a href="{{ route('finance.return-evidence.index') }}" class="inline-flex min-h-[44px] items-center rounded-md underline underline-offset-4 focus-visible:ring-2 focus-visible:ring-ring">Tampilkan semua</a>
            @endif
        </form>

        @if(session('review_status'))
            <p role="status" class="rounded-md border border-border bg-card p-3">{{ session('review_status') }}</p>
        @endif
        @if($errors->any())
            <div role="alert" class="rounded-md border border-border bg-card p-3">
                <p class="font-semibold">Peninjauan belum disimpan. Periksa isian dan coba lagi.</p>
                <ul class="list-disc space-y-1 ps-5">
                    @foreach($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <ul class="divide-y divide-border rounded-xl border border-border bg-card" aria-label="Kasus retur tertahan">
            @forelse($cases as $case)
                <li class="space-y-3 p-4">
                    <h2 class="break-words text-base font-semibold tabular-nums">{{ $case->order_reference }}</h2>
                    <p class="text-sm">{{ $case->description }}</p>
                    <p class="text-sm tabular-nums">Ditahan: {{ $case->held_at }}</p>
                    @if(!$case->legal_company || $case->legal_company === 'null')
                        <p class="text-sm">Perusahaan hukum transaksi belum terverifikasi.</p>
                    @endif
                    <p class="text-sm font-semibold">{{ $findings[$case->finding] ?? 'Menunggu peninjauan' }}</p>
                    @if($case->reviewed_at)
                        <p class="break-words text-sm tabular-nums">
                            Bukti terakhir: {{ $case->evidence_reference }} · {{ $case->reviewer_name ?? 'Petugas tercatat di audit' }} · {{ $case->reviewed_at }}
                        </p>
                    @endif
                    <details>
                        <summary class="min-h-[44px] cursor-pointer rounded-md py-3 text-sm font-medium underline underline-offset-4 focus-visible:ring-2 focus-visible:ring-ring">
                            Catat peninjauan <span class="sr-only">untuk {{ $case->order_reference }} ({{ $case->reason_code }})</span>
                        </summary>
                        <form action="{{ route('finance.return-evidence.store') }}" method="post" class="max-w-lg space-y-3">
                            @csrf
                            <input type="hidden" name="order_reference" value="{{ $case->order_reference }}">
                            <input type="hidden" name="reason_code" value="{{ $case->reason_code }}">
                            @php($fieldPrefix = 'return-review-' . $loop->iteration)
                            <div class="space-y-1">
                                <label for="{{ $fieldPrefix }}-finding" class="block text-sm font-medium">Hasil peninjauan</label>
                                <select id="{{ $fieldPrefix }}-finding" name="finding" required class="min-h-[44px] w-full rounded-md border-border bg-background text-foreground focus:ring-ring">
                                    <option value="">Pilih hasil</option>
                                    @foreach($findings as $value => $label)
                                        <option value="{{ $value }}">{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="space-y-1">
                                <label for="{{ $fieldPrefix }}-reference" class="block text-sm font-medium">Referensi bukti internal</label>
                                <input id="{{ $fieldPrefix }}-reference" name="evidence_reference" required maxlength="80"
                                    aria-describedby="{{ $fieldPrefix }}-hint" pattern="[A-Za-z0-9][A-Za-z0-9._\/\-]*"
                                    class="min-h-[44px] w-full rounded-md border-border bg-background text-foreground focus:ring-ring">
                                <p id="{{ $fieldPrefix }}-hint" class="text-sm">Masukkan kode arsip atau tiket internal. Jangan masukkan data pribadi atau isi bukti.</p>
                            </div>
                            <x-ui.button type="submit" class="min-h-[44px]">Simpan peninjauan</x-ui.button>
                        </form>
                    </details>
                </li>
            @empty
                <li class="p-4">Tidak ada kasus retur tertahan yang cocok dengan cakupan dan filter ini.</li>
            @endforelse
        </ul>
        {{ $cases->links() }}
    </div>
</x-app-layout>
