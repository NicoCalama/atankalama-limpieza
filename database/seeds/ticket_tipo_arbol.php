<?php

declare(strict_types=1);

/**
 * v7.29: lista inicial de la clasificación de problemas (lista `ticket_tipo` de `listas_opciones`),
 * aprobada por Nicolás el 24/11/2026. Es la misma para cada hotel: después cada hotel la edita por su
 * lado en Ajustes → Checklists y listas → «Clasificación de problemas» (decisiones 14 y 24).
 *
 * Niveles: Lugar › Dónde › Qué pasó (opcional). El número de pieza y el área común NO son niveles: los
 * pide el lugar con su marca `pide` («Pieza» pide la pieza, «Áreas comunes» pide el área; dec. 17).
 * «Otro» solo va en Lugar («Otro lugar») y en Dónde; nunca en Qué pasó (dec. 16).
 *
 * Una sola fuente: la convierte en sentencias SQL src/Support/SemillaClasificacion.php, que usan
 * scripts/seed.php, los tests (TestDatabase::sembrarClasificacion), la migración
 * scripts/migrate-add-clasificacion-tickets.php y el SQL de producción. Sin `const` ni funciones: se
 * puede incluir varias veces. El orden del arreglo es el orden en pantalla.
 *
 * @return list<array{nombre: string, pide: ?string, donde: array<string, list<string>>}>
 */

// Los lugares que no son una pieza parten con los mismos «dónde», sin «qué pasó».
$afuera = [
    'Luz o enchufe' => [],
    'Agua o fuga' => [],
    'Puerta o cerradura' => [],
    'Piso, muro o techo' => [],
    'Vidrio o ventana' => [],
    'Mueble o equipo' => [],
    'Otro' => [],
];

return [
    [
        'nombre' => 'Pieza',
        'pide' => 'pieza',
        'donde' => [
            'Jabonero' => ['Suelto o roto', 'Falta', 'Le entra agua'],
            'Mueble (velador, clóset, silla)' => ['Roto o suelto', 'Falta'],
            'TV o control' => ['No enciende', 'Sin señal', 'Control no funciona'],
            'Mal olor' => ['En el baño', 'En la habitación'],
            'Luz de la habitación' => ['No enciende', 'Parpadea'],
            'Luz del baño' => ['No enciende', 'Parpadea'],
            'Enchufe o interruptor' => ['No funciona', 'Suelto o quemado'],
            'Puerta o cerradura' => ['No cierra', 'Tarjeta o llave no funciona', 'Chapa suelta'],
            'Ducha o tina' => ['Fuga de agua', 'Sin agua caliente', 'Poca presión', 'Desagüe tapado', 'Agua sale de la ducha'],
            'Inodoro' => ['Fuga de agua', 'Tapado', 'No descarga', 'Estanque o tapa suelta'],
            'Lavamanos' => ['Fuga de agua', 'Desagüe tapado', 'Llave en mal estado'],
            'Toallero, espejo o accesorio' => ['Suelto o roto', 'Falta'],
            'Extractor' => ['No funciona', 'Ruido'],
            'Cama' => ['Rota o suelta', 'Colchón en mal estado'],
            'Calefacción o aire' => ['No funciona', 'Ruido'],
            'Ventana o cortina' => ['No cierra', 'Cortina rota o suelta'],
            'Techo, muro o piso' => ['Filtración de agua', 'Roto o dañado'],
            'Otro' => [],
        ],
    ],
    ['nombre' => 'Áreas comunes', 'pide' => 'area', 'donde' => $afuera],
    // En los dos hoteles (dec. 24), aunque en Atankalama «Recepción» también sea un área común.
    ['nombre' => 'Recepción', 'pide' => null, 'donde' => $afuera],
    ['nombre' => 'Otro lugar', 'pide' => null, 'donde' => $afuera],
];
