<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('usuarios', function (Blueprint $table) {
            $table->boolean('historial_consultas')->default(false);
        });

        Schema::table('conductor_perfiles', function (Blueprint $table) {
            $table->string('whatsapp_numero', 20)->nullable();
            $table->boolean('whatsapp_autorizado')->default(false);
        });

        Schema::table('historial_recorridos', function (Blueprint $table) {
            $table->string('tipo', 16)->default('confirmado');
            $table->string('estado', 20)->default('registrado');
            $table->foreignId('conductor_micro_id')->nullable()->constrained('conductores_micro')->restrictOnDelete();
            $table->string('placa_registrada', 20)->nullable();
            $table->string('ruta_registrada')->nullable();
            $table->index(['usuario_id', 'tipo', 'fecha_inicio']);
        });
    }

    public function down(): void
    {
        Schema::table('historial_recorridos', function (Blueprint $table) {
            $table->dropIndex(['usuario_id', 'tipo', 'fecha_inicio']);
            $table->dropConstrainedForeignId('conductor_micro_id');
            $table->dropColumn(['tipo', 'estado', 'placa_registrada', 'ruta_registrada']);
        });
        Schema::table('conductor_perfiles', fn (Blueprint $table) => $table->dropColumn(['whatsapp_numero', 'whatsapp_autorizado']));
        Schema::table('usuarios', fn (Blueprint $table) => $table->dropColumn('historial_consultas'));
    }
};
