<?php

namespace Tests\Feature;

use App\Models\Categoria;
use App\Models\CierreDiario;
use App\Models\Cliente;
use App\Models\CotizacionPlata;
use App\Models\SucursalConfig;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class Phase3WorkflowTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Cliente $cliente;
    private Categoria $categoria;

    protected function setUp(): void
    {
        parent::setUp();

        $role = Role::create(['name' => 'Administrador', 'guard_name' => 'web']);
        $this->admin = User::factory()->create(['active' => true]);
        $this->admin->assignRole($role);
        Sanctum::actingAs($this->admin);

        SucursalConfig::create([
            'no_sucursal' => 1,
            'nombre_sucursal' => 'PRESTAMO EXPRESS',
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
            'p_comision' => 20.00,
            'p_iva' => 16.00,
            'p_avaluo' => 10.00,
            'p_almacenaje' => 6.00,
            'p_administracion' => 3.57,
            'p_custodia' => 4.00,
            'p_interes_dividido' => 4.50,
            'p_iva_interes' => 1.93,
        ]);

        CierreDiario::create([
            'fecha_cierre' => now()->subDay()->toDateString(),
            'user_id' => $this->admin->id,
        ]);

        $this->categoria = Categoria::create(['nombre' => 'ORO', 'descripcion' => 'ORO']);
        $this->cliente = Cliente::create([
            'nombre' => 'MARIA',
            'apellido_paterno' => 'LOPEZ',
            'identificacion' => 'INE999999',
            'telefono1' => '8689999999',
            'callenum' => 'CALLE 2',
            'colonia' => 'CENTRO',
            'municipio' => 'MATAMOROS',
            'estado' => 'TAMAULIPAS',
            'codPostal' => '87300',
        ]);
    }

    public function test_m1_cotizacion_plata_index_y_bulk_update(): void
    {
        $res = $this->getJson('/api/config/cotizacionplata')->assertStatus(200);
        $plata925 = CotizacionPlata::where('ley', '925')->firstOrFail();

        $this->postJson('/api/config/cotizacionplata/bulk-update', [
            'items' => [[
                'id' => $plata925->id,
                'precio_nuevo' => 14.50,
                'precio_bueno' => 15.50,
                'precio_excelente' => 16.50,
                'precio_compra' => 18.00,
            ]],
        ])->assertStatus(200);

        $this->assertEquals(16.50, (float) $plata925->fresh()->precio_excelente);
    }

    public function test_m2_cliente_boletinado_bloquea_alta_boleta_sin_autorizacion(): void
    {
        $this->patchJson("/api/clientes/{$this->cliente->id}/boletinar", [
            'boletinado' => true,
            'motivo_boletinado' => 'Prenda reportada',
        ])->assertStatus(200);

        $payload = [
            'cliente_id' => $this->cliente->id,
            'categoria_id' => $this->categoria->id,
            'no_bolsa' => 55,
            'fecha_boleta' => now()->toDateString(),
            'fecha_vencimiento' => now()->addDays(30)->toDateString(),
            'fecha_vencimiento_raw' => now()->addDays(30)->toDateString(),
            'prestamo' => 1000,
            'valor_comercial' => 1100,
            'p_interes' => 20,
            'comision' => 200,
            'total_pagar' => 1200,
            'plazo_dias' => 30,
            'partidas' => [[
                'tipo' => 'kilate',
                'subtipo' => '14K',
                'gramos_cantidad' => 2.5,
                'costo_unitario' => 400,
                'valor' => 1000,
                'descripcion' => 'ANILLO 14K',
            ]],
        ];

        // Sin autorización explícita -> 422 CLIENTE_BOLETINADO
        $this->postJson('/api/boletas', $payload)
            ->assertStatus(422)
            ->assertJsonFragment(['code' => 'CLIENTE_BOLETINADO']);

        // Con autorización de Administrador -> 201
        $payload['autorizado_boletinado'] = true;
        $this->postJson('/api/boletas', $payload)->assertStatus(201);
    }

    public function test_m4_exportacion_excel_compras_y_ventas_devuelve_csv_real(): void
    {
        $urlCompras = URL::temporarySignedRoute('reportes.compras.excel', now()->addMinutes(5));
        $resCompras = $this->get($urlCompras);
        $resCompras->assertStatus(200);
        $this->assertStringContainsString('text/csv', $resCompras->headers->get('content-type'));

        $urlVentas = URL::temporarySignedRoute('reportes.ventas.excel', now()->addMinutes(5));
        $resVentas = $this->get($urlVentas);
        $resVentas->assertStatus(200);
        $this->assertStringContainsString('text/csv', $resVentas->headers->get('content-type'));
    }

    public function test_b1_simulador_pagos_tradicional_y_plan_pagos(): void
    {
        $resTrad = $this->postJson('/api/boletas/simular', [
            'tipo_prestamo' => 'tradicional',
            'prestamo' => 2000,
            'plazo_dias' => 30,
            'fecha_boleta' => '2026-11-02',
        ])->assertStatus(200);

        $this->assertEquals(400.00, $resTrad->json('comision'));
        $this->assertEquals(2400.00, $resTrad->json('total_pagar'));
        $this->assertCount(3, $resTrad->json('pago_facil'));

        $resPagos = $this->postJson('/api/boletas/simular', [
            'tipo_prestamo' => 'pagos',
            'prestamo' => 9800,
            'meses' => 6,
            'periodo_id' => 4,
            'fecha_boleta' => '2026-11-02',
        ])->assertStatus(200);

        $this->assertEquals(6, $resPagos->json('numero_pagos'));
        $this->assertCount(6, $resPagos->json('calendario'));
    }
}
