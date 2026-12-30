<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Support\Anfitrion\Models;

use Paquete\Que\No\Esta\Modelo;

/** Una clase que no carga: su padre viene de un paquete que ya no está instalado. */
class Huerfano extends Modelo {}
