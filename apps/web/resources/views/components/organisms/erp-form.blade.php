@props(['form','organization','query','row'=>null])
@php
    $op = (string) ($form['operation'] ?? '');
    $isDualControl = str_contains($op, '_decide') || $op === 'production_quality';
    $fefoTargets = [];
    if ($op === 'complete' && is_array($row) && is_array($row['recipe_snapshot']['ingredients'] ?? null)) {
        $runs = max(1, (int) ($row['runs'] ?? 1));
        foreach ($row['recipe_snapshot']['ingredients'] as $ing) {
            $unit = (string) ($ing['unit'] ?? 'pcs');
            $scale = match ($unit) {
                'kg', 'l' => 1000000,
                'g', 'ml' => 1000,
                default => 1,
            };
            $rawQty = ((int) ($ing['quantity'] ?? 0)) * $runs;
            $qty = $scale === 1 ? $rawQty : round($rawQty / $scale, 3);
            $fefoTargets[] = ['name' => (string) ($ing['name'] ?? ''), 'unit' => $unit, 'qty' => $qty];
        }
    }
@endphp
<details class="panel erp-action-card"><summary>{{ $form['label'] }}</summary>
@if($isDualControl)
<p class="erp-dual-note">Pemeriksaan / persetujuan wajib dilakukan pengelola lain yang berbeda dari pembuat pengajuan (Dual-Control).</p>
@endif
<form method="post" action="/app/organizations/{{ $organization }}/erp/review" data-erp-form="1" data-erp-op="{{ $op }}" @if($fefoTargets) data-fefo-targets="{{ json_encode($fefoTargets) }}" @endif>@csrf
<input type="hidden" name="form_key" value="{{ $form['key'] }}"><input type="hidden" name="fixed_json" value="{{ json_encode($form['fixed']) }}">
@foreach($query as $key=>$value)<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endforeach
@foreach($form['fields'] as $field)
@if(in_array($field['kind'],['quantity_map','money_map']))
<fieldset data-erp-map="{{ $field['kind'] }}" data-erp-key="{{ $field['key'] }}"><legend>{{ $field['label'] }}</legend>@foreach($field['options'] as $id=>$label)
<label class="field">{{ $label }}<input type="text" inputmode="{{ $field['kind']==='money_map'?'numeric':'decimal' }}" name="values[{{ $field['key'] }}][{{ $id }}]" autocomplete="off"></label>
@endforeach</fieldset>
@elseif($field['kind']==='choice')<label class="field">{{ $field['label'] }}<select name="values[{{ $field['key'] }}]" @required(!$field['optional'])><option value="">Pilih</option>@foreach($field['options'] as $id=>$label)<option value="{{ $id }}">{{ $label }}</option>@endforeach</select></label>
@elseif($field['kind']==='consent')<label><input type="checkbox" name="values[{{ $field['key'] }}]" value="1" required>{{ $field['label'] }}</label>
@else<label class="field">{{ $field['label'] }}<input type="{{ $field['kind']==='date'?'date':($field['kind']==='integer'?'number':'text') }}" name="values[{{ $field['key'] }}]" @required(!$field['optional']) @if($field['kind']==='integer') min="0" step="1" @endif autocomplete="off"></label>@endif
@endforeach<x-atoms.button>Tinjau sebelum mengirim</x-atoms.button></form></details>
