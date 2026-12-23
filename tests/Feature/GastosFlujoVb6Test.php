<?php

namespace Tests\Feature;

use App\Models\Caja;
use App\Models\FlujoConcepto;
use App\Models\MovimientosCaja;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class GastosFlujoVb6Test extends TestCase
{
    use RefreshDatabase;

    private FlujoConcepto $conceptoGasto;
    private FlujoConcepto $conceptoEntrada;
    private FlujoConcepto $conceptoCarteraAnterior;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'Administrador', 'guard_name' => 'web']);
        $this->admin = User::factory()->create();
        $this->admin->assignRole('Administrador');
        Sanctum::actingAs($this->admin);

        $this->withoutMiddleware(\App\Http\Middleware\CheckCierreDiario::class);
        Caja::factory()->create();

        $this->conceptoGasto = FlujoConcepto::create([
            'nombre' => 'GASTOS DE OFICINA',
            'tipo' => 'SALIDA',
            'activo' => true,
        ]);

        $this->conceptoEntrada = FlujoConcepto::create([
            'nombre' => 'REPOSICION DE GASTOS',
            'tipo' => 'ENTRADA',
            'activo' => true,
        ]);

        $this->conceptoCarteraAnterior = FlujoConcepto::forceCreate([
            'id' => 35,
            'nombre' => 'CARTERA SISTEMA ANTERIOR',
            'tipo' => 'SALIDA',
            'activo' => true,
        ]);
    }

    public function test_pago_individual_de_gasto_general(): void
    {
        $gasto = $this->postJson('/api/caja/salida-manual', [
            'monto' => 500,
            'denominaciones' => json_encode(['500' => 1]),
            'concepto_id' => $this->conceptoGasto->id,
            'categoria_flujo' => 'GASTO_GENERAL',
            'observaciones' => 'Luz',
        ])->assertOk()->json('data');

        $this->assertEquals('GASTO_GENERAL', $gasto['categoria_flujo']);
        $this->assertFalse($gasto['pagado']);
        $this->assertEquals('A', $gasto['estatus']);

        $this->getJson('/api/caja/pendientes?tipo=GASTO_GENERAL')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $entrada = $this->postJson('/api/caja/entrada-manual', [
            'monto' => 500,
            'denominaciones' => json_encode(['500' => 1]),
            'concepto_id' => $this->conceptoEntrada->id,
            'es_pago_relacionado' => true,
            'modo_pago' => 'individual',
            'folios_relacionados' => [$gasto['id']],
        ])->assertOk()->json('data');

        $gastoActualizado = MovimientosCaja::find($gasto['id']);
        $this->assertTrue($gastoActualizado->pagado);
        $this->assertEquals($entrada['id'], $gastoActualizado->folio_relacionado_id);

        $this->getJson('/api/caja/pendientes?tipo=GASTO_GENERAL')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_pago_multiple_de_gastos_y_validacion_individual(): void
    {
        $g1 = $this->postJson('/api/caja/salida-manual', [
            'monto' => 200,
            'denominaciones' => json_encode(['200' => 1]),
            'concepto_id' => $this->conceptoGasto->id,
            'categoria_flujo' => 'GASTO_GENERAL',
        ])->assertOk()->json('data');

        $g2 = $this->postJson('/api/caja/salida-manual', [
            'monto' => 300,
            'denominaciones' => json_encode(['200' => 1, '100' => 1]),
            'concepto_id' => $this->conceptoGasto->id,
            'categoria_flujo' => 'GASTO_GENERAL',
        ])->assertOk()->json('data');

        // Rechaza 2 folios en modo individual
        $this->postJson('/api/caja/entrada-manual', [
            'monto' => 500,
            'denominaciones' => json_encode(['500' => 1]),
            'concepto_id' => $this->conceptoEntrada->id,
            'es_pago_relacionado' => true,
            'modo_pago' => 'individual',
            'folios_relacionados' => [$g1['id'], $g2['id']],
        ])->assertStatus(422);

        // Rechaza si el monto no coincide con la suma
        $this->postJson('/api/caja/entrada-manual', [
            'monto' => 400,
            'denominaciones' => json_encode(['200' => 2]),
            'concepto_id' => $this->conceptoEntrada->id,
            'es_pago_relacionado' => true,
            'modo_pago' => 'multiple',
            'folios_relacionados' => [$g1['id'], $g2['id']],
        ])->assertStatus(422);

        // Acepta varios gastos con 1 entrada
        $entrada = $this->postJson('/api/caja/entrada-manual', [
            'monto' => 500,
            'denominaciones' => json_encode(['500' => 1]),
            'concepto_id' => $this->conceptoEntrada->id,
            'es_pago_relacionado' => true,
            'modo_pago' => 'multiple',
            'folios_relacionados' => [$g1['id'], $g2['id']],
        ])->assertOk()->json('data');

        $this->assertTrue(MovimientosCaja::find($g1['id'])->pagado);
        $this->assertTrue(MovimientosCaja::find($g2['id'])->pagado);
        $this->assertEquals($entrada['id'], MovimientosCaja::find($g1['id'])->folio_relacionado_id);
        $this->assertEquals($entrada['id'], MovimientosCaja::find($g2['id'])->folio_relacionado_id);

        // Cancelar la entrada revierte ambos gastos a pendientes
        $this->postJson("/api/caja/movimiento/{$entrada['id']}/cancelar", [
            'motivo_cancelacion' => 'Error de captura',
        ])->assertOk();

        $this->assertEquals('C', MovimientosCaja::find($entrada['id'])->estatus);
        $this->assertFalse(MovimientosCaja::find($g1['id'])->pagado);
        $this->assertNull(MovimientosCaja::find($g1['id'])->folio_relacionado_id);
        $this->assertFalse(MovimientosCaja::find($g2['id'])->pagado);
        $this->assertNull(MovimientosCaja::find($g2['id'])->folio_relacionado_id);
    }

    public function test_comprobar_gxc_y_reporte_gastos_pendientes(): void
    {
        $gPendiente = $this->postJson('/api/caja/salida-manual', [
            'monto' => 150,
            'denominaciones' => json_encode(['100' => 1, '50' => 1]),
            'concepto_id' => $this->conceptoGasto->id,
            'categoria_flujo' => 'GASTO_GENERAL',
            'gasto_por_comprobar' => true,
        ])->assertOk()->json('data');

        $this->assertTrue($gPendiente['gasto_por_comprobar']);

        $this->postJson("/api/caja/movimiento/{$gPendiente['id']}/comprobar-gxc", [
            'observaciones' => 'Factura 123',
        ])->assertOk();

        $this->assertFalse(MovimientosCaja::find($gPendiente['id'])->gasto_por_comprobar);

        // Concepto 35 (Cartera Sistema Anterior) NO debe aparecer en Gastos Pendientes
        $this->postJson('/api/caja/salida-manual', [
            'monto' => 9999,
            'denominaciones' => json_encode(['1000' => 10]),
            'concepto_id' => $this->conceptoCarteraAnterior->id,
            'categoria_flujo' => 'GASTO_GENERAL',
        ])->assertOk();

        $res = $this->getJson('/api/reportes/gastos-pendientes?fecha_corte=' . now()->toDateString())
            ->assertOk()
            ->json();

        $this->assertEquals(150.0, (float) $res['gran_total']);
    }
}
