<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Request;

/**
 * Mitiga GHSA-8h64-cpq2-9h2g antes de los TransformsRequest de Laravel 8.
 * Aplica el presupuesto de 20 MiB de claves del parche oficial sin construir
 * los prefijos largos que causan la amplificación. No modifica cuerpo ni archivos.
 */
class ValidateInputKeySize
{
    protected $maxKeyBytes = 20 * 1024 * 1024;

    public function handle(Request $request, Closure $next)
    {
        $keyBytes = 0;
        $this->validateKeys($request->query->all(), 0, $keyBytes);

        if ($request->isJson()) {
            $this->validateKeys($request->json()->all(), 0, $keyBytes);
        } elseif ($request->request !== $request->query) {
            $this->validateKeys($request->request->all(), 0, $keyBytes);
        }

        return $next($request);
    }

    private function validateKeys(array $data, int $prefixLength, int &$keyBytes): void
    {
        foreach ($data as $key => $value) {
            $pathLength = $prefixLength + strlen((string) $key);
            $keyBytes += $pathLength;

            if ($keyBytes > $this->maxKeyBytes) {
                throw new PostTooLargeException('El tamaño acumulado de las claves de entrada es demasiado grande.');
            }

            if (is_array($value)) {
                $this->validateKeys($value, $pathLength + 1, $keyBytes);
            }
        }
    }
}
