<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Unit;

use Zygma\Trace\ActivityRecorder;
use Zygma\Trace\Enums\AccessActivity;
use Zygma\Trace\Jobs\RecordActivity;
use Zygma\Trace\Tests\TestCase;
use Illuminate\Support\Facades\Queue;

/** Por qué cola se escriben los hechos: la que el anfitrión elija, o la por defecto. */
class ColaDeLosHechosTest extends TestCase
{
    protected function tearDown(): void
    {
        putenv('ACTIVITY_QUEUE');

        parent::tearDown();
    }

    public function test_sin_cola_propia_los_hechos_van_a_la_cola_por_defecto(): void
    {
        $this->assertNull(config('activity.queue'));

        $this->anotarUnHecho();

        Queue::assertPushed(RecordActivity::class, fn (RecordActivity $trabajo): bool => $trabajo->queue === null);
    }

    public function test_activity_queue_manda_los_hechos_a_esa_cola(): void
    {
        // La config lee el entorno al arrancar: la variable va antes que la app.
        putenv('ACTIVITY_QUEUE=traza');
        $this->reloadApplication();

        $this->anotarUnHecho();

        Queue::assertPushedOn('traza', RecordActivity::class);
    }

    private function anotarUnHecho(): void
    {
        Queue::fake();
        config(['activity.enabled' => true]);

        app(ActivityRecorder::class)->record(AccessActivity::Logout, null);
    }
}
