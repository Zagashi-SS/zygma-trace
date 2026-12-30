<?php

declare(strict_types=1);

use Zygma\Trace\Diagnostics\TableShape;
use Zygma\Trace\Engines\Engine;
use Zygma\Trace\Models\Activity;
use Zygma\Trace\Support\CreatedTables;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Los hechos de la actividad: de solo agregar y encadenados, como la auditoría.
 *
 * Sin claves foráneas: la tabla puede vivir en otra base que la de los
 * usuarios. Por eso el nombre del usuario se copia junto a su id, para que la
 * fila se lea sola aunque el usuario cambie o desaparezca. Si la tabla ya
 * existe no hace nada, y si es de otro paquete se detiene sin tocarla.
 */
return new class extends Migration
{
    public function up(): void
    {
        $esquema = Schema::connection($this->conexion());

        if (($ajena = TableShape::foreign($esquema->getConnection(), 'activity_log')) !== null) {
            throw new RuntimeException($ajena->message);
        }

        if ($esquema->hasTable('activity_log')) {
            return;
        }

        $esquema->create('activity_log', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('user_name')->nullable();
            $table->string('event', 64);
            $table->string('subject_type')->nullable();
            $table->string('subject_id')->nullable();
            $table->jsonb('context')->nullable();
            $table->string('ip', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->char('session_hash', 64)->nullable();
            $table->timestampTz('occurred_at', 6);
            $table->uuid('trace_id')->nullable()->index();
            $table->char('previous_hash', 64)->nullable();
            $table->char('hash', 64)->nullable();

            $table->index(['user_id', 'occurred_at']);
            $table->index(['event', 'occurred_at']);
            $table->index('session_hash');

            $table->comment(CreatedTables::MARK);
        });

        $motor = app(Engine::class);
        $motor->registerChain($esquema->getConnection(), 'activity_log');
        $motor->protect($esquema->getConnection(), 'activity_log', Activity::PROTECTION_MESSAGE);
    }

    public function down(): void
    {
        $esquema = Schema::connection($this->conexion());

        // Solo deshace lo que hizo `up()`: una tabla que ya existía no lleva
        // la marca, y se queda como está.
        if (CreatedTables::has($esquema, 'activity_log')) {
            app(Engine::class)->unprotect($esquema->getConnection(), 'activity_log');
            $esquema->drop('activity_log');
        }
    }

    private function conexion(): ?string
    {
        return config('activity.connection');
    }
};
