@php
    /** @var \App\Services\TesterAccess $access */
    $access = app(\App\Services\TesterAccess::class);
    $menu = request()->hasSession() ? $access->headerMenu(request()) : null;
@endphp
@if($menu)
    <div data-uat-role-dropdown class="relative" x-data="{ open: false }" @click.away="open = false" @keydown.escape.window="open = false">
        <button type="button"
                data-uat-role-toggle
                @click="open = !open"
                :aria-expanded="open.toString()"
                aria-haspopup="menu"
                class="inline-flex items-center gap-1.5 px-2.5 sm:px-3 py-1.5 rounded-xl text-xs font-bold border transition shadow-2xs {{ $menu['is_impersonating'] ? 'bg-amber-50 text-amber-950 border-amber-300 hover:bg-amber-100' : 'bg-white text-slate-800 border-slate-200 hover:bg-slate-50 hover:border-slate-300' }}">
            @if($menu['is_impersonating'])
                <span class="w-2 h-2 rounded-full bg-amber-500 shrink-0"></span>
            @endif
            <span class="max-w-[120px] sm:max-w-none truncate">{{ $menu['active_label'] }}</span>
            <span aria-hidden="true" class="text-[10px] leading-none text-slate-500 transition-transform" :class="open ? 'rotate-180' : ''">▾</span>
        </button>

        <div x-show="open"
             x-transition:enter="transition ease-out duration-100"
             x-transition:enter-start="opacity-0 scale-95"
             x-transition:enter-end="opacity-100 scale-100"
             x-transition:leave="transition ease-in duration-75"
             x-transition:leave-start="opacity-100 scale-100"
             x-transition:leave-end="opacity-0 scale-95"
             style="display: none;"
             role="menu"
             data-uat-role-menu
             class="absolute right-0 mt-2 w-56 max-w-[calc(100vw-1.5rem)] bg-white rounded-2xl border border-slate-200 shadow-xl py-1.5 z-50">
            <div class="px-3 py-2 border-b border-slate-100">
                <p class="text-[11px] font-bold text-slate-900">Uji sebagai</p>
                <p class="text-[10px] text-slate-500 mt-0.5">Tindakan memakai database lingkungan ini.</p>
            </div>

            <div class="py-1">
                @foreach($menu['personas'] as $key => $p)
                    <form action="{{ route('tester.switch', $key) }}" method="POST">
                        @csrf
                        <button type="submit"
                                role="menuitem"
                                data-uat-role-option="{{ $key }}"
                                class="w-full px-3 py-2 text-left text-xs font-semibold flex items-center justify-between gap-2 transition {{ $menu['current'] === $key ? 'bg-amber-50 text-amber-950 font-bold' : 'text-slate-700 hover:bg-slate-50 hover:text-slate-900' }}">
                            <span class="flex items-center gap-2 min-w-0">
                                <span aria-hidden="true">{{ $p['icon'] }}</span>
                                <span class="truncate">{{ $p['label'] }}</span>
                            </span>
                            @if($menu['current'] === $key)
                                <span class="text-[10px] font-bold text-amber-700 shrink-0">Aktif</span>
                            @endif
                        </button>
                    </form>
                @endforeach
            </div>

            @if($menu['is_impersonating'])
                <div class="border-t border-slate-100 pt-1 px-2 pb-1">
                    <form action="{{ route('tester.return') }}" method="POST">
                        @csrf
                        <button type="submit"
                                role="menuitem"
                                class="w-full px-3 py-2 rounded-xl text-xs font-bold text-emerald-950 bg-emerald-100 hover:bg-emerald-200 transition text-left">
                            &larr; Kembali ke Administrator
                        </button>
                    </form>
                </div>
            @endif
        </div>
    </div>
@endif
