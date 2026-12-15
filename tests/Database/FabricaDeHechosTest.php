<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Database;

use Zygma\Trace\Enums\AccessActivity;
use Zygma\Trace\Models\Activity;

/** La fábrica con la que un anfitrión siembra hechos en sus pruebas. */
class FabricaDeHechosTest extends DatabaseTestCase
{
    public function test_la_fabrica_da_hechos_validos_y_encadenados(): void
    {
        [$uno, $dos] = Activity::factory()->count(2)->create()->all();

        $this->assertSame(AccessActivity::Login, $uno->fresh()?->event);
        $this->assertSame($uno->hash, $dos->previous_hash);
        $this->artisan('activity:verify')->assertSuccessful();
    }
}
