<?php

namespace Tests\Feature;

use App\Models\Caja;
use App\Models\FlujoConcepto;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ArqueoCajaVb6Test extends TestCase
{
    use RefreshDatabase;

    private FlujoConcepto $conceptoEntrada;
    private FlujoConcepto $conceptoGasto;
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

        $this->conceptoEntrada = FlujoConcepto::create([
            'nombre' => 'FONDO / ENTRADA',
            'tipo' => 'ENTRADA',
            'activo' => true,
        ]);

        $this->conceptoGasto = FlujoConcepto::create([
            'nombre' => 'GASTOS OFICINA',
            'tipo' => 'SALIDA',
            'activo' => true,
        ]);
    }

    public function test_resumen_arqueo_excluye_cancelados_y_calcula_cuadre_y_contador(): void
    {
        $hoy = now()->toDateString();

        // Entrada de $1,000
        $this->postJson('/api/caja/entrada-manual', [
            'monto' => 1000,
            'denominaciones' => json_encode(['1000' => 1]),
            'concepto_id' => $this->conceptoEntrada->id,
            'fecha' => $hoy,
        ])->assertOk();

        // Gasto de $200
        $this->postJson('/api/caja/salida-manual', [
            'monto' => 200,
            'denominaciones' => json_encode(['200' => 1]),
            'concepto_id' => $this->conceptoGasto->id,
            'categoria_flujo' => 'GASTO_GENERAL',
            'fecha' => $hoy,
        ])->assertOk();

        // Gasto de $150 que se cancela (NO debe restar en el arqueo)
        $gastoCancelado = $this->postJson('/api/caja/salida-manual', [
            'monto' => 150,
            'denominaciones' => json_encode(['100' => 1, '50' => 1]),
            'concepto_id' => $this->conceptoGasto->id,
            'categoria_flujo' => 'GASTO_GENERAL',
            'fecha' => $hoy,
        ])->assertOk()->json('data');

        $this->postJson("/api/caja/movimiento/{$gastoCancelado['id']}/cancelar", [
            'motivo_cancelacion' => 'Prueba cancelación',
        ])->assertOk();

        // Resumen debe mostrar $800.00 ($1000 - $200)
        $resumen = $this->getJson("/api/caja/arqueo/resumen?caja_id=1&fecha={$hoy}")
            ->assertOk()
            ->json('data');

        $this->assertEquals(800.0, (float) $resumen['importe_sistema']);
        $this->assertEquals(1, $resumen['siguiente_contador']);

        // Arqueo 1: CUADRADO usando monedas M100 y M50 (nuevas de VB6) + billete 500 + moneda 100 + 2x50 + 5x20 = 800
        $a1 = $this->postJson('/api/caja/arqueo', [
            'caja_id' => 1,
            'fecha_arqueo' => $hoy,
            'desglose' => [
                'billetes' => ['500' => 1],
                'monedas' => ['100' => 1, '50' => 2, '20' => 5],
            ],
        ])->assertCreated()->json('arqueo');

        $this->assertEquals(1, $a1['contador']);
        $this->assertEquals(800.0, (float) $a1['importe_arqueo']);
        $this->assertEquals(0.0, (float) $a1['diferencia']);
        $this->assertEquals('CUADRADO', $a1['estado_cuadre']);

        // Arqueo 2: FALTANTE ($750 vs $800), contador incremental = 2
        $a2 = $this->postJson('/api/caja/arqueo', [
            'caja_id' => 1,
            'fecha_arqueo' => $hoy,
            'observaciones' => 'Faltaron $50',
            'desglose' => [
                'billetes' => ['500' => 1, '200' => 1],
                'monedas' => ['50' => 1],
            ],
        ])->assertCreated()->json('arqueo');

        $this->assertEquals(2, $a2['contador']);
        $this->assertEquals(-50.0, (float) $a2['diferencia']);
        $this->assertEquals('FALTANTE', $a2['estado_cuadre']);

        // Historial devuelve ambos arqueos
        $this->getJson("/api/caja/arqueos?caja_id=1&fecha_inicio={$hoy}&fecha_fin={$hoy}")
            ->assertOk()
            ->assertJsonCount(2, 'data.data');
    }
}
