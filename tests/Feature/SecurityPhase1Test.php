<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SecurityPhase1Test extends TestCase
{
    use RefreshDatabase;

    public function test_ver_ine_bloquea_path_traversal_y_archivos_fuera_de_clientes_ines(): void
    {
        $user = User::factory()->create(['active' => true]);
        Sanctum::actingAs($user);

        // Intento de acceder a backups o traversal debe ser 403
        $this->get('/api/clientes/ines/backups/backup.zip')->assertStatus(403);
        $this->get('/api/clientes/ines/clientes/ines/../../backups/backup.zip')->assertStatus(403);
    }

    public function test_usuario_sin_permisos_no_puede_acceder_a_gestion_de_usuarios(): void
    {
        $role = Role::create(['name' => 'CAJA', 'guard_name' => 'web']);
        $user = User::factory()->create(['active' => true]);
        $user->assignRole($role);
        Sanctum::actingAs($user);

        $this->getJson('/api/users')->assertStatus(403);
        $this->getJson('/api/roles')->assertStatus(403);
    }

    public function test_administrador_puede_acceder_a_dias_festivos(): void
    {
        $role = Role::create(['name' => 'Administrador', 'guard_name' => 'web']);
        $admin = User::factory()->create(['active' => true]);
        $admin->assignRole($role);
        Sanctum::actingAs($admin);

        $this->getJson('/api/config/dias-festivos')
            ->assertStatus(200)
            ->assertJsonFragment(['descripcion' => 'Navidad']);
    }
}
