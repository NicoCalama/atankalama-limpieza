<?php
/**
 * Bottom tab bar para móvil (md:hidden).
 * Los items se filtran según permisos del usuario.
 * Variable requerida: $usuario (Atankalama\Limpieza\Models\Usuario)
 *
 * Ícono + texto. El texto va más chico (10px) y con espaciado apretado que la
 * versión original (12px) para que quepan los ítems + "Salir" sin cortarse en
 * celulares angostos. Se probó reemplazar el texto por un popover (mouse-over /
 * mantener presionado), pero el celular no tiene un equivalente confiable a
 * "mouse por encima sin tocar" — se volvió al texto siempre visible.
 */

// Path SIN el prefijo BASE_PATH (las comparaciones de abajo usan rutas de app).
$rutaActual = \Atankalama\Limpieza\Core\Url::rutaActual();

$items = [];

// Inicio — salvo para quien no tiene Inicio propio (Recepción: su Inicio es Habitaciones, que queda
// primera). Se decide por permisos en PantallaInicio, igual que views/home.php.
if (\Atankalama\Limpieza\Support\PantallaInicio::tienePantallaPropia($usuario)) {
    $items[] = [
        'ruta' => '/home',
        'icono' => 'home',
        'label' => 'Inicio',
        'activo' => in_array($rutaActual, ['/home', '/home-trabajador', '/home-supervisora', '/home-recepcion', '/home-admin']),
    ];
}

// Habitaciones — visible si puede ver propias o todas
if ($usuario->tieneAlgunPermiso(['habitaciones.ver_asignadas_propias', 'habitaciones.ver_todas'])) {
    $items[] = [
        'ruta' => '/habitaciones',
        'icono' => 'clipboard-list',
        // v7.28: nombres cortos en la barra del celular (Nicolás, 17/11/2026: con 8 botones se cortaban «Habit…»,
        // «Inspe…», «Asign…»). El menú lateral y el título de cada pantalla siguen con el nombre completo.
        'label' => 'Piezas',
        'activo' => str_starts_with($rutaActual, '/habitaciones'),
    ];
}

// Alertas: el panel ya aparece en la home (Supervisora/Admin); no hay página dedicada en MVP.

// Auditoría — visible con permiso auditoria.ver_bandeja (faltaba: el sidebar de
// escritorio ya lo tenía, pero en móvil no había forma de llegar a /auditoria).
if ($usuario->tienePermiso('auditoria.ver_bandeja')) {
    $items[] = [
        'ruta' => '/auditoria',
        'icono' => 'shield-check',
        'label' => 'Inspec.',
        'activo' => str_starts_with($rutaActual, '/auditoria'),
    ];
}

// Tickets — si puede ver la lista (ver_propios/ver_todos), enlaza a /tickets. Si solo
// puede crear (ej. Trabajador), el botón abre directo el modal de reporte: no tiene
// lista que ver, pero sí debe poder reportar un problema desde cualquier pantalla.
$puedeVerTickets = $usuario->tieneAlgunPermiso(['tickets.ver_propios', 'tickets.ver_todos']);
$puedeCrearTickets = $usuario->tienePermiso('tickets.crear');
if ($puedeVerTickets || $puedeCrearTickets) {
    $items[] = [
        'tipo' => $puedeVerTickets ? 'link' : 'accion',
        'ruta' => '/tickets',
        'icono' => 'wrench',
        'label' => $puedeVerTickets ? 'Tickets' : 'Reportar',
        'activo' => str_starts_with($rutaActual, '/tickets'),
    ];
}

// Asignaciones — visible con permiso asignaciones.asignar_manual
if ($usuario->tienePermiso('asignaciones.asignar_manual')) {
    $items[] = [
        'ruta' => '/asignaciones',
        'icono' => 'users',
        'label' => 'Asignar',
        'activo' => str_starts_with($rutaActual, '/asignaciones'),
    ];
}

