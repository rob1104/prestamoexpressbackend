<?php

namespace Tests\Feature;

use App\Enums\TipoMovimientoPago;
use App\Models\Abonito;
use App\Models\Adjudicacion;
use App\Models\Boleta;
use App\Models\BoletaPago;
use App\Models\BoletaPlazo;
use App\Models\BoletaTradicional;
use App\Models\CalendarioPago;
use App\Models\Categoria;
use App\Models\CierreDiario;
use App\Models\Cliente;
use App\Models\MovimientosCaja;
use App\Models\SucursalConfig;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class Phase2WorkflowTest extends TestCase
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
            'dias_adjudicar' => 15,
            'p_comision' => 20.00,
            'p_iva' => 16.00,
            'p_avaluo' => 10.00,
            'p_almacenaje' => 6.00,
            'p_administracion' => 3.57,
            'p_custodia' => 4.00,
            'p_interes_dividido' => 4.50,
            'p_iva_interes' => 1.93,
        ]);

        // Crear Caja 1 requerida por FK movimientos_cajas.caja_id
        DB::table('cajas')->insert([
            'id' => 1,
            'numero' => 1,
            'nombre' => 'CAJA 1',
            'saldo_actual' => 0.00,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Cierre al día hasta ayer para pasar middleware cierre.diario
        CierreDiario::create([
            'fecha_cierre' => now()->subDay()->toDateString(),
            'user_id' => $this->admin->id,
        ]);

        $this->categoria = Categoria::create(['nombre' => 'ORO', 'descripcion' => 'ORO']);
        $this->cliente = Cliente::create([
            'nombre' => 'JUAN',
            'apellido_paterno' => 'PEREZ',
            'identificacion' => 'INE123456',
            'telefono1' => '8681234567',
            'callenum' => 'CALLE 1',
            'colonia' => 'CENTRO',
            'municipio' => 'MATAMOROS',
            'estado' => 'TAMAULIPAS',
            'codPostal' => '87300',
        ]);
    }

    private function crearBoletaTradicional(?string $fechaVenc = null, float $prestamo = 2000.00, string $estatus = 'PE'): Boleta
    {
        $fechaVenc ??= now()->addDays(25)->toDateString();
        $comision = round($prestamo * 0.20, 2);

        $boleta = Boleta::create([
            'cliente_id' => $this->cliente->id,
            'categoria_id' => $this->categoria->id,
            'user_id' => $this->admin->id,
            'no_bolsa' => 10,
            'tipo_prestamo' => 'tradicional',
            'meses' => 1,
            'prestamo' => $prestamo,
            'prestamo_original' => $prestamo,
            'valor_comercial' => $prestamo * 1.10,
            'p_interes' => 20.00,
            'comision' => $comision,
            'iva_comision' => round($comision * 0.16, 2),
            'total_pagar' => $prestamo + $comision,
            'fecha_boleta' => now()->subDays(5)->toDateString(),
            'fecha_vencimiento' => $fechaVenc,
            'estatus' => $estatus,
            'aceptar_pago_facil' => true,
        ]);

        BoletaTradicional::create([
            'boleta_id' => $boleta->id,
            'refrendo' => 1,
            'fecha_vencimiento' => $fechaVenc,
            'dias_reales' => 30,
            'capital' => $prestamo,
            'interes' => $comision,
            'almacenaje' => round($comision * 0.30, 2),
            'administracion' => round($comision * 0.1785, 2),
            'custodia' => round($comision * 0.20, 2),
            'interesdividido' => round($comision * 0.225, 2),
            'iva_interes' => round($comision * 0.0965, 2),
            'estatus' => 'PE',
            'user_id' => $this->admin->id,
        ]);

        return $boleta;
    }

    public function test_a1_bloqueo_y_reporte_extravio_protegen_operaciones(): void
    {
        $boleta = $this->crearBoletaTradicional();

        // Bloquear boleta
        $this->postJson("/api/boletas-bloqueos/{$boleta->id}/bloquear", [
            'motivo' => 'Investigación de archivo',
        ])->assertStatus(201);

        // Intentar liquidar estando bloqueada -> 422
        $this->postJson('/api/boletas/pagos/liquidacion', [
            'boleta_id' => $boleta->id,
            'importe_pago' => 2400,
            'recargos' => 0,
            'dias_vencidos' => 0,
            'total_pagado' => 2200,
            'total_recibido' => 2400,
            'denominaciones' => ['billetes' => ['500' => 5]],
        ])->assertStatus(422);

        // Desbloquear
        $this->postJson("/api/boletas-bloqueos/{$boleta->id}/desbloquear", [
            'motivo_desbloqueo' => 'Verificado OK',
        ])->assertStatus(200);

        // Reportar extravío -> bloquea liquidación pero cobra $10 en refrendo
        $this->postJson("/api/boletas-reportes/{$boleta->id}/reportar")
            ->assertStatus(201)
            ->assertJsonFragment(['costo_reporte' => 10]);

        $this->postJson('/api/boletas/pagos/liquidacion', [
            'boleta_id' => $boleta->id,
            'importe_pago' => 2400,
            'recargos' => 0,
            'dias_vencidos' => 0,
            'total_pagado' => 2200,
            'total_recibido' => 2400,
            'denominaciones' => ['billetes' => ['500' => 5]],
        ])->assertStatus(422);
    }

    public function test_a2_cancelacion_de_movimiento_revierte_refrendo_y_caja(): void
    {
        $boleta = $this->crearBoletaTradicional();

        // Registrar refrendo
        $this->postJson('/api/boletas/pagos/refrendo', [
            'boleta_id' => $boleta->id,
            'total_pagado' => 200,
            'total_recibido' => 200,
            'recargos' => 0,
            'denominaciones' => ['billetes' => ['200' => 1]],
        ])->assertStatus(200);

        $pago = DB::table('pagos')->where('boleta_id', $boleta->id)->first();
        $this->assertNotNull($pago);
        $this->assertEquals(TipoMovimientoPago::REFRENDO->value, $pago->tipo_movimiento);

        // Cancelar el refrendo
        $this->postJson("/api/movimientos-cancelaciones/{$pago->id}/cancelar", [
            'motivo' => 'Error de cajero',
        ])->assertStatus(200);

        $this->assertEquals('C', DB::table('pagos')->where('id', $pago->id)->value('estatus'));
        $this->assertEquals('PE', BoletaTradicional::where('boleta_id', $boleta->id)->where('refrendo', 1)->value('estatus'));
        $this->assertEquals('CA', BoletaTradicional::where('boleta_id', $boleta->id)->where('refrendo', 2)->value('estatus'));
    }

    public function test_a3_liquidacion_anticipada_y_abono_capital_plan_pagos(): void
    {
        // Crear boleta plan pagos con 4 cuotas (cuota 1 pagada, cuotas 2-4 pendientes)
        $boleta = Boleta::create([
            'cliente_id' => $this->cliente->id,
            'categoria_id' => $this->categoria->id,
            'user_id' => $this->admin->id,
            'no_bolsa' => 20,
            'tipo_prestamo' => 'pagos',
            'meses' => 4,
            'periodo_id' => 4,
            'numero_pagos' => 4,
            'prestamo' => 4000.00,
            'prestamo_original' => 4000.00,
            'valor_comercial' => 4400.00,
            'p_interes' => 16.00,
            'comision' => 1600.00,
            'iva_comision' => 256.00,
            'pago_fijo' => 1400.00,
            'ultimo_pago' => 1400.00,
            'total_pagar' => 5600.00,
            'fecha_boleta' => now()->subMonth()->toDateString(),
            'fecha_vencimiento' => now()->addMonths(3)->toDateString(),
            'estatus' => 'PE',
        ]);

        for ($i = 1; $i <= 4; $i++) {
            $est = $i === 1 ? 'PA' : 'PE';
            CalendarioPago::create([
                'boleta_id' => $boleta->id,
                'num_pago' => $i,
                'fecha_vencimiento' => now()->addMonths($i - 1)->addDays(10)->toDateString(),
                'monto' => 1400.00,
                'estatus' => $est,
            ]);
            BoletaPago::create([
                'boleta_id' => $boleta->id,
                'num_pago' => $i,
                'user_id' => $this->admin->id,
                'caja_id' => 1,
                'importe' => 1000.00,
                'comision' => 400.00,
                'almacenaje' => 120.00,
                'administracion' => 71.40,
                'custodia' => 80.00,
                'interesdividido' => 90.00,
                'iva_interes' => 38.60,
                'total' => 1400.00,
                'fecha_vencimiento' => now()->addMonths($i - 1)->addDays(10),
                'estatus' => $est,
            ]);
        }

        // Cotizar Liquidación Anticipada:
        // Cuota 2 completa ($1000 cap + $400 int) + Cuotas 3-4 capital ($2000) + penalización almacenaje ($120+$120 = $240)
        // Total esperado = 3000 + 400 + 240 = 3640
        $res = $this->getJson("/api/movimientos/liquidacion-anticipada/{$boleta->id}")
            ->assertStatus(200);

        $this->assertEquals(3000.00, $res->json('capital_total'));
        $this->assertEquals(240.00, $res->json('penalizacion_almacenaje'));
        $this->assertEquals(3640.00, $res->json('total_pagar'));

        // Ejecutar Abono a Capital de 1 cuota (debe liquidar la cuota #4 cobrando solo $1000)
        $this->postJson('/api/movimientos/abono-capital-pagos', [
            'boleta_id' => $boleta->id,
            'cantidad_cuotas' => 1,
            'total_recibido' => 1000,
        ])->assertStatus(200)
            ->assertJsonFragment(['capital_abonado' => 1000]);

        $this->assertEquals('AC', BoletaPago::where('boleta_id', $boleta->id)->where('num_pago', 4)->value('estatus'));
    }

    public function test_a4_a5_adjudicacion_automatica_respeta_plazos_y_absorbe_abonitos(): void
    {
        // Boleta vencida hace 20 días SIN plazo -> debe adjudicarse y absorber abonito
        $bElegible = $this->crearBoletaTradicional(now()->subDays(20)->toDateString());
        // Boleta vencida hace 20 días CON plazo vigente -> NO debe adjudicarse
        $bConPlazo = $this->crearBoletaTradicional(now()->subDays(20)->toDateString());

        $this->postJson('/api/boletas-plazos', [
            'boleta_id' => $bConPlazo->id,
            'fecha_plazo' => now()->addDays(5)->toDateString(),
            'motivo' => 'Cliente prometió pago',
        ])->assertStatus(201);

        // Registrar abonito en custodia para la elegible
        $this->postJson('/api/abonitos', [
            'boleta_id' => $bElegible->id,
            'monto' => 150.00,
        ])->assertStatus(201);

        // Preview debe incluir solo 1
        $this->getJson('/api/adjudicaciones/automatica/preview')
            ->assertStatus(200)
            ->assertJsonFragment(['total_boletas' => 1]);

        // Ejecutar adjudicación automática
        $this->postJson('/api/adjudicaciones/automatica/ejecutar')
            ->assertStatus(200)
            ->assertJsonFragment(['cantidad_adjudicadas' => 1]);

        $this->assertEquals('EN', $bElegible->fresh()->estatus);
        $this->assertEquals('PE', $bConPlazo->fresh()->estatus);
        $this->assertEquals('AD', Abonito::where('boleta_id', $bElegible->id)->value('estatus'));

        // Recuperar adjudicación revierte boleta y revive abonito
        $adj = Adjudicacion::where('boleta_id', $bElegible->id)->first();
        $this->postJson("/api/adjudicaciones/revertir/{$adj->id}")->assertStatus(200);
        $this->assertEquals('PE', $bElegible->fresh()->estatus);
        $this->assertEquals('NO', Abonito::where('boleta_id', $bElegible->id)->value('estatus'));
    }

    public function test_a6_historial_cliente_devuelve_estadisticas_reales(): void
    {
        $this->crearBoletaTradicional();
        $this->crearBoletaTradicional(null, 2000.00, 'LI');

        $res = $this->getJson("/api/historial-cliente/estadisticas/{$this->cliente->id}")
            ->assertStatus(200);

        $this->assertEquals(2, $res->json('tradicional.prestamos'));
        $this->assertEquals(1, $res->json('tradicional.vigentes'));
        $this->assertEquals(1, $res->json('tradicional.desempenadas'));
    }
}
