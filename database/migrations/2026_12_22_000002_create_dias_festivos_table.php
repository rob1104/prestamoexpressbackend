<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('dias_festivos')) {
            Schema::create('dias_festivos', function (Blueprint $table) {
                $table->id();
                $table->unsignedTinyInteger('dia');
                $table->unsignedTinyInteger('mes');
                $table->string('descripcion', 120);
                $table->boolean('activo')->default(true);
                $table->timestamps();

                $table->unique(['dia', 'mes'], 'dias_festivos_dia_mes_unique');
            });

            $now = now();
            DB::table('dias_festivos')->insert([
                ['dia' => 1, 'mes' => 1, 'descripcion' => 'Año Nuevo', 'activo' => true, 'created_at' => $now, 'updated_at' => $now],
                ['dia' => 1, 'mes' => 5, 'descripcion' => 'Día del Trabajo', 'activo' => true, 'created_at' => $now, 'updated_at' => $now],
                ['dia' => 16, 'mes' => 9, 'descripcion' => 'Día de la Independencia', 'activo' => true, 'created_at' => $now, 'updated_at' => $now],
                ['dia' => 25, 'mes' => 12, 'descripcion' => 'Navidad', 'activo' => true, 'created_at' => $now, 'updated_at' => $now],
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('dias_festivos');
    }
};
