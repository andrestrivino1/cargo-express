<?php

namespace Tests\Feature;

use App\Enums\ContenedorEstado;
use App\Enums\MovimientoTipo;
use App\Enums\OrdenCargueEstado;
use App\Models\CambioAuditoria;
use App\Models\Contenedor;
use App\Models\MovimientoInventario;
use App\Models\OrdenCargue;
use App\Models\Referencia;
use App\Models\Tarja;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class SalidaCorregirCantidadTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $cliente;

    private Contenedor $contenedor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->admin = User::factory()->create();
        $this->admin->assignRole('administrador');
        $this->cliente = User::factory()->create();
        $this->contenedor = Contenedor::create(['numero' => 'TCKU3821211', 'estado' => ContenedorEstado::EnPatio, 'fecha_ingreso' => now()]);
    }

    private function referencia(string $codigo, int $inicial, int $actual): Referencia
    {
        return Referencia::create([
            'contenedor_id' => $this->contenedor->id, 'cliente_id' => $this->cliente->id, 'codigo' => $codigo,
            'cantidad_inicial' => $inicial, 'cantidad_actual' => $actual, 'unidad_medida' => 'unidades',
            'fecha_ingreso' => now(), 'fecha_salida' => $actual === 0 ? now() : null,
        ]);
    }

    /** @param array<int, array{0: Referencia, 1: int}> $renglones */
    private function salida(array $renglones): Tarja
    {
        $orden = OrdenCargue::create([
            'cliente_id' => $this->cliente->id, 'despachador_id' => $this->admin->id,
            'fecha_despacho' => now(), 'estado' => OrdenCargueEstado::Completada,
        ]);
        $tarja = $orden->tarjas()->create([
            'despachador_id' => $this->admin->id, 'fecha_entrega' => now(), 'conductor' => 'Original',
            'vehiculo' => 'A', 'transportador' => 'T', 'destino' => 'D', 'consecutivo_odc' => random_int(1, 99999),
        ]);
        foreach ($renglones as [$ref, $cantidad]) {
            $tarja->detalles()->create(['referencia_id' => $ref->id, 'cantidad_entregada' => $cantidad]);
        }

        return $tarja;
    }

    private function corregir(Tarja $tarja, array $cantidades, ?User $usuario = null, array $vistas = []): TestResponse
    {
        return $this->actingAs($usuario ?? $this->admin)->put(route('salida.update', $tarja), [
            'fecha_salida' => now()->format('Y-m-d'), 'conductor' => 'Editado', 'placa_vehiculo' => 'A',
            'transportador' => 'T', 'destino' => 'D', 'cantidades' => $cantidades, 'cantidades_vistas' => $vistas,
        ]);
    }

    public function test_reducir_devuelve_saldo_y_reabre_la_referencia(): void
    {
        $ref = $this->referencia('JR6022', 5, 0);
        $tarja = $this->salida([[$ref, 5]]);
        $detalle = $tarja->detalles()->first();

        $this->corregir($tarja, [$detalle->id => 3])->assertRedirect(route('salida.show', $tarja));

        $this->assertSame(3, (int) $detalle->fresh()->cantidad_entregada);
        $this->assertSame(2, (int) $ref->fresh()->cantidad_actual);
        $this->assertNull($ref->fresh()->fecha_salida);
        $mov = MovimientoInventario::sole();
        $this->assertSame(MovimientoTipo::AjustePositivo, $mov->tipo);
        $this->assertSame([2, 2], [(int) $mov->cantidad, (int) $mov->saldo_resultante]);
        $this->assertSame(1, CambioAuditoria::where('auditable_id', $detalle->id)->where('auditable_type', $detalle->getMorphClass())->count());
    }

    public function test_aumentar_descuenta_saldo_y_cierra_al_agotar(): void
    {
        $ref = $this->referencia('JR6022', 5, 2);
        $tarja = $this->salida([[$ref, 3]]);

        $this->corregir($tarja, [$tarja->detalles()->first()->id => 5])->assertSessionHasNoErrors();

        $this->assertSame(0, (int) $ref->fresh()->cantidad_actual);
        $this->assertNotNull($ref->fresh()->fecha_salida);
        $this->assertSame(MovimientoTipo::AjusteNegativo, MovimientoInventario::sole()->tipo);
    }

    public function test_si_una_cantidad_excede_el_saldo_no_se_aplica_nada(): void
    {
        $a = $this->referencia('A', 5, 2);
        $b = $this->referencia('B', 5, 2);
        $tarja = $this->salida([[$a, 3], [$b, 3]]);
        [$da, $db] = $tarja->detalles()->orderBy('id')->get()->all();

        $this->corregir($tarja, [$da->id => 1, $db->id => 6])->assertSessionHasErrors("cantidades.{$db->id}");

        $this->assertSame(3, (int) $da->fresh()->cantidad_entregada);
        $this->assertSame(2, (int) $a->fresh()->cantidad_actual);
        $this->assertSame('Original', $tarja->fresh()->conductor);
        $this->assertSame(0, MovimientoInventario::count());
    }

    public function test_sin_cambio_de_cantidad_no_genera_movimiento(): void
    {
        $tarja = $this->salida([[$this->referencia('A', 5, 2), 3]]);

        $this->corregir($tarja, [$tarja->detalles()->first()->id => 3])->assertSessionHasNoErrors();

        $this->assertSame(0, MovimientoInventario::count());
        $this->assertSame('Editado', $tarja->fresh()->conductor);
    }

    public function test_rechaza_renglon_ajeno_cero_y_referencia_retirada(): void
    {
        $ref = $this->referencia('A', 5, 2);
        $tarja = $this->salida([[$ref, 3]]);
        $propio = $tarja->detalles()->first()->id;
        $ajeno = $this->salida([[$this->referencia('B', 5, 2), 3]])->detalles()->first()->id;

        $this->corregir($tarja, [$ajeno => 1])->assertSessionHasErrors("cantidades.{$ajeno}");
        $this->corregir($tarja, [$propio => 0])->assertSessionHasErrors("cantidades.{$propio}");
        $ref->delete();
        $this->corregir($tarja, [$propio => 1])->assertSessionHasErrors("cantidades.{$propio}");

        $this->assertSame(0, MovimientoInventario::count());
    }

    public function test_formulario_desactualizado_no_deshace_la_correccion_de_otro(): void
    {
        $ref = $this->referencia('A', 5, 0);
        $tarja = $this->salida([[$ref, 5]]);
        $id = $tarja->detalles()->first()->id;
        $this->corregir($tarja, [$id => 3], null, [$id => 5])->assertSessionHasNoErrors();

        // Renglón sin tocar en un formulario viejo: se guarda la cabecera y no la cantidad.
        $this->corregir($tarja, [$id => 5], null, [$id => 5])->assertSessionHasNoErrors();
        $this->assertSame(2, (int) $ref->fresh()->cantidad_actual);

        // Renglón cambiado sobre un dato viejo: se rechaza.
        $this->corregir($tarja, [$id => 4], null, [$id => 5])->assertSessionHasErrors("cantidades.{$id}");
        $this->assertSame(3, (int) $tarja->detalles()->first()->cantidad_entregada);
        $this->assertSame(1, MovimientoInventario::count());
    }

    public function test_reporte_de_salidas_incluye_el_ajuste_de_la_salida(): void
    {
        $tarja = $this->salida([[$this->referencia('JR6022', 5, 0), 5]]);
        $this->corregir($tarja, [$tarja->detalles()->first()->id => 3])->assertSessionHasNoErrors();

        $this->actingAs($this->admin)->get(route('reportes.salidas'))->assertOk()
            ->assertSee('JR6022')->assertSee(MovimientoTipo::AjustePositivo->label());
        $this->actingAs($this->admin)->get(route('reportes.ingresos'))->assertOk()->assertDontSee('JR6022');
    }

    public function test_formulario_muestra_cantidades_y_operaciones_no_puede_corregir(): void
    {
        $tarja = $this->salida([[$this->referencia('JR6022', 5, 2), 3]]);
        $id = $tarja->detalles()->first()->id;

        $this->actingAs($this->admin)->get(route('salida.editar', $tarja))
            ->assertOk()->assertSee('JR6022')->assertSee("cantidades[{$id}]", false);

        $operaciones = User::factory()->create();
        $operaciones->assignRole('operaciones');
        $this->corregir($tarja, [$id => 1], $operaciones)->assertForbidden();
    }
}
