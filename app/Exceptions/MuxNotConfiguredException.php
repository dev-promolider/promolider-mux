<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Se lanza cuando falta configuración obligatoria de Mux.
 * Se traduce en una respuesta HTTP 503.
 */
class MuxNotConfiguredException extends RuntimeException
{
    public static function mux(string $message): self
    {
        // Mensaje alineado con el resto del ecosistema: "Mux no está configurado".
        return new self($message !== '' ? $message : 'Mux no está configurado');
    }
}