// Áreas comunes — visible con permiso espacios.ver (faltaba: el sidebar de
// escritorio ya lo tenía, pero en móvil no había forma de llegar a /espacios).
if ($usuario->tienePermiso('espacios.ver')) {
    $items[] = [
        'ruta' => '/espacios',
        'icono' => 'building-2',
        // Corto: con 7 pestañas cada una mide ~47 px y «Áreas comunes» salía cortado (v7.14).
        // El menú lateral de escritorio y el título de la pantalla siguen diciendo «Áreas comunes».
        'label' => 'Áreas',
        'activo' => str_starts_with($rutaActual, '/espacios'),
    ];
}

// Ajustes — visible para todos. v7.28 (pedido del 16/11/2026): Reportes sale de Ajustes y se divide en RRHH y
// Operaciones; en el celular, quien los ve tiene un botón «Más» (+) que abre la lista Reportes RRHH, Reportes
// Operaciones y Ajustes (Nicolás, 17/11/2026), así la barra queda en 7 botones + Salir. Sin ningún permiso de
// reportes (reportes.ver ni reportes.ver_tickets), Ajustes sigue como botón directo.
$ajustes = [
    'ruta' => '/ajustes',
    'icono' => 'settings',
    'label' => 'Ajustes',
    'activo' => str_starts_with($rutaActual, '/ajustes'),
];
// v7.29: Operaciones también se abre con reportes.ver_tickets (pestaña Tickets); RRHH sigue solo con reportes.ver.
if ($usuario->tieneAlgunPermiso(['reportes.ver', 'reportes.ver_tickets'])) {
    $verRrhh = $usuario->tienePermiso('reportes.ver');
    $verTickets = $usuario->tienePermiso('reportes.ver_tickets');
    $hijos = [];
    if ($verRrhh) {
        $hijos[] = ['ruta' => '/reportes', 'label' => 'Reportes · RRHH', 'icono' => 'bar-chart-3', 'detalle' => 'KPIs, mensual, bono, horas extras', 'activo' => $rutaActual === '/reportes'];
    }
    $hijos[] = [
        'ruta' => '/reportes/operaciones', 'label' => 'Reportes · Operaciones', 'icono' => 'layers',
        'detalle' => $verRrhh && $verTickets ? 'Toallas y tickets' : ($verTickets ? 'Tickets' : 'Toallas'),
        'activo' => str_starts_with($rutaActual, '/reportes/operaciones'),
    ];
    $hijos[] = ['ruta' => '/ajustes', 'label' => 'Ajustes', 'icono' => 'settings', 'detalle' => 'Usuarios, turnos, checklists y más', 'activo' => $ajustes['activo']];
    $items[] = [
        'tipo' => 'menu',
        'ruta' => $verRrhh ? '/reportes' : '/reportes/operaciones',
        'icono' => 'plus',
        'label' => 'Más',
        'activo' => str_starts_with($rutaActual, '/reportes') || $ajustes['activo'],
        'hijos' => $hijos,
    ];
} else {
    $items[] = $ajustes;
}

?>

