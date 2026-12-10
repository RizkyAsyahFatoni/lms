@props(['variant' => 'cards'])
@php
    /** @var \App\Services\TesterAccess $access */
    $access = app(\App\Services\TesterAccess::class);
    $personas = $access->personas();
    // Interaktif: pengunjung anonim boleh memakai (hanya local/testing). Di staging tombol tampil
    // identik tetapi terkunci sampai penguji login; server tetap memeriksa setiap klik.
    $interactive = $access->anonymousAllowed();

    // Kelas Tailwind ditulis utuh agar ikut ter-scan saat build.
    $card = [
        'purple' => ['btn' => 'hover:bg-purple-50/70 hover:border-purple-300', 'badge' => 'bg-purple-100 text-purple-700 border-purple-200', 'title' => 'group-hover:text-purple-700', 'cta' => 'text-purple-600 group-hover:text-purple-700'],
        'teal' => ['btn' => 'hover:bg-teal-50/70 hover:border-teal-300', 'badge' => 'bg-teal-100 text-teal-700 border-teal-200', 'title' => 'group-hover:text-teal-700', 'cta' => 'text-teal-600 group-hover:text-teal-700'],
        'amber' => ['btn' => 'hover:bg-amber-50/70 hover:border-amber-300', 'badge' => 'bg-amber-100 text-amber-800 border-amber-200', 'title' => 'group-hover:text-amber-800', 'cta' => 'text-amber-700 group-hover:text-amber-800'],
        'sky' => ['btn' => 'hover:bg-sky-50/70 hover:border-sky-300', 'badge' => 'bg-sky-100 text-sky-700 border-sky-200', 'title' => 'group-hover:text-sky-700', 'cta' => 'text-sky-600 group-hover:text-sky-700'],
        'rose' => ['btn' => 'hover:bg-rose-50/70 hover:border-rose-300', 'badge' => 'bg-rose-100 text-rose-700 border-rose-200', 'title' => 'group-hover:text-rose-700', 'cta' => 'text-rose-600 group-hover:text-rose-700'],
    ];
    $pill = [
        'purple' => 'hover:bg-purple-50 hover:text-purple-800 hover:border-purple-300',
        'teal' => 'hover:bg-teal-50 hover:text-teal-800 hover:border-teal-300',
        'amber' => 'hover:bg-amber-50 hover:text-amber-800 hover:border-amber-300',
        'sky' => 'hover:bg-sky-50 hover:text-sky-800 hover:border-sky-300',
        'rose' => 'hover:bg-rose-50 hover:text-rose-800 hover:border-rose-300',
    ];
    $hint = $interactive ? 'Masuk langsung tanpa kata sandi' : 'Khusus penguji: masuk dulu dengan akun penguji';
    $lock = $interactive ? 'cursor-pointer' : 'cursor-not-allowed opacity-60';
@endphp

@if($access->enabled())
    @if($variant === 'pills')
        {{-- Isi-otomatis cepat (kelompok kecil di panel login umum) --}}
        <div class="pt-2 border-t border-slate-100/80" data-quick-access="pills">
            <div class="flex items-center justify-between text-[11px] text-slate-500 mb-1.5">
                <span class="font-medium">Isi otomatis cepat:</span>
                <span class="text-[10px] font-mono text-slate-400">klik untuk langsung masuk</span>
            </div>
            <div class="grid grid-cols-2 gap-1.5">
                @foreach($personas as $key => $p)
                    <form action="{{ route('tester.switch', $key) }}" method="POST" class="contents">
                        @csrf
                        <button type="submit" @disabled(! $interactive) title="{{ $hint }}" aria-label="{{ $p['label'] }} - {{ $hint }}"
                                class="px-2.5 py-1.5 text-[11px] font-semibold rounded-xl bg-slate-50 text-slate-700 border border-slate-200/80 transition flex items-center justify-between group {{ $pill[$p['tone']] }} {{ $lock }}">
                            <span>{{ $p['icon'] }} {{ $p['label'] }}</span>
                            <span class="text-[9px] text-slate-400 font-mono">1-Klik &rarr;</span>
                        </button>
                    </form>
                @endforeach
            </div>
        </div>
    @else
        {{-- Kartu akses cepat mode demo --}}
        <div class="bg-white/95 backdrop-blur-md rounded-3xl p-5 sm:p-6 border border-slate-200/90 shadow-sm space-y-4" data-quick-access="cards">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 border-b border-slate-100 pb-3.5">
                <div class="flex items-center gap-3">
                    <div class="w-9 h-9 rounded-xl bg-gradient-to-tr from-amber-500 to-amber-400 text-white flex items-center justify-center font-bold text-base shadow-xs shadow-amber-500/20 shrink-0">⚡</div>
                    <div>
                        <div class="flex items-center gap-2">
                            <h3 class="text-sm font-bold text-slate-900">Akses Cepat Mode Demo (1-Klik Masuk)</h3>
                            <span class="px-2 py-0.5 rounded-full text-[10px] font-mono font-bold bg-amber-100 text-amber-800 border border-amber-200">FITUR DEMO</span>
                        </div>
                        <p class="text-xs text-slate-500 mt-0.5">Klik salah satu profil peran di bawah untuk langsung masuk otomatis ke dashboard masing-masing.</p>
                    </div>
                </div>
                <div class="inline-flex items-center gap-1.5 text-[11px] font-mono text-slate-500 bg-slate-50 px-3 py-1.5 rounded-xl border border-slate-200/70 shrink-0 self-start sm:self-auto">
                    <span>Tanpa kata sandi</span>
                    <span class="font-bold text-slate-800 bg-white px-1.5 py-0.5 rounded border border-slate-200">mode penguji</span>
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3">
                @foreach($personas as $key => $p)
                    @php $t = $card[$p['tone']]; @endphp
                    <form action="{{ route('tester.switch', $key) }}" method="POST" class="w-full">
                        @csrf
                        <button type="submit" @disabled(! $interactive) title="{{ $hint }}" aria-label="{{ $p['label'] }} - {{ $hint }}"
                                class="w-full h-full text-left p-3.5 rounded-2xl bg-slate-50/80 border border-slate-200/90 transition-all duration-150 group shadow-2xs hover:shadow-sm flex flex-col justify-between {{ $t['btn'] }} {{ $lock }}">
                            <div class="space-y-1.5">
                                <div class="flex items-center justify-between">
                                    <span class="text-base">{{ $p['icon'] }}</span>
                                    <span class="text-[9px] font-mono font-black uppercase px-2 py-0.5 rounded-md border {{ $t['badge'] }}">{{ $p['badge'] }}</span>
                                </div>
                                <div class="text-xs font-bold text-slate-900 transition {{ $t['title'] }}">{{ $p['label'] }}</div>
                                <div class="text-[10px] text-slate-400 leading-tight">{{ $p['note'] }}</div>
                            </div>
                            <div class="mt-3 pt-2.5 border-t border-slate-200/60 flex items-center justify-between text-[11px] font-bold {{ $t['cta'] }}">
                                <span>Masuk {{ $p['label'] }}</span>
                                <span class="group-hover:translate-x-0.5 transition-transform">&rarr;</span>
                            </div>
                        </button>
                    </form>
                @endforeach
            </div>
        </div>
    @endif
@endif
