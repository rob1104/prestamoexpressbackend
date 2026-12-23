<?php

namespace Tests\Feature;

use App\Models\CierreDiario;
use App\Models\FlujoConcepto;
use App\Models\MovimientosCaja;
use App\Models\SucursalConfig;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CorteDiarioReportesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $role = Role::create(['name' => 'Administrador', 'guard_name' => 'web']);
        $this->admin = User::factory()->create(['active' => true]);
        $this->admin->assignRole($role);
        Sanctum::actingAs($this->admin);

        SucursalConfig::create([
            'no_sucursal' => 1,
            'nombre_sucursal' => 'PRESTAMO EXPRESS SEXTA',
            'hora_cierre' => '19:00:00',
            'razon_social' => 'CORPORATIVO EXPRESS S.A. DE C.V.',
            'calle_num' => 'AVE. SEXTA #218 A',
            'colonia' => 'MODERNO',
            'municipio' => 'MATAMOROS',
            'estado' => 'TAMAULIPAS',
            'codigo_postal' => '87380',
            'rfc' => 'CEX090824J25',
            'telefono_1' => '8688179043',
            'tomar_festivos' => 'SI',
            'tamano_ticket' => 'CORTO',
            'salida_cartera_de' => 'DOM',
            'salida_cartera_a' => 'LUN',
            'min_pago_facil' => 400.00,
            'costo_reporte_extravio' => 10.00,
            'dias_adjudicar' => 15,
            'capital_trabajo' => 1000000.00,
            'p_comision' => 20.00,
            'p_iva' => 16.00,
            'p_avaluo' => 10.00,
            'p_almacenaje' => 6.00,
            'p_administracion' => 3.57,
            'p_custodia' => 4.00,
            'p_interes_dividido' => 4.50,
            'p_iva_interes' => 1.93,
        ]);

        DB::table('cajas')->insert([
            'id' => 1,
            'numero' => 1,
            'nombre' => 'CAJA 1',
            'saldo_actual' => 50000.00,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Dejar cerrado hasta ayer para que el siguiente corte cierre HOY
        CierreDiario::create([
            'fecha_cierre' => now()->subDay()->toDateString(),
            'user_id' => $this->admin->id,
        ]);

        $conceptoGasto = FlujoConcepto::create(['nombre' => 'GASTOS DE OFICINA', 'tipo' => 'SALIDA', 'activo' => true]);
        $conceptoEntrada = FlujoConcepto::create(['nombre' => 'PRESTAMO SUCURSAL', 'tipo' => 'ENTRADA', 'activo' => true]);

        MovimientosCaja::create([
            'caja_id' => 1,
            'user_id' => $this->admin->id,
            'flujo_concepto_id' => $conceptoGasto->id,
            'tipo' => 'SALIDA',
            'monto' => 350.00,
            'observaciones' => 'COMPRA DE PAPELERIA',
            'recibido_por' => 'JUAN',
            'entregado_por' => 'CAJA 1',
            'autorizado_por' => 'ADMIN',
        ]);

        MovimientosCaja::create([
            'caja_id' => 1,
            'user_id' => $this->admin->id,
            'flujo_concepto_id' => $conceptoEntrada->id,
            'tipo' => 'ENTRADA',
            'monto' => 5000.00,
            'observaciones' => 'ENTRADA PRESTAMO MATRIZ',
            'recibido_por' => 'CAJA 1',
            'entregado_por' => 'MATRIZ',
            'autorizado_por' => 'ADMIN',
        ]);
    }

    public function test_corte_diario_de_hoy_y_descarga_de_los_7_reportes_pdf_vb6(): void
    {
        // 1. Ejecutar corte de hoy
        $res = $this->postJson('/api/cierre-diario/procesar')
            ->assertStatus(200)
            ->assertJsonFragment(['status' => 'success']);

        $this->assertEquals(now()->toDateString(), $res->json('fecha_corte'));
        $reportes = $res->json('reportes');
        $this->assertCount(7, $reportes);

        // 2. Verificar que las 7 URLs firmadas generan PDF real (HTTP 200, application/pdf)
        foreach ($reportes as $rep) {
            $parsed = parse_url($rep['url']);
            $uri = $parsed['path'] . (isset($parsed['query']) ? '?' . $parsed['query'] : '');

            $pdfRes = $this->get($uri);
            $pdfRes->assertStatus(200);
            $this->assertStringContainsString(
                'application/pdf',
                (string) $pdfRes->headers->get('content-type'),
                "El reporte {$rep['key']} no devolvió PDF"
            );
        }

        // 3. Verificar historial
        $this->getJson('/api/cierre-diario/historial')
            ->assertStatus(200)
            ->assertJsonFragment(['fecha_cierre' => now()->toDateString()]);
    }
}
