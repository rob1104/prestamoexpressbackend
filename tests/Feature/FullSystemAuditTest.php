<?php

namespace Tests\Feature;

use App\Models\Categoria;
use App\Models\CierreDiario;
use App\Models\Cliente;
use App\Models\FlujoConcepto;
use App\Models\Promocion;
use App\Models\RecargoConfig;
use App\Models\SucursalConfig;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Auditoría E2E integral de TODOS los módulos operativos de PrestamoExpress
 * y paridad exacta del Cierre Diario con SICAe2015 (VB6).
 */
class FullSystemAuditTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Cliente $cliente;
    private Categoria $categoria;
    private FlujoConcepto $conceptoEntrada;
    private FlujoConcepto $conceptoSalida;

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
            'capital_trabajo' => 1500000.00,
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
            'saldo_actual' => 100000.00,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        RecargoConfig::create(['dia_inicio' => 1, 'dia_fin' => 14, 'valor' => 0.67, 'tipo' => 'D']);
        RecargoConfig::create(['dia_inicio' => 15, 'dia_fin' => 999, 'valor' => 10.00, 'tipo' => 'T']);

        // Día anterior cerrado, hoy abierto
        CierreDiario::create([
            'fecha_cierre' => now()->subDay()->toDateString(),
            'user_id' => $this->admin->id,
        ]);

        $this->categoria = Categoria::create(['nombre' => 'ORO', 'descripcion' => 'ORO']);
        Promocion::create(['nombre' => 'SIN PROMOCION', 'descripcion' => 'Normal', 'activa' => true]);

        $this->conceptoEntrada = FlujoConcepto::create(['nombre' => 'FONDO DE CAJA', 'tipo' => 'ENTRADA', 'activo' => true]);
        $this->conceptoSalida = FlujoConcepto::create(['nombre' => 'GASTOS DE OFICINA', 'tipo' => 'SALIDA', 'activo' => true]);

        $this->cliente = Cliente::create([
            'nombre' => 'CARLOS',
            'apellido_paterno' => 'RAMIREZ',
            'identificacion' => 'INE777888',
            'telefono1' => '8687778888',
            'callenum' => 'AVE 6',
            'colonia' => 'MODERNO',
            'municipio' => 'MATAMOROS',
            'estado' => 'TAMAULIPAS',
            'codPostal' => '87380',
        ]);
    }

    public function test_auditoria_integral_de_todos_los_modulos_y_bloqueo_cierre_vb6(): void
    {
        $hoy = now()->toDateString();

        // 1. MÓDULOS BASE: Dashboard, Usuarios, Roles, Logs, Clientes, Catálogos, Configuración
        $this->getJson('/api/user')->assertStatus(200);
        $this->getJson('/api/dashboard/resumen?rango=hoy')->assertStatus(200);
        $this->getJson('/api/users')->assertStatus(200);
        $this->getJson('/api/roles')->assertStatus(200);
        $this->getJson('/api/permissions')->assertStatus(200);
        $this->getJson('/api/activity-logs')->assertStatus(200);
        $this->getJson('/api/clientes')->assertStatus(200);
        $this->getJson('/api/clientes/search?search=CARLOS')->assertStatus(200);
        $this->getJson('/api/config/parametros')->assertStatus(200);
        $this->getJson('/api/config/cotizacionoro')->assertStatus(200);
        $this->getJson('/api/config/cotizacionplata')->assertStatus(200);
        $this->getJson('/api/config/dias-festivos')->assertStatus(200);
        $this->getJson('/api/promociones')->assertStatus(200);
        $this->getJson('/api/flujo-conceptos')->assertStatus(200);
        $this->getJson('/api/catalogos-joyeria/categorias')->assertStatus(200);
        $this->getJson('/api/catalogos-joyeria/clasificaciones')->assertStatus(200);

        // 2. CAJA: Apertura, Entrada manual, Salida manual, Inventario, Arqueo, Historial
        $this->getJson('/api/caja/check-apertura')->assertStatus(200);
        $this->postJson('/api/caja/entrada-manual', [
            'caja_id' => 1,
            'concepto_id' => $this->conceptoEntrada->id,
            'monto' => 10000,
            'observaciones' => 'FONDO INICIAL',
            'denominaciones' => json_encode(['billetes' => ['500' => 20]]),
        ])->assertSuccessful();

        $this->postJson('/api/caja/salida-manual', [
            'caja_id' => 1,
            'concepto_id' => $this->conceptoSalida->id,
            'monto' => 500,
            'observaciones' => 'COMPRA TONER',
            'denominaciones' => json_encode(['billetes' => ['500' => 1]]),
        ])->assertSuccessful();

        $this->getJson('/api/caja/inventario')->assertStatus(200);
        $this->getJson('/api/caja/movimientos')->assertStatus(200);
        $this->postJson('/api/caja/arqueo', [
            'caja_id' => 1,
            'desglose' => [
                'billetes' => ['1000' => 0, '500' => 19, '200' => 0, '100' => 0, '50' => 0, '20' => 0],
                'monedas' => ['10' => 0, '5' => 0, '2' => 0, '1' => 0, '0_50' => 0, '0_20' => 0, '0_10' => 0, '0_01' => 0],
            ],
        ])->assertStatus(201);

        // 3. EMPEÑO TRADICIONAL: Alta -> Show -> Detalles -> Refrendo -> Abono a Capital -> Liquidación -> Bloqueo doble liquidación
        $boletaTradRes = $this->postJson('/api/boletas', [
            'cliente_id' => $this->cliente->id,
            'categoria_id' => $this->categoria->id,
            'no_bolsa' => 101,
            'tipo_prestamo' => 'tradicional',
            'fecha_boleta' => $hoy,
            'fecha_vencimiento' => now()->addDays(30)->toDateString(),
            'fecha_vencimiento_raw' => now()->addDays(30)->toDateString(),
            'prestamo' => 2000,
            'valor_comercial' => 2200,
            'p_interes' => 20,
            'comision' => 400,
            'total_pagar' => 2400,
            'plazo_dias' => 30,
            'partidas' => [[
                'tipo' => 'kilate',
                'subtipo' => '14K',
                'gramos_cantidad' => 5.0,
                'costo_unitario' => 400,
                'valor' => 2000,
                'descripcion' => 'CADENA ORO 14K',
            ]],
        ])->assertStatus(201);
        $boletaTradId = $boletaTradRes->json('boleta.id');

        $this->getJson("/api/boletas/{$boletaTradId}")->assertStatus(200);
        $this->getJson("/api/boletas/{$boletaTradId}/detalles")->assertStatus(200);

        // Refrendo (con bonificación 50% Pago Fácil = $200 -> paga $200)
        $this->postJson('/api/boletas/pagos/refrendo', [
            'boleta_id' => $boletaTradId,
            'total_pagado' => 200,
            'total_recibido' => 200,
            'recargos' => 0,
            'denominaciones' => ['billetes' => ['200' => 1]],
        ])->assertStatus(200);

        // Abono a capital de $500 (+ $200 interés neto Pago Fácil = $700)
        $this->postJson('/api/boletas/pagos/abono', [
            'boleta_id' => $boletaTradId,
            'importe_pago' => 400,
            'abono_capital' => 500,
            'recargos' => 0,
            'dias_vencidos' => 0,
            'total_pagado' => 700,
            'total_recibido' => 700,
            'denominaciones' => ['billetes' => ['500' => 1, '200' => 1]],
        ])->assertStatus(200);

        // Liquidación final del saldo restante ($1,500 cap + $150 int neto Pago Fácil = $1,650)
        $this->postJson('/api/boletas/pagos/liquidacion', [
            'boleta_id' => $boletaTradId,
            'importe_pago' => 1800,
            'recargos' => 0,
            'dias_vencidos' => 0,
            'total_pagado' => 1650,
            'total_recibido' => 1700,
            'denominaciones' => ['billetes' => ['500' => 3, '200' => 1]],
        ])->assertStatus(200);

        // Prevención de doble liquidación -> 422
        $this->postJson('/api/boletas/pagos/liquidacion', [
            'boleta_id' => $boletaTradId,
            'importe_pago' => 1800,
            'recargos' => 0,
            'dias_vencidos' => 0,
            'total_pagado' => 1650,
            'total_recibido' => 1700,
            'denominaciones' => ['billetes' => ['500' => 3, '200' => 1]],
        ])->assertStatus(422);

        // 4. EMPEÑO EN PAGOS: Alta -> Consulta cuotas -> Cobro Cuota 1 (impacta caja) -> Liquidación Anticipada
        $boletaPagosRes = $this->postJson('/api/boletas', [
            'cliente_id' => $this->cliente->id,
            'categoria_id' => $this->categoria->id,
            'no_bolsa' => 102,
            'tipo_prestamo' => 'pagos',
            'meses' => 3,
            'periodo_id' => 4,
            'numero_pagos' => 3,
            'fecha_boleta' => $hoy,
            'fecha_vencimiento' => now()->addMonths(3)->toDateString(),
            'fecha_vencimiento_raw' => now()->addMonths(3)->toDateString(),
            'prestamo' => 3000,
            'valor_comercial' => 3300,
            'p_interes' => 20,
            'comision' => 1000,
            'total_pagar' => 4000,
            'partidas' => [[
                'tipo' => 'kilate',
                'subtipo' => '14K',
                'gramos_cantidad' => 7.5,
                'costo_unitario' => 400,
                'valor' => 3000,
                'descripcion' => 'ESCLAVA ORO 14K',
            ]],
        ])->assertStatus(201);
        $boletaPagosId = $boletaPagosRes->json('boleta.id');

        $consultaPagos = $this->getJson("/api/movimientos/boleta/{$boletaPagosId}/pagos")->assertStatus(200);
        $cuota1 = $consultaPagos->json('calendario.0');

        $this->postJson('/api/movimientos/registrar-pago', [
            'boleta_id' => $boletaPagosId,
            'pagos_ids' => [$cuota1['id']],
            'total_pagado' => $cuota1['monto'],
            'total_recibido' => $cuota1['monto'],
            'interes' => 0,
            'recargos' => 0,
        ])->assertStatus(200);

        $cotLa = $this->getJson("/api/movimientos/liquidacion-anticipada/{$boletaPagosId}")->assertStatus(200);
        $this->postJson('/api/movimientos/liquidacion-anticipada', [
            'boleta_id' => $boletaPagosId,
            'total_recibido' => $cotLa->json('total_pagar'),
        ])->assertStatus(200);

        // 5. PUNTO DE VENTA (Joyería + Electrónicos)
        $this->getJson('/api/ventas-joyeria/siguiente-folio')->assertStatus(200);
        $this->getJson('/api/ventas-electronicos/siguiente-folio')->assertStatus(200);

        // 6. REPORTES JSON (todos los endpoints principales)
        $this->getJson("/api/reportes/cartera?fecha={$hoy}&dias_adjudicar=15")->assertStatus(200);
        $this->getJson("/api/reportes/flujo-caja?fecha_inicio={$hoy}&fecha_fin={$hoy}&caja_id=1")->assertStatus(200);
        $this->getJson("/api/reportes/boletas-diarias?fecha_inicial={$hoy}&fecha_final={$hoy}&tipo_reporte=boletas")->assertStatus(200);
        $this->getJson("/api/reportes/boletas-vencidas?fecha_corte={$hoy}")->assertStatus(200);
        $this->getJson("/api/reportes/pagos-almacenaje?fecha_inicial={$hoy}&fecha_final={$hoy}")->assertStatus(200);
        $this->getJson("/api/reportes/gastos-pendientes?fecha_corte={$hoy}")->assertStatus(200);
        $this->getJson("/api/reportes/ventas-detallado?fecha_inicio={$hoy}&fecha_fin={$hoy}")->assertStatus(200);
        $this->getJson("/api/reportes/compras-detallado?fecha_inicio={$hoy}&fecha_fin={$hoy}")->assertStatus(200);
        $this->getJson("/api/reportes/cierre-diario?fecha_inicio={$hoy}&fecha_fin={$hoy}")->assertStatus(200);
        $this->postJson('/api/reportes/detalles-movimientos/preview', [
            'filtros' => ['fecha_inicio' => $hoy, 'fecha_fin' => $hoy, 'caja' => 'Todas'],
            'conceptos' => ['prestamos_nuevos', 'refrendos', 'pagos', 'abonos', 'entradas_caja', 'salidas_caja'],
        ])->assertStatus(200);
        $this->getJson("/api/historial-cliente/estadisticas/{$this->cliente->id}")->assertStatus(200);

        // 7. CIERRE DIARIO IDÉNTICO A VB6:
        //    a) Ejecutar cierre de hoy -> OK + 7 reportes
        $cierreRes = $this->postJson('/api/cierre-diario/procesar')->assertStatus(200);
        $this->assertCount(7, $cierreRes->json('reportes'));

        //    b) Una vez cerrado hoy, cualquier operación nueva debe ser BLOQUEADA (403 DIA_CERRADO) como en VB6
        $this->postJson('/api/boletas', [
            'cliente_id' => $this->cliente->id,
            'categoria_id' => $this->categoria->id,
            'no_bolsa' => 103,
            'fecha_boleta' => $hoy,
            'fecha_vencimiento' => now()->addDays(30)->toDateString(),
            'fecha_vencimiento_raw' => now()->addDays(30)->toDateString(),
            'prestamo' => 1000,
            'partidas' => [[
                'tipo' => 'kilate', 'subtipo' => '14K', 'gramos_cantidad' => 2, 'costo_unitario' => 500, 'valor' => 1000, 'descripcion' => 'TEST',
            ]],
        ])->assertStatus(403)->assertJsonFragment(['code' => 'DIA_CERRADO']);

        //    c) Regreso de Cierre Diario (030601.frm) por Administrador reabre el día
        $this->postJson('/api/cierre-diario/regresar', ['motivo' => 'Prueba reapertura soporte'])
            ->assertStatus(200);

        $this->getJson('/api/cierre-diario/status')
            ->assertStatus(200)
            ->assertJsonFragment(['hoy_cerrado' => false]);
    }
}
