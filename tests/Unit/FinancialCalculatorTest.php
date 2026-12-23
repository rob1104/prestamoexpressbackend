<?php

namespace Tests\Unit;

use App\Enums\TipoMovimientoPago;
use App\Models\DiaFestivo;
use App\Models\RecargoConfig;
use App\Models\SucursalConfig;
use App\Services\FechaVencimientoService;
use App\Services\FinancialCalculatorService;
use App\Services\RecargoService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FinancialCalculatorTest extends TestCase
{
    use RefreshDatabase;

    private FinancialCalculatorService $calculator;
    private FechaVencimientoService $fechaService;
    private RecargoService $recargoService;
    private SucursalConfig $config;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config = SucursalConfig::create([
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

        // Sembrar exactamente los 7 tramos de recargo de p_express_sexta / SICAe2015
        $tramos = [
            ['dia_inicio' => 1, 'dia_fin' => 14, 'valor' => 0.67, 'tipo' => 'D'],
            ['dia_inicio' => 15, 'dia_fin' => 15, 'valor' => 10.00, 'tipo' => 'T'],
            ['dia_inicio' => 16, 'dia_fin' => 19, 'valor' => 0.67, 'tipo' => 'D'],
            ['dia_inicio' => 20, 'dia_fin' => 24, 'valor' => 20.00, 'tipo' => 'T'],
            ['dia_inicio' => 25, 'dia_fin' => 29, 'valor' => 30.00, 'tipo' => 'T'],
            ['dia_inicio' => 30, 'dia_fin' => 44, 'valor' => 40.00, 'tipo' => 'T'],
            ['dia_inicio' => 45, 'dia_fin' => 999, 'valor' => 50.00, 'tipo' => 'T'],
        ];
        foreach ($tramos as $t) {
            RecargoConfig::create($t);
        }

        // Asegurar día festivo 25-dic
        DiaFestivo::firstOrCreate(['dia' => 25, 'mes' => 12], [
            'descripcion' => 'NAVIDAD',
            'activo' => true,
        ]);

        $this->fechaService = new FechaVencimientoService();
        $this->recargoService = new RecargoService();
        $this->calculator = new FinancialCalculatorService($this->fechaService, $this->recargoService);
    }

    public function test_desglose_5_componentes_coincide_con_sicae2015_y_absorbe_centavo_en_almacenaje(): void
    {
        // Ejemplo real de p_express_sexta.boleta_tradicionals.id = 2: prestamo $850, comision $170.00
        $desglose = $this->calculator->desglosarComision(170.00, $this->config);

        $this->assertEquals(50.99, $desglose['almacenaje']);
        $this->assertEquals(30.35, $desglose['administracion']);
        $this->assertEquals(34.00, $desglose['custodia']);
        $this->assertEquals(38.25, $desglose['interesdividido']);
        $this->assertEquals(16.41, $desglose['iva_interes']);

        $suma = round(array_sum($desglose), 2);
        $this->assertEquals(170.00, $suma);
    }

    public function test_amortizacion_francesa_pagos_fijos_coincide_con_sicae2015(): void
    {
        // Ejemplo real: $9,800 a 6 meses mensual al 16% -> cuotas 1-5 = $2,660, cuota 6 = $2,657, total = $15,957
        $res = $this->calculator->generarTablaAmortizacion(9800.00, 6, 4, 16.00, '2026-11-02', 0, $this->config);

        $this->assertEquals(6, $res['numero_pagos']);
        $this->assertEquals(2660.00, $res['pago_fijo']);
        $this->assertEquals(2657.00, $res['ultimo_pago']);
        $this->assertEquals(6157.00, $res['comision']);
        $this->assertEquals(15957.00, $res['total_pagar']);
        $this->assertEquals(10780.00, $res['valor_comercial']);

        // Verificar primera y última cuota + saldo final exacto 0.00
        $this->assertEquals(1092.00, $res['calendario'][0]['capital']);
        $this->assertEquals(1568.00, $res['calendario'][0]['comision']);
        $this->assertEquals(2290.16, $res['calendario'][5]['capital']);
        $this->assertEquals(366.84, $res['calendario'][5]['comision']);
        $this->assertEquals(0.00, $res['calendario'][5]['saldo_final']);

        $sumaCapital = round(array_sum(array_column($res['calendario'], 'capital')), 2);
        $this->assertEquals(9800.00, $sumaCapital);
    }

    public function test_recargos_moratorios_todos_los_tramos_y_piso_minimo_5_pesos(): void
    {
        // Base $2,400 (Capital $2,000 + Interés $400)
        $this->assertEquals(0.00, $this->recargoService->calcular(2400.00, 0));
        $this->assertEquals(80.00, $this->recargoService->calcular(2400.00, 5));   // 1-14: 0.67/D -> 80.40 -> 80
        $this->assertEquals(240.00, $this->recargoService->calcular(2400.00, 15)); // 15: 10%/T -> 240
        $this->assertEquals(480.00, $this->recargoService->calcular(2400.00, 22)); // 20-24: 20%/T -> 480
        $this->assertEquals(720.00, $this->recargoService->calcular(2400.00, 27)); // 25-29: 30%/T -> 720
        $this->assertEquals(960.00, $this->recargoService->calcular(2400.00, 35)); // 30-44: 40%/T -> 960
        $this->assertEquals(1200.00, $this->recargoService->calcular(2400.00, 50)); // 45+: 50%/T -> 1200

        // Piso mínimo obligatorio de $5.00 MXN para cuotas pequeñas con >= 1 día vencido
        $this->assertEquals(5.00, $this->recargoService->calcular(100.00, 1));
    }

    public function test_bonificacion_pago_facil_sin_bug_carbon3_float(): void
    {
        $bonif10 = $this->calculator->calcularBonificacionPagoFacil(
            400.00,
            30,
            '2026-12-31',
            true,
            Carbon::parse('2026-12-11 17:45:00')
        );
        $this->assertEquals(200.00, $bonif10);

        $bonif15 = $this->calculator->calcularBonificacionPagoFacil(
            400.00,
            30,
            '2026-12-31',
            true,
            Carbon::parse('2026-12-16 23:59:00')
        );
        $this->assertEquals(200.00, $bonif15);

        $bonif16 = $this->calculator->calcularBonificacionPagoFacil(
            400.00,
            30,
            '2026-12-31',
            true,
            Carbon::parse('2026-12-17 14:30:00')
        );
        $this->assertEquals(100.00, $bonif16);

        $bonif22 = $this->calculator->calcularBonificacionPagoFacil(
            400.00,
            30,
            '2026-12-31',
            true,
            Carbon::parse('2026-12-23 10:00:00')
        );
        $this->assertEquals(0.00, $bonif22);

        $bonifDesactivada = $this->calculator->calcularBonificacionPagoFacil(
            400.00,
            30,
            '2026-12-31',
            false,
            Carbon::parse('2026-12-11 10:00:00')
        );
        $this->assertEquals(0.00, $bonifDesactivada);
    }

    public function test_fecha_vencimiento_recorre_domingo_y_dia_festivo(): void
    {
        // 2026-12-25 es Viernes (Navidad, festivo) -> recorre a Sábado 2026-12-26
        $fechaFestivo = $this->fechaService->ajustarDiaHabil(Carbon::parse('2026-12-25'), true);
        $this->assertEquals('2026-12-26', $fechaFestivo->format('Y-m-d'));

        // 2026-12-27 es Domingo -> recorre a Lunes 2026-12-28
        $fechaDomingo = $this->fechaService->ajustarDiaHabil(Carbon::parse('2026-12-27'), true);
        $this->assertEquals('2026-12-28', $fechaDomingo->format('Y-m-d'));
    }

    public function test_enum_tipo_movimiento_pago_consistente(): void
    {
        $this->assertEquals(3, TipoMovimientoPago::REFRENDO->value);
        $this->assertEquals(4, TipoMovimientoPago::LIQUIDACION->value);
        $this->assertEquals(5, TipoMovimientoPago::ABONO_CAPITAL->value);
        $this->assertEquals(6, TipoMovimientoPago::PAGO_CUOTA->value);
        $this->assertEquals([3, 4, 5, 6], TipoMovimientoPago::todos());
    }
}
