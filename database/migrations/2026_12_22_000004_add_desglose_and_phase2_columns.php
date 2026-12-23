<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('boleta_pagos', function (Blueprint $table) {
            if (!Schema::hasColumn('boleta_pagos', 'almacenaje')) {
                $table->decimal('almacenaje', 12, 2)->default(0)->after('comision');
                $table->decimal('administracion', 12, 2)->default(0)->after('almacenaje');
                $table->decimal('custodia', 12, 2)->default(0)->after('administracion');
                $table->decimal('interesdividido', 12, 2)->default(0)->after('custodia');
                $table->decimal('iva_interes', 12, 2)->default(0)->after('interesdividido');
                $table->decimal('saldo_inicial', 12, 2)->default(0)->after('iva_interes');
                $table->decimal('saldo_final', 12, 2)->default(0)->after('saldo_inicial');
            }
        });

        Schema::table('adjudicaciones', function (Blueprint $table) {
            if (!Schema::hasColumn('adjudicaciones', 'folio_adjudicacion')) {
                $table->string('folio_adjudicacion', 40)->nullable()->after('boleta_id');
                $table->string('tipo_adjudicacion', 20)->default('MANUAL')->after('folio_adjudicacion');
                $table->timestamp('recuperada_at')->nullable()->after('fecha_adjudicacion');
                $table->unsignedBigInteger('user_recuperacion_id')->nullable()->after('recuperada_at');
            }
        });

        Schema::table('cierre_diarios', function (Blueprint $table) {
            if (!Schema::hasColumn('cierre_diarios', 'bonificaciones')) {
                $table->decimal('bonificaciones', 15, 2)->default(0)->after('recargos_cobrados');
            }
        });

        // En MySQL ampliamos el ENUM de boletas.estatus con los códigos de SICAe2015
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE boletas MODIFY COLUMN estatus ENUM('RE','EN','CF','CA','AC','LI','PE','CV','FI','FA','FR','FC','FE') NOT NULL DEFAULT 'PE'");
        }
    }

    public function down(): void
    {
        Schema::table('boleta_pagos', function (Blueprint $table) {
            $cols = ['almacenaje', 'administracion', 'custodia', 'interesdividido', 'iva_interes', 'saldo_inicial', 'saldo_final'];
            foreach ($cols as $col) {
                if (Schema::hasColumn('boleta_pagos', $col)) {
                    $table->dropColumn($col);
                }
            }
        });

        Schema::table('adjudicaciones', function (Blueprint $table) {
            $cols = ['folio_adjudicacion', 'tipo_adjudicacion', 'recuperada_at', 'user_recuperacion_id'];
            foreach ($cols as $col) {
                if (Schema::hasColumn('adjudicaciones', $col)) {
                    $table->dropColumn($col);
                }
            }
        });

        Schema::table('cierre_diarios', function (Blueprint $table) {
            if (Schema::hasColumn('cierre_diarios', 'bonificaciones')) {
                $table->dropColumn('bonificaciones');
            }
        });
    }
};
