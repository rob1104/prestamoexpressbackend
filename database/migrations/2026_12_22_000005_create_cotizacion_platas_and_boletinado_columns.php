<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('cotizacion_platas')) {
            Schema::create('cotizacion_platas', function (Blueprint $table) {
                $table->id();
                $table->string('ley', 40)->unique();
                $table->string('descripcion', 120);
                $table->decimal('precio_nuevo', 10, 2)->default(0);
                $table->decimal('precio_bueno', 10, 2)->default(0);
                $table->decimal('precio_excelente', 10, 2)->default(0);
                $table->decimal('precio_compra', 10, 2)->default(0);
                $table->timestamps();
            });

            $now = now();
            DB::table('cotizacion_platas')->insert([
                ['ley' => '500', 'descripcion' => 'PLATA LEY .500', 'precio_nuevo' => 5.00, 'precio_bueno' => 6.00, 'precio_excelente' => 7.00, 'precio_compra' => 8.00, 'created_at' => $now, 'updated_at' => $now],
                ['ley' => '720', 'descripcion' => 'PLATA LEY .720', 'precio_nuevo' => 7.00, 'precio_bueno' => 8.00, 'precio_excelente' => 9.00, 'precio_compra' => 10.00, 'created_at' => $now, 'updated_at' => $now],
                ['ley' => '900', 'descripcion' => 'PLATA LEY .900', 'precio_nuevo' => 9.00, 'precio_bueno' => 10.00, 'precio_excelente' => 11.00, 'precio_compra' => 12.00, 'created_at' => $now, 'updated_at' => $now],
                ['ley' => '925', 'descripcion' => 'PLATA LEY .925 (STERLING)', 'precio_nuevo' => 10.00, 'precio_bueno' => 11.00, 'precio_excelente' => 12.00, 'precio_compra' => 13.00, 'created_at' => $now, 'updated_at' => $now],
                ['ley' => '999', 'descripcion' => 'PLATA PURA .999 (ONZA)', 'precio_nuevo' => 12.00, 'precio_bueno' => 13.00, 'precio_excelente' => 14.00, 'precio_compra' => 15.00, 'created_at' => $now, 'updated_at' => $now],
            ]);
        }

        Schema::table('clientes', function (Blueprint $table) {
            if (!Schema::hasColumn('clientes', 'boletinado')) {
                $table->boolean('boletinado')->default(false)->after('clasificacion');
                $table->string('motivo_boletinado', 255)->nullable()->after('boletinado');
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cotizacion_platas');
        Schema::table('clientes', function (Blueprint $table) {
            if (Schema::hasColumn('clientes', 'boletinado')) {
                $table->dropColumn(['boletinado', 'motivo_boletinado']);
            }
        });
    }
};
