@php
    /** @var \App\Services\TesterAccess $access */
    $access = app(\App\Services\TesterAccess::class);
    $w = request()->hasSession() ? $access->widget(request()) : null;
@endphp
@if($w)
    {{-- Widget ganti peran penguji: hanya dirender untuk sesi penguji/peran uji. Tidak memuat kredensial apa pun. --}}
    <div class="fixed bottom-4 left-4 z-[60] max-w-[calc(100vw-2rem)]" data-tester-switcher>
        <details class="group">
            <summary class="list-none cursor-pointer inline-flex items-center gap-2 px-3 py-2 rounded-full bg-slate-900 text-white text-[11px] font-bold shadow-lg border border-white/10 select-none">
                <span>🧪 Mode Penguji</span>
                <span class="px-2 py-0.5 rounded-full bg-amber-400 text-slate-900 text-[10px] font-mono">
                    {{ $w['current'] ? ($w['personas'][$w['current']]['label'] ?? $w['current']) : 'Penguji' }}
                </span>
            </summary>
            <div class="mt-2 w-72 bg-white rounded-2xl border border-slate-200 shadow-xl p-3 space-y-2">
                <p class="text-[11px] text-slate-500 leading-snug">Pilih peran untuk menguji. Identitas penguji Anda dipertahankan dan dapat dikembalikan kapan saja.</p>
                <div class="grid grid-cols-2 gap-1.5">
                    @foreach($w['personas'] as $key => $p)
                        <form action="{{ route('tester.switch', $key) }}" method="POST" class="contents">
                            @csrf
                            <button type="submit"
                                    class="px-2.5 py-1.5 text-[11px] font-semibold rounded-xl border transition flex items-center gap-1.5 {{ $w['current'] === $key ? 'bg-slate-900 text-white border-slate-900' : 'bg-slate-50 text-slate-700 border-slate-200 hover:bg-slate-100' }}">
                                <span>{{ $p['icon'] }}</span><span>{{ $p['label'] }}</span>
                            </button>
                        </form>
                    @endforeach
                </div>
                @if($w['can_return'])
                    <form action="{{ route('tester.return') }}" method="POST">
                        @csrf
                        <button type="submit" class="w-full px-3 py-2 text-[11px] font-bold rounded-xl bg-amber-50 text-amber-900 border border-amber-200 hover:bg-amber-100 transition">
                            ↩ {{ $w['is_anonymous'] ? 'Akhiri sesi uji (keluar)' : 'Kembali ke penguji' }}
                        </button>
                    </form>
                @endif
            </div>
        </details>
    </div>
@endif
