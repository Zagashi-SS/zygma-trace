<?php

declare(strict_types=1);

namespace Zygma\Trace\Console\Concerns;

use Symfony\Component\Console\Formatter\OutputFormatter;

/** Cómo escribe un comando un dato que pudo poner cualquiera: que no le dé órdenes a la terminal. */
trait WritesPlainText
{
    /** Sin las etiquetas de color que la consola entendería de un dato, ni caracteres de control. */
    private function plain(string $texto): string
    {
        return OutputFormatter::escape((string) preg_replace('/[\x00-\x1F\x7F]+|\xC2[\x80-\x9F]/', ' ', $texto));
    }
}
