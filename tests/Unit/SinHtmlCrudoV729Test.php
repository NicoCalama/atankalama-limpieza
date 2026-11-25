<?php

declare(strict_types=1);

namespace Atankalama\Limpieza\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * v7.29 (T20): los nombres que se editan desde Ajustes (hotel, lugar, dónde, qué pasó, pieza y área) se
 * muestran siempre como texto: x-text o un nodo de texto, nunca como HTML. Este test falla si alguna de las
 * pantallas que los muestran empieza a usar x-html, innerHTML, outerHTML o insertAdjacentHTML. Cada bloque
 * de la v7.29 suma aquí las pantallas que toca.
 */
final class SinHtmlCrudoV729Test extends TestCase
{
    private const ARCHIVOS = [
        'views/ajustes/listas-opciones.php',
        'views/recursos/ajustes/listas-opciones.js',
        'views/componentes/modal-ticket-nuevo.php',
        'views/recursos/componentes/modal-ticket-nuevo.js',
        'views/reportes-operaciones.php',
        'views/componentes/reportes-tickets.php',
        'views/tickets.php',
        'views/recursos/tickets/tickets.js',
    ];

    public function testNingunaPantallaInsertaNombresComoHtml(): void
    {
        $raiz = dirname(__DIR__, 2);
        foreach (self::ARCHIVOS as $archivo) {
            $contenido = file_get_contents($raiz . '/' . $archivo);
            $this->assertIsString($contenido, "no se pudo leer {$archivo}");
            foreach (['x-html', 'innerHTML', 'outerHTML', 'insertAdjacentHTML'] as $prohibido) {
                $this->assertStringNotContainsString($prohibido, $contenido, "{$archivo} usa {$prohibido}");
            }
        }
    }
}
