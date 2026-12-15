<?php

declare(strict_types=1);

use Zygma\Trace\Engines\Engine;
use Zygma\Trace\Models\Audit;
use Zygma\Trace\Support\CreatedTables;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La auditoría: de solo agregar y encadenada.
 *
 * Vive en la conexión y en la tabla que declara la config de owen-it. Si la tabla ya
 * existe no hace nada: un sistema que ya la tenía conserva la suya.
 */
return new class extends Migration
{
    public function up(): void
    {
        $esquema = Schema::connection($this->conexion());
        $tabla = $this->tabla();

        if ($esquema->hasTable($tabla)) {
            return;
        }

        $esquema->create($tabla, function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('user_type')->nullable();
            $table->string('user_id', 36)->nullable();
            $table->string('event');
            $table->string('auditable_type');
            $table->string('auditable_id', 36);
            $table->text('old_values')->nullable();
            $table->text('new_values')->nullable();
            $table->text('url')->nullable();
            $table->ipAddress('ip_address')->nullable();
            $table->string('user_agent', 1023)->nullable();
            $table->string('tags')->nullable();
            $table->timestamps();
            $table->char('previous_hash', 64)->nullable();
            $table->char('hash', 64)->nullable();

            $table->index(['auditable_type', 'auditable_id']);
            $table->index(['user_id', 'user_type']);

            $table->comment(CreatedTables::MARK);
        });

        $motor = app(Engine::class);
        $motor->registerChain($esquema->getConnection(), $tabla);
        $motor->protect($esquema->getConnection(), $tabla, Audit::PROTECTION_MESSAGE);
    }

    public function down(): void
    {
        $esquema = Schema::connection($this->conexion());
        $tabla = $this->tabla();

        // Solo deshace lo que hizo `up()`: una tabla que ya existía no lleva
        // la marca, y se queda como está.
        if (CreatedTables::has($esquema, $tabla)) {
            app(Engine::class)->unprotect($esquema->getConnection(), $tabla);
            $esquema->drop($tabla);
        }
    }

    private function conexion(): ?string
    {
        return config('audit.drivers.database.connection');
    }

    /** La tabla donde owen-it guarda la auditoría: el modelo `Audit` lee la misma clave. */
    private function tabla(): string
    {
        return config('audit.drivers.database.table', 'audits');
    }
};
