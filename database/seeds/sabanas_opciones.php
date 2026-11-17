<?php

declare(strict_types=1);

/**
 * Opciones iniciales «Cada N días» para elegir por pieza en la ventana «Sábanas» del menú ⋮ de la tarjeta (v7.28,
 * pedido del 16/11/2026: el catálogo parte con 5 y 7 días; se agregan o desactivan en Ajustes → Checklists y
 * listas → Sábanas).
 *
 * Los carga scripts/seed.php, scripts/migrate-add-sabanas-por-pieza.php (solo si la tabla está vacía) y
 * TestDatabase.
 *
 * @return list<int>
 */
return [5, 7];