<nav x-data="{ menuAbierto: null }" @keydown.escape.window="menuAbierto = null"
     class="fixed bottom-0 left-0 right-0 bg-white dark:bg-gray-800 border-t border-gray-200 dark:border-gray-700 md:hidden z-30 safe-area-bottom">
    <?php foreach ($items as $i => $item): ?>
        <?php if (($item['tipo'] ?? 'link') === 'menu'): ?>
            <!-- Lista que abre el botón (v7.28: Reportes → RRHH / Operaciones), sobre la barra. -->
            <div x-show="menuAbierto === <?= (int) $i ?>" x-cloak class="fixed inset-0 z-30 bg-black/30" @click="menuAbierto = null"></div>
            <div x-show="menuAbierto === <?= (int) $i ?>" x-cloak x-transition
                 class="absolute bottom-full left-2 right-2 mb-2 z-40 max-w-lg mx-auto bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-xl shadow-lg p-2 space-y-1"
                 role="menu" aria-label="<?= htmlspecialchars((string) $item['label'], ENT_QUOTES, 'UTF-8') ?>">
                <?php foreach ($item['hijos'] as $hijo): ?>
                    <a href="<?= htmlspecialchars(u((string) $hijo['ruta']), ENT_QUOTES, 'UTF-8') ?>" role="menuitem"
                       class="flex items-center gap-3 min-h-[52px] px-3 rounded-lg
                              <?= $hijo['activo'] ? 'bg-blue-50 dark:bg-blue-900/30 text-blue-700 dark:text-blue-300' : 'text-gray-800 dark:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-700' ?>">
                        <i data-lucide="<?= htmlspecialchars((string) $hijo['icono'], ENT_QUOTES, 'UTF-8') ?>" class="w-5 h-5 flex-shrink-0"></i>
                        <span class="flex-1">
                            <span class="block text-sm font-semibold"><?= htmlspecialchars((string) $hijo['label'], ENT_QUOTES, 'UTF-8') ?></span>
                            <span class="block text-xs text-gray-500 dark:text-gray-400"><?= htmlspecialchars((string) $hijo['detalle'], ENT_QUOTES, 'UTF-8') ?></span>
                        </span>
                    </a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    <?php endforeach; ?>
    <div class="relative z-40 flex max-w-lg mx-auto bg-white dark:bg-gray-800">
        <?php foreach ($items as $i => $item): ?>
            <?php
            $clases = 'flex-1 min-w-0 min-h-[52px] flex flex-col items-center justify-center gap-0.5 transition-colors '
                . ($item['activo']
                    ? 'text-blue-600 dark:text-blue-400'
                    : 'text-gray-500 dark:text-gray-400 hover:bg-gray-50 dark:hover:bg-gray-700');
            $contenido = '<i data-lucide="' . htmlspecialchars((string) $item['icono'], ENT_QUOTES, 'UTF-8') . '" class="w-5 h-5"></i>'
                . '<span class="text-[10px] leading-none truncate max-w-full px-0.5">' . htmlspecialchars((string) $item['label'], ENT_QUOTES, 'UTF-8') . '</span>';
            ?>
            <?php if (($item['tipo'] ?? 'link') === 'menu'): ?>
                <button type="button" class="<?= $clases ?>" aria-haspopup="menu"
                        :aria-expanded="menuAbierto === <?= (int) $i ?> ? 'true' : 'false'"
                        @click="menuAbierto = menuAbierto === <?= (int) $i ?> ? null : <?= (int) $i ?>">
                    <?= $contenido ?>
                </button>
            <?php elseif (($item['tipo'] ?? 'link') === 'accion'): ?>
                <button type="button" class="<?= $clases ?>"
                        onclick="window.dispatchEvent(new CustomEvent('abrir-modal-ticket', { detail: {} }))">
                    <?= $contenido ?>
                </button>
            <?php else: ?>
                <a href="<?= htmlspecialchars(u((string) $item['ruta']), ENT_QUOTES, 'UTF-8') ?>" class="<?= $clases ?>">
                    <?= $contenido ?>
                </a>
            <?php endif; ?>
        <?php endforeach; ?>

        <!-- Cerrar sesión: siempre visible, en todas las páginas y roles -->
        <button type="button"
                onclick="if (confirm('¿Cerrar sesión?')) Alpine.store('auth').cerrarSesion();"
                aria-label="Cerrar sesión"
                class="w-12 flex-shrink-0 min-h-[52px] flex flex-col items-center justify-center gap-0.5 transition-colors
                       text-gray-500 dark:text-gray-400 hover:bg-gray-50 dark:hover:bg-gray-700
                       border-l border-gray-200 dark:border-gray-700">
            <i data-lucide="log-out" class="w-5 h-5"></i>
            <span class="text-[10px] leading-none">Salir</span>
        </button>
    </div>
</nav>
