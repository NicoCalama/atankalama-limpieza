<?php
/**
 * Sidebar lateral para desktop (hidden en móvil, visible md: y arriba).
 * Los items se filtran según permisos del usuario.
 * Variable requerida: $usuario (Atankalama\Limpieza\Models\Usuario)
 */

// Path SIN el prefijo BASE_PATH (las comparaciones de abajo usan rutas de app).
$rutaActual = \Atankalama\Limpieza\Core\Url::rutaActual();

$items = [];

// Inicio — salvo para quien no tiene Inicio propio (Recepción: su Inicio es Habitaciones). Ver PantallaInicio.
if (\Atankalama\Limpieza\Support\PantallaInicio::tienePantallaPropia($usuario)) {
    $items[] = [
        'ruta' => '/home',
        'icono' => 'home',
        'label' => 'Inicio',
        'activo' => in_array($rutaActual, ['/home', '/home-trabajador', '/home-supervisora', '/home-recepcion', '/home-admin']),
    ];
}

if ($usuario->tieneAlgunPermiso(['habitaciones.ver_asignadas_propias', 'habitaciones.ver_todas'])) {
    $items[] = [
        'ruta' => '/habitaciones',
        'icono' => 'clipboard-list',
        'label' => 'Habitaciones',
        'activo' => str_starts_with($rutaActual, '/habitaciones'),
    ];
}

if ($usuario->tienePermiso('asignaciones.asignar_manual')) {
    $items[] = [
        'ruta' => '/asignaciones',
        'icono' => 'users',
        'label' => 'Asignaciones',
        'activo' => str_starts_with($rutaActual, '/asignaciones'),
    ];
}

// v7.16: horas que alguien de Aseo estuvo hoy en otra área. En el celular se entra desde el Inicio de la
// supervisora (la barra de abajo ya no tiene espacio).
if ($usuario->tienePermiso('cambio_tarea.registrar')) {
    $items[] = [
        'ruta' => '/cambio-tarea',
        'icono' => 'shuffle',
        'label' => 'Cambio Tarea',
        'activo' => str_starts_with($rutaActual, '/cambio-tarea'),
    ];
}

if ($usuario->tienePermiso('espacios.ver')) {
    $items[] = [
        'ruta' => '/espacios',
        'icono' => 'building-2',
        'label' => 'Áreas comunes',
        'activo' => str_starts_with($rutaActual, '/espacios'),
    ];
}



if ($usuario->tienePermiso('auditoria.ver_bandeja')) {
    $items[] = [
        'ruta' => '/auditoria',
        'icono' => 'shield-check',
        'label' => 'Inspección',
        'activo' => str_starts_with($rutaActual, '/auditoria'),
    ];
}

// Alertas: el panel ya aparece en la home (Supervisora/Admin); no hay página dedicada en MVP.

if ($usuario->tieneAlgunPermiso(['tickets.ver_propios', 'tickets.ver_todos'])) {
    $items[] = [
        'ruta' => '/tickets',
        'icono' => 'wrench',
        'label' => 'Tickets',
        'activo' => str_starts_with($rutaActual, '/tickets'),
    ];
}

// v7.28 (pedido del 16/11/2026): Reportes sale de Ajustes a su propio ítem, que despliega RRHH y Operaciones.
// Usuarios e Importar turnos siguen en /ajustes. v7.29: Operaciones también se abre con reportes.ver_tickets
// (pestaña Tickets); RRHH sigue solo con reportes.ver.
if ($usuario->tieneAlgunPermiso(['reportes.ver', 'reportes.ver_tickets'])) {
    $verRrhh = $usuario->tienePermiso('reportes.ver');
    $hijos = [];
    if ($verRrhh) {
        $hijos[] = ['ruta' => '/reportes', 'label' => 'RRHH', 'activo' => $rutaActual === '/reportes'];
    }
    $hijos[] = ['ruta' => '/reportes/operaciones', 'label' => 'Operaciones', 'activo' => str_starts_with($rutaActual, '/reportes/operaciones')];
    $items[] = [
        'ruta' => $verRrhh ? '/reportes' : '/reportes/operaciones',
        'icono' => 'bar-chart-3',
        'label' => 'Reportes',
        'activo' => str_starts_with($rutaActual, '/reportes'),
        'hijos' => $hijos,
    ];
}

$items[] = [
    'ruta' => '/ajustes',
    'icono' => 'settings',
    'label' => 'Ajustes',
    'activo' => str_starts_with($rutaActual, '/ajustes'),
];

// Nombre corto para el sidebar
$primerNombre = explode(' ', $usuario->nombre)[0];
// Color determinístico basado en RUT
$colores = ['bg-blue-500', 'bg-emerald-500', 'bg-violet-500', 'bg-amber-500', 'bg-rose-500', 'bg-cyan-500', 'bg-indigo-500', 'bg-teal-500'];
$colorIdx = crc32($usuario->rut) % count($colores);
$avatarColor = $colores[abs($colorIdx)];
$inicial = mb_strtoupper(mb_substr($primerNombre, 0, 1));
?>

