@php
    /** @var \App\Services\TesterAccess $access */
    $access = app(\App\Services\TesterAccess::class);
    $panel = request()->hasSession() ? $access->adminPanel(request()) : null;
@endphp
@if($panel)
    @php
        $btnTone = [
            'purple' => 'bg-purple-50 text-purple-900 border-purple-200 hover:bg-purple-100',
            'teal'   => 'bg-teal-50 text-teal-900 border-teal-200 hover:bg-teal-100',
            'amber'  => 'bg-amber-50 text-amber-900 border-amber-200 hover:bg-amber-100',
            'sky'    => 'bg-sky-50 text-sky-900 border-sky-200 hover:bg-sky-100',
            'rose'   => 'bg-rose-50 text-rose-900 border-rose-200 hover:bg-rose-100',
            'indigo' => 'bg-indigo-50 text-indigo-900 border-indigo-200 hover:bg-indigo-100',
        ];
    @endphp
    <section data-uat-admin-panel class="bg-white rounded-2xl border border-amber-200/90 shadow-2xs p-4 sm:p-5 space-y-3">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 border-b border-slate-100 pb-3">
            <div>
                <div class="flex items-center gap-2">
                    <span class="text-sm font-black text-slate-900">Uji sebagai</span>
                    <span class="px-2 py-0.5 rounded-full text-[10px] font-mono font-bold bg-amber-100 text-amber-900 border border-amber-200">MODE UAT</span>
                </div>
                <p class="text-xs text-slate-500 mt-0.5">
                    Pilih peran uji sintetis tanpa keluar atau memasukkan sandi ulang. Tindakan selama pengujian memakai database lingkungan ini.
                </p>
            </div>
            <span class="text-[11px] font-mono text-slate-500 bg-slate-50 px-2.5 py-1 rounded-lg border border-slate-200 shrink-0 self-start sm:self-auto">
                {{ count($panel['personas']) }} Peran Didukung
            </span>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-2.5">
            @foreach($panel['personas'] as $key => $p)
                <form action="{{ route('tester.switch', $key) }}" method="POST" class="contents">
                    @csrf
                    <button type="submit"
                            class="w-full text-left p-3 rounded-xl border transition flex items-start justify-between gap-2 {{ $btnTone[$p['tone']] ?? 'bg-slate-50 text-slate-800 border-slate-200 hover:bg-slate-100' }}">
                        <div class="min-w-0">
                            <div class="flex items-center gap-1.5 font-bold text-xs">
                                <span>{{ $p['icon'] }}</span>
                                <span class="truncate">{{ $p['label'] }}</span>
                            </div>
                            <p class="text-[11px] opacity-80 mt-0.5 leading-snug">{{ $p['note'] }}</p>
                        </div>
                        <span class="text-[10px] font-mono font-bold shrink-0 px-1.5 py-0.5 rounded bg-white/80 border border-current/15">
                            {{ $p['role'] }} &rarr;
                        </span>
                    </button>
                </form>
            @endforeach
        </div>
    </section>
@endif
