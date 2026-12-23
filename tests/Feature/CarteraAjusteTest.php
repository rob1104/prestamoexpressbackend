<?php

namespace Tests\Feature;

use App\Models\CarteraAjuste;
use App\Models\SucursalConfig;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CarteraAjusteTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $cajero;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'Administrador', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'CAJA', 'guard_name' => 'web']);

        $this->admin = User::factory()->create();
        $this->admin->assignRole('Administrador');

        $this->cajero = User::factory()->create();
        $this->cajero->assignRole('CAJA');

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
            'p_almacenaje' => 10,
            'p_administracion' => 10,
            'p_custodia' => 10,
            'p_interes_dividido' => 10,
            'p_iva_interes' => 16,
            'capital_trabajo' => 100000,
        ]);
    }

    public function test_solo_administrador_puede_acceder_a_ajustes_cartera(): void
    {
        Sanctum::actingAs($this->cajero);

        $this->getJson('/api/config/cartera-ajustes')->assertStatus(403);
        $this->putJson('/api/config/cartera-ajustes', ['motivo' => 'Intento no autorizado'])->assertStatus(403);
        $this->postJson('/api/config/cartera-ajustes/bloqueo', ['bloqueado' => true])->assertStatus(403);
    }

    public function test_guardar_ajuste_global_bloqueo_y_reporte_cartera(): void
    {
        Sanctum::actingAs($this->admin);

        // Guardar ajuste global para cuadrar exactamente el capital de $100,000
        $res = $this->putJson('/api/config/cartera-ajustes', [
            'motivo' => 'Migración inicial desde SICAE2015',
            'capital_objetivo_vb6' => 100000,
            'contratos_vigentes' => 120000,
            'almacenaje' => 25000,
            'ajuste_diferencial' => 5000,
        ])->assertOk()->json('data');

        // 120,000 - 25,000 + 5,000 = 100,000 -> diferencia = 0.00
        $this->assertEquals(100000.0, (float) $res['final']['capital_calculado']);
        $this->assertEquals(0.0, (float) $res['final']['diferencia']);

        // Verificar que ReporteCarteraController refleja exactamente los mismos valores
        $reporte = $this->getJson('/api/reportes/cartera?fecha=' . now()->toDateString())
            ->assertOk()
            ->json('resumen_capital');

        $this->assertEquals(100000.0, (float) $reporte['capital_calculado']);
        $this->assertEquals(0.0, (float) $reporte['diferencia']);
        $this->assertEquals(5000.0, (float) $reporte['ajuste_diferencial']);

        // Bloquear ajustes
        $this->postJson('/api/config/cartera-ajustes/bloqueo', ['bloqueado' => true])
            ->assertOk();

        // Intentar modificar estando bloqueado -> 422
        $this->putJson('/api/config/cartera-ajustes', [
            'motivo' => 'Cambio estando bloqueado',
            'ajuste_diferencial' => 1000,
        ])->assertStatus(422);

        // Desbloquear y actualizar
        $this->postJson('/api/config/cartera-ajustes/bloqueo', ['bloqueado' => false])
            ->assertOk();

        $this->putJson('/api/config/cartera-ajustes', [
            'motivo' => 'Ajuste posterior',
            'ajuste_diferencial' => 1000,
        ])->assertOk();

        // Debe haber solo 1 ajuste activo y 2 registros en historial
        $this->assertEquals(1, CarteraAjuste::where('activo', true)->count());
        $this->assertEquals(2, CarteraAjuste::count());
    }
}
