@props(['checks'])

@if($checks)
    <section class="rounded-xl border border-slate-200 p-3 text-xs">
        <h4 class="font-semibold text-slate-800">Perfil normativo no início da vigência</h4>
        <ul class="max-h-40 overflow-y-auto divide-y divide-slate-100">
            @foreach($checks as $check)
                <li class="py-2 wrap-anywhere {{ $check['error'] ? 'text-amber-900' : 'text-emerald-800' }}">
                    <strong>{{ $check['name'] }}</strong> · {{ $check['error'] ?? 'Perfil compatível' }}
                </li>
            @endforeach
        </ul>
        <p class="text-slate-600">A atribuição verifica também o regime permitido pela escala. Servidores sem autorização mantêm a jornada anterior.</p>
        @if(auth()->user()->isAdmin() && collect($checks)->contains('error', '!=', null))
            <a href="{{ route('admin.labor-rule-profiles') }}" target="_blank" class="mt-2 inline-block font-semibold text-indigo-700 underline">Consultar perfis normativos</a>
        @endif
    </section>
@endif
