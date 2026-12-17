<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateSalidaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ($this->user()?->hasAnyRole(['administrador', 'coordinador']) === true)
            || ($this->user()?->can('salida.crear') ?? false);
    }

    /**
     * Datos de cabecera/transporte y cantidades despachadas. La pertenencia de cada
     * renglón y el saldo se validan en SalidaMercanciaService, con las filas bloqueadas.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'nit' => ['nullable', 'string', 'max:30'],
            'fecha_salida' => ['required', 'date'],
            'conductor' => ['required', 'string', 'max:150'],
            'conductor_cedula' => ['nullable', 'string', 'max:20'],
            'placa_vehiculo' => ['required', 'string', 'max:20'],
            'transportador' => ['required', 'string', 'max:150'],
            'destino' => ['required', 'string', 'max:150'],
            'observaciones' => ['nullable', 'string'],

            // [tarja_detalle_id => nueva cantidad]. Lo que no se envía, no se toca.
            'cantidades' => ['nullable', 'array'],
            'cantidades.*' => ['required', 'integer', 'min:1'],
            // Lo que mostraba el formulario al abrirse, para detectar ediciones simultáneas.
            'cantidades_vistas' => ['nullable', 'array'],
            'cantidades_vistas.*' => ['required', 'integer'],

            // Reemplazo opcional de evidencias.
            'foto_mercancia' => ['nullable', 'image', 'mimes:jpg,jpeg,png', 'max:10240'],
            'foto_conductor' => ['nullable', 'image', 'mimes:jpg,jpeg,png', 'max:10240'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'placa_vehiculo' => 'placa del vehículo',
            'cantidades.*' => 'cantidad',
        ];
    }
}
