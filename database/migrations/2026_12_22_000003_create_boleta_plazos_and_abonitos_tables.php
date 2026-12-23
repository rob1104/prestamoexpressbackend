<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('boleta_plazos')) {
            Schema::create('boleta_plazos', function (Blueprint $table) {
                $table->id();
                $table->foreignId('boleta_id')->constrained('boletas');
                $table->date('fecha_plazo');
                $table->string('motivo', 200)->nullable();
                $table->enum('estatus', ['A', 'C'])->default('A');
                $table->foreignId('user_id')->constrained('users');
                $table->foreignId('user_cancelacion_id')->nullable()->constrained('users');
                $table->string('motivo_cancelacion', 200)->nullable();
                $table->dateTime('fecha_cancelacion')->nullable();
                $table->timestamps();

                $table->index(['boleta_id', 'estatus']);
            });
        }

        if (!Schema::hasTable('abonitos')) {
            Schema::create('abonitos', function (Blueprint $table) {
                $table->id();
                $table->foreignId('boleta_id')->constrained('boletas');
                $table->unsignedBigInteger('caja_id')->default(1);
                $table->foreignId('user_id')->constrained('users');
                $table->decimal('monto', 12, 2);
                $table->enum('estatus', ['NO', 'SI', 'AD', 'CA'])->default('NO');
                $table->unsignedBigInteger('pago_id')->nullable();
                $table->string('motivo_cancelacion', 200)->nullable();
                $table->foreignId('user_cancelacion_id')->nullable()->constrained('users');
                $table->dateTime('fecha_cancelacion')->nullable();
                $table->timestamps();

                $table->index(['boleta_id', 'estatus']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('abonitos');
        Schema::dropIfExists('boleta_plazos');
    }
};
