<?php

namespace App\Services;

use App\Enums\DocumentoCategoria;
use App\Enums\OrdenCargueEstado;
use App\Exceptions\SalidaDuplicadaException;
use App\Models\OrdenCargue;
use App\Models\Referencia;
use App\Models\Tarja;
use App\Models\TarjaDetalle;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class SalidaMercanciaService
{
    /** Ámbito de idempotencia para el registro de salidas. */
    private const IDEMPOTENCY_SCOPE = 'salida';

    public function __construct(
        private readonly MovimientoInventarioService $movimientos,
        private readonly ConsecutivoService $consecutivos,
        private readonly IdempotencyService $idempotencia,
        private readonly AuditoriaService $auditoria,
    ) {}

    /**
     * Registra una salida de mercancía consolidada: descuenta inventario de forma
     * atómica, registra los movimientos de salida, asigna el consecutivo ODC y
     * guarda las evidencias fotográficas (mercancía y conductor).
     *
     * @param  array<string, mixed>  $data
     * @param  array{mercancia: UploadedFile, conductor: UploadedFile}  $fotos
     *
     * Idempotencia: si el mismo intento (idempotency_key) ya generó una salida,
     * no se crea otra; se lanza {@see SalidaDuplicadaException} con el id de la
     * tarja existente para que el controlador redirija a la ODC ya creada.
     *
     * @throws ValidationException si el saldo disponible es insuficiente.
     * @throws SalidaDuplicadaException si el intento ya fue procesado.
     */
    public function registrar(array $data, array $fotos, User $despachador): Tarja
    {
        return DB::transaction(function () use ($data, $fotos, $despachador) {
            // Barrera de idempotencia: primera sentencia de la transacción. Si el
            // token ya existía, este intento es un reenvío → redirigir a la ODC creada.
            $token = $data['idempotency_key'];
            if (! $this->idempotencia->reservar($token, self::IDEMPOTENCY_SCOPE, $despachador->id)) {
                $existenteId = $this->idempotencia->recursoReservado($token, self::IDEMPOTENCY_SCOPE);

                if ($existenteId === null) {
                    // Otra petición reservó el token pero aún no confirma la salida.
                    throw ValidationException::withMessages([
                        'idempotency_key' => 'El registro está en proceso. Intente de nuevo en unos segundos.',
                    ]);
                }

                throw new SalidaDuplicadaException($existenteId);
            }

            // Guardar/actualizar el NIT en el cliente para que el ODC lo muestre y
            // quede precargado en futuras salidas.
            if (! empty($data['nit'])) {
                User::whereKey($data['cliente_id'])->update(['nit' => $data['nit']]);
            }

            $ordenCargue = OrdenCargue::create([
                'cliente_id' => $data['cliente_id'],
                'despachador_id' => $despachador->id,
                'fecha_despacho' => $data['fecha_salida'],
                'estado' => OrdenCargueEstado::Pendiente,
                'notas' => $data['observaciones'] ?? null,
            ]);

            $tarja = $ordenCargue->tarjas()->create([
                'despachador_id' => $despachador->id,
                'fecha_entrega' => $data['fecha_salida'],
                'observaciones' => $data['observaciones'] ?? null,
                'vehiculo' => $data['placa_vehiculo'],
                'conductor' => $data['conductor'],
                'conductor_cedula' => $data['conductor_cedula'] ?? null,
                'transportador' => $data['transportador'],
                'destino' => $data['destino'],
                'consecutivo_odc' => $this->consecutivos->siguiente('odc'),
            ]);

            foreach ($data['detalles'] as $detalle) {
                $cantidad = (int) $detalle['cantidad'];

                // Bloqueo de fila para evitar saldos negativos en concurrencia.
                $referencia = Referencia::query()
                    ->whereKey($detalle['referencia_id'])
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($cantidad > $referencia->cantidad_actual) {
                    throw ValidationException::withMessages([
                        'detalles' => "Saldo insuficiente para la referencia {$referencia->codigo}. ".
                            "Disponible: {$referencia->cantidad_actual}, solicitado: {$cantidad}.",
                    ]);
                }

                $referencia->decrement('cantidad_actual', $cantidad);
                $referencia->refresh();

                if ((int) $referencia->cantidad_actual === 0) {
                    $referencia->update(['fecha_salida' => now()]);
                }

                $tarja->detalles()->create([
                    'referencia_id' => $referencia->id,
                    'cantidad_entregada' => $cantidad,
                    'ubicacion_origen_id' => $referencia->ubicacion_patio_id,
                ]);

                $this->movimientos->registrarSalida(
                    $referencia,
                    $cantidad,
                    $despachador,
                    $tarja,
                    $data['observaciones'] ?? null,
                );
            }

            $carpeta = "salidas/{$tarja->id}";
            $tarja->guardarArchivo($fotos['mercancia'], $carpeta, 'foto', DocumentoCategoria::FotoMercancia->value);
            $tarja->guardarArchivo($fotos['conductor'], $carpeta, 'foto', DocumentoCategoria::FotoConductor->value);

            $ordenCargue->update(['estado' => OrdenCargueEstado::Completada]);

            // Enlazar el token con la salida creada para resolver reenvíos futuros.
            $this->idempotencia->asociarRecurso($token, $tarja->id);

            return $tarja;
        });
    }

    /**
     * Corrige las cantidades despachadas de una salida ya registrada. Solo la
     * diferencia afecta el inventario: despachar menos devuelve saldo y despachar
     * más lo descuenta. Cada corrección deja un movimiento de ajuste y auditoría.
     *
     * Es atómico: si una cantidad falla, no se aplica ninguna.
     *
     * @param  array<int|string, int|string>  $cantidades  [tarja_detalle_id => nueva cantidad]
     * @param  array<int|string, int|string>  $vistas  [tarja_detalle_id => cantidad que mostraba el formulario]
     *
     * @throws ValidationException si un renglón es ajeno, su referencia fue retirada, no hay saldo
     *                             u otra persona lo cambió mientras el formulario estaba abierto.
     */
    public function corregirCantidades(Tarja $tarja, array $cantidades, User $usuario, array $vistas = []): void
    {
        if ($cantidades === []) {
            return;
        }

        DB::transaction(function () use ($tarja, $cantidades, $usuario, $vistas) {
            $detalles = $tarja->detalles()
                ->whereIn('id', array_keys($cantidades))
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach (array_keys($cantidades) as $detalleId) {
                if (! $detalles->has($detalleId)) {
                    throw ValidationException::withMessages([
                        "cantidades.{$detalleId}" => 'El renglón no pertenece a esta salida.',
                    ]);
                }
            }

            // Primero las reducciones: si la misma referencia está en dos renglones,
            // el saldo que libera uno queda disponible para el otro.
            $ordenados = $detalles->sortBy(
                fn (TarjaDetalle $d) => (int) $cantidades[$d->id] - $d->cantidad_entregada
            );

            foreach ($ordenados as $detalle) {
                $anterior = (int) $detalle->cantidad_entregada;
                $nueva = (int) $cantidades[$detalle->id];
                $adicional = $nueva - $anterior;

                // El formulario envía todos los renglones: uno que el usuario no tocó
                // no debe deshacer la corrección que otra persona hizo entretanto.
                $vista = isset($vistas[$detalle->id]) ? (int) $vistas[$detalle->id] : $anterior;

                if ($adicional === 0 || $nueva === $vista) {
                    continue;
                }

                if ($vista !== $anterior) {
                    throw ValidationException::withMessages([
                        "cantidades.{$detalle->id}" => "Otra persona cambió esta cantidad de {$vista} a {$anterior} mientras usted editaba. Abra de nuevo la salida y revise antes de corregir.",
                    ]);
                }

                $referencia = Referencia::withTrashed()
                    ->whereKey($detalle->referencia_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($referencia->trashed()) {
                    throw ValidationException::withMessages([
                        "cantidades.{$detalle->id}" => "La referencia {$referencia->codigo} fue retirada del inventario; su cantidad no se puede corregir.",
                    ]);
                }

                if ($adicional > $referencia->cantidad_actual) {
                    throw ValidationException::withMessages([
                        "cantidades.{$detalle->id}" => "Saldo insuficiente para la referencia {$referencia->codigo}. ".
                            'Máximo que puede despachar en este renglón: '.($anterior + $referencia->cantidad_actual).'.',
                    ]);
                }

                $saldo = $referencia->cantidad_actual - $adicional;
                $referencia->update([
                    'cantidad_actual' => $saldo,
                    'fecha_salida' => $saldo === 0 ? ($referencia->fecha_salida ?? now()) : null,
                ]);

                $detalle->cantidad_entregada = $nueva;
                $this->auditoria->registrarCambios($detalle, $usuario); // antes de guardar: compara con el original
                $detalle->save();

                $this->movimientos->registrarAjuste(
                    $referencia,
                    -$adicional,
                    $usuario,
                    $tarja,
                    "Corrección de cantidad en salida ODC-{$tarja->consecutivo_odc}: {$anterior} → {$nueva}",
                );
            }
        });
    }

    /**
     * Reemplaza una evidencia (foto_mercancia / foto_conductor) por una nueva,
     * borrando la anterior del disco. Conserva la categoría.
     */
    public function reemplazarFoto(Tarja $tarja, string $categoria, UploadedFile $archivo): void
    {
        $anterior = $tarja->photos()->where('categoria', $categoria)->first();
        if ($anterior) {
            Storage::disk('public')->delete($anterior->ruta);
            $anterior->delete();
        }

        $tarja->guardarArchivo($archivo, "salidas/{$tarja->id}", 'foto', $categoria);
    }

    /**
     * Lista las salidas (tarjas con consecutivo ODC) paginadas.
     */
    public function listar(array $filtros)
    {
        $query = Tarja::query()
            ->whereNotNull('consecutivo_odc')
            ->with(['ordenCargue.cliente', 'despachador']);

        if (! empty($filtros['cliente_id'])) {
            $query->whereHas('ordenCargue', fn ($q) => $q->where('cliente_id', $filtros['cliente_id']));
        }

        return $query->orderByDesc('consecutivo_odc')->paginate(15);
    }
}
