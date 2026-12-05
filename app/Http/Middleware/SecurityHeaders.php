<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Api\PengajuanController;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');

        if ($request->route()?->getActionName() === PengajuanController::class . '@lampiran') {
            $response->headers->set('Cache-Control', 'private, no-store');
        }

        return $response;
    }
}
