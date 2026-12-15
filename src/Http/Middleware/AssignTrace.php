<?php

declare(strict_types=1);

namespace Zygma\Trace\Http\Middleware;

use Closure;
use Zygma\Trace\Support\Trace;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Abre la traza de cada petición web, incluidas las de Livewire; va primero para que todo lo de después la lleve. */
class AssignTrace
{
    /** @param  Closure(Request): (Response)  $next */
    public function handle(Request $request, Closure $next): Response
    {
        Trace::start();

        return $next($request);
    }
}
