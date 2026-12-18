<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bearer fixo do PriceHub (config services.pricehub.api_token = PRICEHUB_API_TOKEN).
 * Token não configurado fecha a rota: nunca fica aberta por falta de variável.
 */
final class TokenPriceHub
{
    public function handle(Request $request, Closure $next): Response
    {
        $esperado = (string) config('services.pricehub.api_token', '');
        $recebido = (string) $request->bearerToken();

        if ($esperado === '' || $recebido === '' || ! hash_equals($esperado, $recebido)) {
            return response()->json(['message' => 'Não autorizado.'], 401);
        }

        return $next($request);
    }
}
