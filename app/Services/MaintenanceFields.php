<?php

namespace App\Services;

class MaintenanceFields
{
    public const TEXT = ['location_text', 'fault', 'diagnosis', 'observations', 'conclusions', 'recommendations', 'fiscal', 'agent'];

    public static function rules(string $prefix = ''): array
    {
        $rules = [
            'measurements' => 'nullable|array|max:100', 'measurements.*' => 'array:name,value,unit',
            'measurements.*.name' => 'required|string|max:150', 'measurements.*.value' => 'nullable|string|max:150',
            'measurements.*.unit' => 'nullable|string|max:50',
            'parts' => 'nullable|array|max:100', 'parts.*' => 'array:name,quantity,status',
            'parts.*.name' => 'required|string|max:200', 'parts.*.quantity' => 'required|numeric|min:0.01',
            'parts.*.status' => 'required|in:cambiado,pendiente,no_aplica',
        ];

        return collect($rules)->mapWithKeys(fn ($rule, $key) => [$prefix.$key => $rule])->all();
    }
}
