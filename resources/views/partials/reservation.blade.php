@if($i->duplicate_pending)
    <div class="detail-review-note">Posible duplicado. El supervisor debe confirmar el equipo antes de sincronizar.</div>
@endif
@if(config('mobile.enabled') && $role === 'tecnico' && $i->remote_id && ! $i->reserved_by && in_array($i->status, ['borrador','observado']) && ! $i->pending_review)
    <div class="detail-review-note">Solo lectura. Abre este Kardex con conexión para reservarlo en este dispositivo.</div>
@endif
@if($i->reserved_by)
    <div class="detail-review-note">
        En edición por {{ $i->editor?->name }}@if($i->reserved_by === auth()->id() && (config('mobile.enabled') ? $i->reservation_device !== 'here' : $i->reservation_device)) · Otro dispositivo @endif
        @if($role === 'supervisor')
            <form method="POST" action="{{ route('interventions.unlock', $i) }}">@csrf
                <button data-online-only class="button secondary compact">Liberar reserva</button>
            </form>
        @endif
    </div>
@endif
@if($i->has_conflict && $role === 'supervisor')
    <section class="detail-review">
        <h2>Conflicto – revisar</h2>
        <p>La ficha principal conserva la versión del servidor. Compara los cambios del dispositivo antes de continuar.</p>
        @foreach(\Illuminate\Support\Facades\DB::table('sync_operations')->where('intervention_id', $i->id)->whereNotNull('payload')->whereNotNull('receipt')->get() as $change)
            @php($copy = json_decode($change->payload, true))
            <details>
                <summary>{{ \App\Models\User::find($change->user_id)?->name ?? 'Técnico' }} · {{ $change->created_at }} · Versión {{ $copy['version'] }}</summary>
                <dl class="detail-fields">
                    @foreach(['date'=>'Fecha','location_text'=>'Ubicación','fault'=>'Falla','diagnosis'=>'Diagnóstico','observations'=>'Observaciones','conclusions'=>'Conclusiones','recommendations'=>'Recomendaciones','fiscal'=>'Fiscal','agent'=>'Responsable'] as $field=>$title)
                        <div><dt>{{ $title }}</dt><dd>{{ $copy[$field] ?? '—' }}</dd></div>
                    @endforeach
                    @foreach($copy['activities'] as $k=>$activity)
                        <div><dt>{{ $i->activities[$k]->name ?? 'Actividad '.($k+1) }}</dt>
                            <dd>{{ $results[$activity['result']] }} · {{ $activity['performed_on'] ?? '' }} {{ $activity['notes'] ?? '' }}
                                @foreach($activity['photos'] as $uuid)<a data-online-only target="_blank" href="{{ route('conflicts.photo', [$i, $uuid]) }}">Foto {{ $loop->iteration }}</a>@endforeach
                            </dd>
                        </div>
                    @endforeach
                    @foreach($copy['measurements'] ?? [] as $m)<div><dt>{{ $m['name'] }}</dt><dd>{{ $m['value'] }} {{ $m['unit'] }}</dd></div>@endforeach
                    @foreach($copy['parts'] ?? [] as $part)<div><dt>{{ $part['name'] }}</dt><dd>{{ $part['quantity'] }} · {{ $part['status'] }}</dd></div>@endforeach
                </dl>
            </details>
        @endforeach
    </section>
@endif
