@php
    /** @var \App\Services\TesterAccess $access */
    $access = app(\App\Services\TesterAccess::class);
    $w = request()->hasSession() ? $access->widget(request()) : null;
@endphp
@if($w)
    {{-- Bar impersonasi UAT: tampil di semua layout persona (app, admin, classroom) saat sesi Uji sebagai aktif. --}}
    <div data-tester-switcher class="shrink-0 bg-slate-900 text-white border-b border-amber-400/40 px-4 sm:px-6 py-2.5 text-xs relative z-[60]">
        <div class="max-w-7xl mx-auto flex flex-col lg:flex-row lg:items-center justify-between gap-2.5">
            <div class="flex flex-wrap items-center gap-2 min-w-0">
                <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full bg-amber-400 text-slate-950 font-black text-[11px]">
                    <span>{{ $w['current_persona']['icon'] }}</span>
                    <span>Sedang menguji sebagai: {{ $w['current_persona']['label'] }}</span>
                </span>
                <span class="text-[11px] text-slate-200 font-medium">
                    ({{ $w['effective_user']->name }} &bull; role: <code class="font-mono text-amber-300">{{ $w['effective_user']->role }}</code>)
                </span>
                @if($w['origin'])
                    <span class="text-[11px] text-slate-400">
                        Admin asal: <strong class="text-white">{{ $w['origin']->name }}</strong>
                    </span>
                @endif
                <span class="text-[11px] text-amber-200/90 bg-white/5 border border-white/10 px-2 py-0.5 rounded-md">
                    Tindakan selama pengujian memakai database lingkungan ini.
                </span>
            </div>

            <div class="flex flex-wrap items-center gap-1.5 shrink-0">
                @foreach($w['personas'] as $key => $p)
                    <form action="{{ route('tester.switch', $key) }}" method="POST" class="contents">
                        @csrf
                        <button type="submit"
                                class="px-2 py-1 rounded-lg text-[11px] font-semibold border transition {{ $w['current'] === $key ? 'bg-amber-400 text-slate-950 border-amber-300 font-bold' : 'bg-slate-800 text-slate-200 border-slate-700 hover:bg-slate-700' }}">
                            {{ $p['icon'] }} {{ $p['label'] }}
                        </button>
                    </form>
                @endforeach

                <form action="{{ route('tester.return') }}" method="POST" class="contents">
                    @csrf
                    <button type="submit"
                            class="px-3 py-1 rounded-lg text-[11px] font-extrabold bg-emerald-400 text-slate-950 hover:bg-emerald-300 border border-emerald-300 transition shadow-xs">
                        &larr; Kembali ke Administrator
                    </button>
                </form>
            </div>
        </div>
    </div>
@endif
