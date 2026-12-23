<?php

namespace Tests\Feature;

use App\Enums\TipoMovimientoPago;
use App\Models\Boleta;
use App\Models\Caja;
use App\Models\MovimientosCaja;
use App\Models\SucursalConfig;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CorteSabadoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'Administrador', 'guard_name' => 'web']);
        $admin = User::factory()->create();
        $admin->assignRole('Administrador');
        Sanctum::actingAs($admin);

        $this->withoutMiddleware(\App\Http\Middleware\CheckCierreDiario::class);
        Caja::factory()->create(['id' => 1]);

        SucursalConfig::create([
            'nombre_sucursal' => 'PRESTAMO EXPRESS MATRIZ',
            'razon_social' => 'CORPORATIVO EXPRESS S.A. DE C.V.',
            'calle_num' => 'Calle 1',
            'colonia' => 'Centro',
            'municipio' => 'Matamoros',
            'estado' => 'Tamaulipas',
            'codigo_postal' => '87380',
            'rfc' => 'XAXX010101000',
            'telefono_1' => '1234567890',
            'tamano_ticket' => '80mm',
            'salida_cartera_de' => '1',
            'salida_cartera_a' => '2',
            'p_comision' => 10,
            'p_iva' => 16,
            'p_avaluo' => 10,
            'p_almacenaje' => 60,
            'p_administracion' => 10,
            'p_custodia' => 10,
            'p_interes_dividido' => 20,
            'p_iva_interes' => 16,
        ]);
    }

    public function test_preview_y_ejecucion_corte_de_sabado_domingo_a_sabado(): void
    {
        // Domingo 2026-12-20 a Sábado 2026-12-26
        $domingo = '2026-12-20';
        $sabado = '2026-12-26';

        $boleta = Boleta::factory()->create([
            'tipo_prestamo' => 'tradicional',
            'estatus' => 'PE',
        ]);

        $boleta->tradicional()->create([
            'refrendo' => 1,
            'fecha_vencimiento' => '2027-01-20',
            'dias_reales' => 30,
            'capital' => 1000,
            'interes' => 200,
            'almacenaje' => 120,
            'administracion' => 20,
            'custodia' => 20,
            'interesdividido' => 12.41,
            'iva_interes' => 27.59,
            'estatus' => 'RE',
            'user_id' => 1,
        ]);

        // Pago del Domingo: almacenaje 120 + recargos 25
        DB::table('pagos')->insert([
            'boleta_id' => $boleta->id,
            'no_pago' => 1,
            'fecha' => $domingo,
            'tipo_movimiento' => TipoMovimientoPago::REFRENDO->value,
            'prestamo' => 1000,
            'capital' => 0,
            'interestotal' => 200,
            'recargosNormal' => 25,
            'recargoscorridos' => 0,
            'importe' => 225,
            'totalPagado' => 225,
            'totalRecibido' => 225,
            'caja_id' => 1,
            'user_id' => 1,
            'estatus' => 'A',
        ]);

        // Pago del Sábado: almacenaje 120 + recargos 15
        DB::table('pagos')->insert([
            'boleta_id' => $boleta->id,
            'no_pago' => 1,
            'fecha' => $sabado,
            'tipo_movimiento' => TipoMovimientoPago::REFRENDO->value,
            'prestamo' => 1000,
            'capital' => 0,
            'interestotal' => 200,
            'recargosNormal' => 15,
            'recargoscorridos' => 0,
            'importe' => 215,
            'totalPagado' => 215,
            'totalRecibido' => 215,
            'caja_id' => 1,
            'user_id' => 1,
            'estatus' => 'A',
        ]);

        $preview = $this->getJson("/api/cierre-diario/corte-sabado/preview?fecha={$sabado}&caja_id=1")
            ->assertOk()
            ->json('data');

        $this->assertTrue($preview['es_sabado']);
        $this->assertEquals($domingo, $preview['fecha_inicio']);
        $this->assertEquals($sabado, $preview['fecha_fin']);
        $this->assertEquals(240.0, (float) $preview['total_almacenaje']);
        $this->assertEquals(40.0, (float) $preview['total_recargos']);
        $this->assertEquals(280.0, (float) $preview['total_salida']);
        $this->assertFalse($preview['ya_ejecutado']);

        // Ejecutar corte de sábado (separado en 2 salidas: Almacenaje y Recargos)
        $this->postJson('/api/cierre-diario/corte-sabado/ejecutar', [
            'fecha' => $sabado,
            'caja_id' => 1,
            'separar_movimientos' => true,
        ])->assertCreated();

        $this->assertEquals(2, MovimientosCaja::where('referencia_id', "SAB-{$sabado}")->count());
        $this->assertEquals(280.0, (float) MovimientosCaja::where('referencia_id', "SAB-{$sabado}")->sum('monto'));

        // No permite ejecutar dos veces para la misma semana
        $this->postJson('/api/cierre-diario/corte-sabado/ejecutar', [
            'fecha' => $sabado,
            'caja_id' => 1,
        ])->assertStatus(422);
    }
}
