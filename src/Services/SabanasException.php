<?php

declare(strict_types=1);

namespace Atankalama\Limpieza\Services;

use RuntimeException;

/** v7.28: errores de sábanas por pieza (opción, cambio manual) y de su catálogo de opciones. */
final class SabanasException extends RuntimeException
{
    public function __construct(
        public readonly string $codigo,
        string $mensaje,
        public readonly int $httpStatus = 400,
    ) {
        parent::__construct($mensaje);
    }
}