<aside class="hidden md:flex md:flex-col md:fixed md:inset-y-0 md:left-0 md:w-64 bg-white dark:bg-gray-800 border-r border-gray-200 dark:border-gray-700 z-40">
    <!-- Logo / Branding -->
    <div class="flex items-center gap-3 px-5 py-5 border-b border-gray-200 dark:border-gray-700">
        <div class="w-10 h-10 rounded-lg bg-blue-600 flex items-center justify-center">
            <i data-lucide="sparkles" class="w-5 h-5 text-white"></i>
        </div>
        <div>
            <p class="text-sm font-semibold text-gray-900 dark:text-gray-100">Atankalama</p>
            <p class="text-xs text-gray-500 dark:text-gray-400">Limpieza</p>
        </div>
    </div>

    <!-- Navegación -->
    <nav class="flex-1 overflow-y-auto py-4 px-3 space-y-1">
        <?php foreach ($items as $item): ?>
            <?php if (isset($item['hijos'])): ?>
                <!-- Ítem que despliega una lista (v7.28: Reportes → RRHH / Operaciones). Abierto si estás en una de sus pantallas. -->
                <div x-data="{ abierto: <?= $item['activo'] ? 'true' : 'false' ?> }">
                    <button type="button" @click="abierto = !abierto" :aria-expanded="abierto ? 'true' : 'false'"
                            class="w-full flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm font-medium transition-colors
                                   <?= $item['activo']
                                       ? 'text-blue-600 dark:text-blue-400'
                                       : 'text-gray-700 dark:text-gray-300 hover:bg-gray-100 dark:hover:bg-gray-700' ?>">
                        <i data-lucide="<?= htmlspecialchars((string) $item['icono'], ENT_QUOTES, 'UTF-8') ?>" class="w-5 h-5 flex-shrink-0"></i>
                        <span class="flex-1 text-left"><?= htmlspecialchars((string) $item['label'], ENT_QUOTES, 'UTF-8') ?></span>
                        <i data-lucide="chevron-down" class="w-4 h-4 flex-shrink-0 transition-transform" :class="abierto ? 'rotate-180' : ''"></i>
                    </button>
                    <div x-show="abierto" x-cloak class="mt-1 ml-8 space-y-1">
                        <?php foreach ($item['hijos'] as $hijo): ?>
                            <a href="<?= htmlspecialchars(u((string) $hijo['ruta']), ENT_QUOTES, 'UTF-8') ?>"
                               class="block px-3 py-2 rounded-lg text-sm font-medium transition-colors
                                      <?= $hijo['activo']
                                          ? 'bg-blue-50 dark:bg-blue-900/30 text-blue-600 dark:text-blue-400'
                                          : 'text-gray-700 dark:text-gray-300 hover:bg-gray-100 dark:hover:bg-gray-700' ?>">
                                <?= htmlspecialchars((string) $hijo['label'], ENT_QUOTES, 'UTF-8') ?>
                            </a>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php continue; ?>
            <?php endif; ?>
            <a href="<?= htmlspecialchars(u((string) $item['ruta']), ENT_QUOTES, 'UTF-8') ?>"
               class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm font-medium transition-colors
                      <?= $item['activo']
                          ? 'bg-blue-50 dark:bg-blue-900/30 text-blue-600 dark:text-blue-400'
                          : 'text-gray-700 dark:text-gray-300 hover:bg-gray-100 dark:hover:bg-gray-700' ?>">
                <i data-lucide="<?= htmlspecialchars((string) $item['icono'], ENT_QUOTES, 'UTF-8') ?>" class="w-5 h-5 flex-shrink-0"></i>
                <?= htmlspecialchars((string) $item['label'], ENT_QUOTES, 'UTF-8') ?>
            </a>
        <?php endforeach; ?>
    </nav>

    <!-- Usuario + cerrar sesión -->
    <div class="border-t border-gray-200 dark:border-gray-700 px-4 py-4 flex items-center gap-2">
        <a href="<?= u('/ajustes') ?>" class="flex items-center gap-3 group flex-1 min-w-0">
            <div class="w-9 h-9 rounded-full <?= htmlspecialchars((string) $avatarColor, ENT_QUOTES, 'UTF-8') ?> flex items-center justify-center text-white text-sm font-bold flex-shrink-0">
                <?= htmlspecialchars((string) $inicial, ENT_QUOTES, 'UTF-8') ?>
            </div>
            <div class="min-w-0">
                <p class="text-sm font-medium text-gray-900 dark:text-gray-100 truncate"><?= htmlspecialchars($primerNombre) ?></p>
                <p class="text-xs text-gray-500 dark:text-gray-400 truncate"><?= htmlspecialchars(implode(', ', $usuario->roles)) ?></p>
            </div>
        </a>
        <button type="button"
                onclick="if (confirm('¿Cerrar sesión?')) Alpine.store('auth').cerrarSesion();"
                title="Cerrar sesión"
                aria-label="Cerrar sesión"
                class="p-2 rounded-lg text-gray-400 hover:text-red-600 dark:hover:text-red-400 hover:bg-gray-100 dark:hover:bg-gray-700 transition-colors flex-shrink-0">
            <i data-lucide="log-out" class="w-5 h-5"></i>
        </button>
    </div>
</aside>
