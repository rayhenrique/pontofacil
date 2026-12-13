<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureOccurrencesUiEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('occurrences.ui_enabled', false), 404);

        return $next($request);
    }
}
