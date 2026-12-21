@foreach(['measurements' => 'Mediciones y lecturas', 'parts' => 'Repuestos y materiales'] as $group => $label)
<details class="maintenance-lines" wire:key="lines-{{ $group }}" @if(count($form[$group] ?? [])) open @endif>
    <summary>{{ $label }}</summary>
    @foreach($form[$group] ?? [] as $index => $line)
        <div class="grid two sheet-inputs" wire:key="{{ $group }}-{{ $index }}">
            <label>{{ $group === 'parts' ? 'Descripción' : 'Parámetro' }}<input wire:model="form.{{ $group }}.{{ $index }}.name" maxlength="{{ $group === 'parts' ? 200 : 150 }}"></label>
            @if($group === 'measurements')
                <label>Valor<input wire:model="form.measurements.{{ $index }}.value" maxlength="150"></label>
                <label>Unidad<input wire:model="form.measurements.{{ $index }}.unit" maxlength="50"></label>
            @else
                <label>Cantidad<input type="number" min="0.01" step="any" wire:model="form.parts.{{ $index }}.quantity"></label>
                <label>Estado<select wire:model="form.parts.{{ $index }}.status"><option value="pendiente">Pendiente</option><option value="cambiado">Cambiado</option><option value="no_aplica">No aplica</option></select></label>
            @endif
            <button type="button" class="button secondary compact" wire:click="removeLine('{{ $group }}', {{ $index }})">Quitar</button>
        </div>
    @endforeach
    <button type="button" class="button secondary compact" wire:click="addLine('{{ $group }}')"><x-icon name="plus"/> {{ $group === 'parts' ? 'Agregar repuesto' : 'Agregar medición' }}</button>
</details>
@endforeach
