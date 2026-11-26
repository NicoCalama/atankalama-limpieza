<?php

declare(strict_types=1);

namespace Atankalama\Limpieza\Controllers;

use Atankalama\Limpieza\Core\Config;
use Atankalama\Limpieza\Core\Request;
use Atankalama\Limpieza\Core\Response;
use Atankalama\Limpieza\Core\Url;
use Atankalama\Limpieza\Core\View;
use Atankalama\Limpieza\Helpers\Changelog;
use Atankalama\Limpieza\Services\AuthService;
use Atankalama\Limpieza\Support\PantallaInicio;

final class PaginasController
{
    public function __construct(
        private readonly AuthService $auth = new AuthService(),
    ) {
    }

    public function raiz(Request $request): Response
    {
        if ($request->usuario !== null) {
            $target = $this->auth->calcularHomeTarget($request->usuario);
            return self::redirect($target);
        }
        return self::redirect('/login');
    }

    public function login(Request $request): Response
    {
        if ($request->usuario !== null) {
            $target = $this->auth->calcularHomeTarget($request->usuario);
            return self::redirect($target);
        }
        return View::renderizar('login');
    }

    public function cambiarContrasena(Request $request): Response
    {
        if ($request->usuario === null) {
            return self::redirect('/login');
        }
        return View::conLayout('cambiar-contrasena', [
            'usuario' => $request->usuario,
            'titulo' => 'Cambiar contraseña',
        ]);
    }

    public function home(Request $request): Response
    {
        if ($request->usuario === null) {
            return self::redirect('/login');
        }
        if ($request->usuario->requiereCambioPwd) {
            return self::redirect('/cambiar-contrasena');
        }
        // Sin Inicio propio (Recepción): su Inicio es Habitaciones. Redirige acá, sin pintar el layout.
        if (!PantallaInicio::tienePantallaPropia($request->usuario)) {
            return self::redirect('/habitaciones');
        }
        return View::conLayout('home', [
            'usuario' => $request->usuario,
            'titulo' => 'Inicio',
        ]);
    }

    public function edificios(Request $request): Response
    {
        if ($request->usuario === null) {
            return self::redirect('/login');
        }
        // v7: permiso propio (antes alcanzaba con habitaciones.ver_todas, así que Recepción también entraba).
        // Sin permiso, de vuelta a Ajustes como el resto de sus páginas: la vista 'error' que se usaba acá no
        // existe y respondía un 500 (bug previo, visible al sacarle el permiso a Recepción).
        if (!$request->usuario->tienePermiso('habitaciones.gestionar_edificios')) {
            return self::redirect('/ajustes');
        }
        return View::conLayout('edificios', [
            'usuario' => $request->usuario,
            'titulo' => 'Edificios y Mapeo',
        ]);
    }

    public function habitaciones(Request $request): Response
    {
        if ($request->usuario === null) {
            return self::redirect('/login');
        }
        if ($request->usuario->requiereCambioPwd) {
            return self::redirect('/cambiar-contrasena');
        }
        return View::conLayout('habitaciones', [
            'usuario' => $request->usuario,
            'titulo' => 'Habitaciones',
        ]);
    }

    public function habitacionDetalle(Request $request): Response
    {
        if ($request->usuario === null) {
            return self::redirect('/login');
        }
        if ($request->usuario->requiereCambioPwd) {
            return self::redirect('/cambiar-contrasena');
        }
        $id = $request->rutaInt('id');
        if ($id === null) {
            return self::redirect('/habitaciones');
        }
        return View::conLayout('habitacion-detalle', [
            'usuario' => $request->usuario,
            'habitacionId' => $id,
            'titulo' => 'Habitación',
        ]);
    }

    public function asignaciones(Request $request): Response
    {
        if ($request->usuario === null) {
            return self::redirect('/login');
        }
        if ($request->usuario->requiereCambioPwd) {
            return self::redirect('/cambiar-contrasena');
        }
        return View::conLayout('asignaciones', [
            'usuario' => $request->usuario,
            'titulo' => 'Asignaciones',
        ]);
    }

    /** «Cambio Tarea» (v7.16): horas que alguien de Aseo estuvo hoy en otra área. Ver docs/cambio-tarea.md. */
    public function cambioTarea(Request $request): Response
    {
        if ($request->usuario === null) {
            return self::redirect('/login');
        }
        if ($request->usuario->requiereCambioPwd) {
            return self::redirect('/cambiar-contrasena');
        }
        if (!$request->usuario->tienePermiso('cambio_tarea.registrar')) {
            return self::redirect('/home');
        }
        return View::conLayout('cambio-tarea', [
            'usuario' => $request->usuario,
            'titulo' => 'Cambio Tarea',
        ]);
    }

    public function espacios(Request $request): Response
    {
        if ($request->usuario === null) {
            return self::redirect('/login');
        }
        if ($request->usuario->requiereCambioPwd) {
            return self::redirect('/cambiar-contrasena');
        }
        if (!$request->usuario->tienePermiso('espacios.ver')) {
            return self::redirect('/home');
        }
        return View::conLayout('espacios', [
            'usuario' => $request->usuario,
            'titulo' => 'Áreas comunes',
        ]);
    }

    public function ajustesRbac(Request $request): Response
    {
        if ($request->usuario === null) {
            return self::redirect('/login');
        }
        if ($request->usuario->requiereCambioPwd) {
            return self::redirect('/cambiar-contrasena');
        }
        if (!$request->usuario->tienePermiso('permisos.asignar_a_rol')) {
            return self::redirect('/home');
        }
        return View::conLayout('ajustes-rbac', [
            'usuario' => $request->usuario,
            'titulo' => 'Roles y permisos',
        ]);
    }

    public function ajustes(Request $request): Response
    {
        if ($request->usuario === null) {
            return self::redirect('/login');
        }
        if ($request->usuario->requiereCambioPwd) {
            return self::redirect('/cambiar-contrasena');
        }
        return View::conLayout('ajustes', [
            'usuario' => $request->usuario,
            'titulo' => 'Ajustes',
        ]);
    }

    public function ajustesChecklists(Request $request): Response
    {
        if ($request->usuario === null) {
            return self::redirect('/login');
        }
        if ($request->usuario->requiereCambioPwd) {
            return self::redirect('/cambiar-contrasena');
        }
        // v7.3: la página suma la pestaña «Listas» (listas de selección); v7.27: «Tareas» (catálogo de áreas beta).
        // Entra quien puede editar alguna de las tres, o solo ver las tareas.
        if (!$request->usuario->tienePermiso('checklists.editar') && !$request->usuario->tienePermiso('listas.editar')
            && !$request->usuario->tienePermiso('tareas.editar') && !$request->usuario->tienePermiso('tareas.ver')
            && !$request->usuario->tienePermiso('sabanas.editar_opciones')) { // v7.28: pestaña Sábanas
            return self::redirect('/ajustes');
        }
        return View::conLayout('ajustes-checklists', [
            'usuario' => $request->usuario,
            'titulo' => 'Checklists y listas',
        ]);
    }

    public function ajustesColores(Request $request): Response
    {
        if ($request->usuario === null) {
            return self::redirect('/login');
        }
        if ($request->usuario->requiereCambioPwd) {
            return self::redirect('/cambiar-contrasena');
        }
        if (!$request->usuario->tienePermiso('apariencia.editar')) {
            return self::redirect('/ajustes');
        }
        return View::conLayout('ajustes-colores', [
            'usuario' => $request->usuario,
            'titulo' => 'Colores',
        ]);
    }

    public function ajustesVersiones(Request $request): Response
    {
        if ($request->usuario === null) {
            return self::redirect('/login');
        }
        if ($request->usuario->requiereCambioPwd) {
            return self::redirect('/cambiar-contrasena');
        }
        // Sin permiso: el historial no expone nada sensible y la gracia es que todo el
        // equipo (y la empresa) vea qué cambió en cada versión.
        return View::conLayout('ajustes-versiones', [
            'usuario' => $request->usuario,
            'titulo' => 'Versiones',
            'versiones' => Changelog::versiones(),
        ]);
    }

    public function ajustesMiCuenta(Request $request): Response
    {
        if ($request->usuario === null) {
            return self::redirect('/login');
        }
        if ($request->usuario->requiereCambioPwd) {
            return self::redirect('/cambiar-contrasena');
        }
        return View::conLayout('ajustes-mi-cuenta', [
            'usuario' => $request->usuario,
            'titulo' => 'Mi cuenta',
        ]);
    }

    public function ajustesTurnos(Request $request): Response
    {
        if ($request->usuario === null) {
            return self::redirect('/login');
        }
        if ($request->usuario->requiereCambioPwd) {
            return self::redirect('/cambiar-contrasena');
        }
        if (!$request->usuario->tienePermiso('turnos.ver')) {
            return self::redirect('/ajustes');
        }
        return View::conLayout('ajustes-turnos', [
            'usuario' => $request->usuario,
            'titulo' => 'Turnos',
        ]);
    }

    /** Ajustes → Inspección pre-entrega: qué hace un NO (interruptor) y el catálogo de motivos. */
    public function ajustesRevisionEntrega(Request $request): Response
    {
        if ($request->usuario === null) {
            return self::redirect('/login');
        }
        if ($request->usuario->requiereCambioPwd) {
            return self::redirect('/cambiar-contrasena');
        }
        if (!$request->usuario->tienePermiso('revision_entrega.configurar')) {
            return self::redirect('/ajustes');
        }
        return View::conLayout('ajustes-revision-entrega', [
            'usuario' => $request->usuario,
            'titulo' => 'Inspección pre-entrega',
        ]);
    }

    /** Ajustes → Cloudbeds (v7.8): qué hacer cuando una pieza sale de mantención o de cerrada. */
    public function ajustesCloudbeds(Request $request): Response
    {
        if ($request->usuario === null) {
            return self::redirect('/login');
        }
        if ($request->usuario->requiereCambioPwd) {
            return self::redirect('/cambiar-contrasena');
        }
        if (!$request->usuario->tienePermiso('cloudbeds.configurar_credenciales')) {
            return self::redirect('/ajustes');
        }
        return View::conLayout('ajustes-cloudbeds', [
            'usuario' => $request->usuario,
            'titulo' => 'Cloudbeds',
        ]);
    }

    public function ajustesImportarTurnos(Request $request): Response
    {
        if ($request->usuario === null) {
            return self::redirect('/login');
        }
        if ($request->usuario->requiereCambioPwd) {
            return self::redirect('/cambiar-contrasena');
        }
        if (!$request->usuario->tienePermiso('turnos.importar')) {
            return self::redirect('/ajustes/turnos');
        }
        return View::conLayout('ajustes/importar-turnos', [
            'usuario' => $request->usuario,
            'titulo' => 'Importar turnos',
        ]);
    }

    /**
     * Pantalla «Todas las alertas»: destino del enlace "Ver todas las alertas (N)" que los
     * dos Inicios muestran cuando hay más de 5. Mismo permiso que la bandeja del Inicio y
     * que GET /api/alertas, de donde se alimenta.
     */
    public function alertas(Request $request): Response
    {
        if ($request->usuario === null) {
            return self::redirect('/login');
        }
        if ($request->usuario->requiereCambioPwd) {
            return self::redirect('/cambiar-contrasena');
        }
        if (!$request->usuario->tienePermiso('alertas.recibir_predictivas')) {
            return self::redirect('/home');
        }
        return View::conLayout('alertas', [
            'usuario' => $request->usuario,
            'titulo' => 'Alertas',
        ]);
    }

    public function ajustesAlertas(Request $request): Response
    {
        if ($request->usuario === null) {
            return self::redirect('/login');
        }
        if ($request->usuario->requiereCambioPwd) {
            return self::redirect('/cambiar-contrasena');
        }
        if (!$request->usuario->tienePermiso('alertas.configurar_umbrales')) {
            return self::redirect('/ajustes');
        }
        return View::conLayout('ajustes-alertas', [
            'usuario' => $request->usuario,
            'titulo' => 'Alertas',
        ]);
    }

    /** v7.23: Ajustes → Hora de la tarde (solo Admin, habitaciones.configurar_hora_tarde). */
    public function ajustesHoraTarde(Request $request): Response
    {
        if ($request->usuario === null) {
            return self::redirect('/login');
        }
        if ($request->usuario->requiereCambioPwd) {
            return self::redirect('/cambiar-contrasena');
        }
        if (!$request->usuario->tienePermiso('habitaciones.configurar_hora_tarde')) {
            return self::redirect('/ajustes');
        }
        return View::conLayout('ajustes-hora-tarde', [
            'usuario' => $request->usuario,
            'titulo' => 'Hora de la tarde',
        ]);
    }

    public function usuarios(Request $request): Response
    {
        if ($request->usuario === null) {
            return self::redirect('/login');
        }
        if ($request->usuario->requiereCambioPwd) {
            return self::redirect('/cambiar-contrasena');
        }
        return View::conLayout('usuarios', [
            'usuario' => $request->usuario,
            'titulo' => 'Usuarios',
        ]);
    }

    public function tickets(Request $request): Response
    {
        if ($request->usuario === null) {
            return self::redirect('/login');
        }
        if ($request->usuario->requiereCambioPwd) {
            return self::redirect('/cambiar-contrasena');
        }
        return View::conLayout('tickets', [
            'usuario' => $request->usuario,
            'titulo' => 'Tickets',
        ]);
    }

    public function auditoriaBandeja(Request $request): Response
    {
        if ($request->usuario === null) {
            return self::redirect('/login');
        }
        if ($request->usuario->requiereCambioPwd) {
            return self::redirect('/cambiar-contrasena');
        }
        if (!$request->usuario->tienePermiso('auditoria.ver_bandeja')) {
            return self::redirect('/home');
        }
        return View::conLayout('auditoria-bandeja', [
            'usuario' => $request->usuario,
            'titulo' => 'Inspección',
        ]);
    }

    public function auditoriaDetalle(Request $request): Response
    {
        if ($request->usuario === null) {
            return self::redirect('/login');
        }
        if ($request->usuario->requiereCambioPwd) {
            return self::redirect('/cambiar-contrasena');
        }
        $id = $request->rutaInt('id');
        if ($id === null) {
            return self::redirect('/home');
        }
        return View::conLayout('auditoria-detalle', [
            'usuario' => $request->usuario,
            'habitacionId' => $id,
            'titulo' => 'Inspección',
        ]);
    }

    public function reportes(Request $request): Response
    {
        if ($request->usuario === null) {
            return self::redirect('/login');
        }
        if ($request->usuario->requiereCambioPwd) {
            return self::redirect('/cambiar-contrasena');
        }
        if (!$request->usuario->tienePermiso('reportes.ver')) {
            return self::redirect('/home');
        }
        return View::conLayout('reportes', [
            'usuario' => $request->usuario,
            'titulo'  => 'Reportes · RRHH',
        ]);
    }

    /**
     * /reportes/operaciones (v7.28): reportes de la operación del hotel, en pestañas según el permiso. Toallas (lo
     * que entrega Recepción contra lo que recupera Aseo) con reportes.ver, como RRHH; Tickets (v7.29) con
     * reportes.ver_tickets. Basta con uno de los dos para entrar.
     */
    public function reportesOperaciones(Request $request): Response
    {
        if ($request->usuario === null) {
            return self::redirect('/login');
        }
        if ($request->usuario->requiereCambioPwd) {
            return self::redirect('/cambiar-contrasena');
        }
        if (!$request->usuario->tieneAlgunPermiso(['reportes.ver', 'reportes.ver_tickets'])) {
            return self::redirect('/home');
        }
        return View::conLayout('reportes-operaciones', [
            'usuario' => $request->usuario,
            'titulo'  => 'Reportes · Operaciones',
            'puedeToallas' => $request->usuario->tienePermiso('reportes.ver'),
            'puedeTickets' => $request->usuario->tienePermiso('reportes.ver_tickets'),
            'puedePersonas' => $request->usuario->tienePermiso('reportes.ver_tickets_personas'),
        ]);
    }

    /**
     * Manifest PWA generado en runtime: start_url, scope, iconos y shortcuts
     * salen con el prefijo BASE_PATH, así una sola fuente sirve para dev (raíz)
     * y prod (subpath /limpieza). No existe public/manifest.json estático.
     */
    public function manifest(Request $request): Response
    {
        $base = Url::base();
        $manifest = [
            'name' => 'Atankalama Limpieza',
            'short_name' => 'Limpieza',
            'description' => 'Gestión de limpieza hotelera Atankalama Corp',
            'start_url' => $base . '/home',
            'scope' => $base . '/',
            'display' => 'standalone',
            'orientation' => 'portrait-primary',
            'background_color' => '#111827',
            'theme_color' => '#2563eb',
            'lang' => 'es',
            'icons' => [
                [
                    'src' => $base . '/assets/img/icon-192.png',
                    'sizes' => '192x192',
                    'type' => 'image/png',
                    'purpose' => 'any maskable',
                ],
                [
                    'src' => $base . '/assets/img/icon-512.png',
                    'sizes' => '512x512',
                    'type' => 'image/png',
                    'purpose' => 'any maskable',
                ],
            ],
            'shortcuts' => [
                [
                    'name' => 'Mis habitaciones',
                    'url' => $base . '/habitaciones',
                    'description' => 'Ver habitaciones asignadas',
                ],
                [
                    'name' => 'Inspección',
                    'url' => $base . '/auditoria',
                    'description' => 'Bandeja de inspección',
                ],
            ],
            'categories' => ['productivity', 'utilities'],
        ];

        $json = json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) ?: '{}';
        return new Response(200, $json, 'application/manifest+json; charset=utf-8');
    }

    /**
     * Sirve recursos estáticos específicos de vistas (CSS y JS modulados en views/recursos/).
     * Cumple con la regla de separación de assets y caché por filemtime().
     */
    public function servirRecurso(Request $request): Response
    {
        $ruta = $request->ruta['ruta'] ?? '';
        if (preg_match('#^[a-zA-Z0-9_\-\./]+\.(css|js)$#', $ruta) !== 1) {
            return Response::error('RECURSO_INVALIDO', 'Recurso inválido.', 404);
        }

        $base = realpath(Config::basePath() . '/views/recursos');
        if ($base === false) {
            return Response::error('RECURSO_NO_ENCONTRADO', 'Directorio de recursos no encontrado.', 404);
        }

        $absoluta = realpath($base . DIRECTORY_SEPARATOR . $ruta);
        if ($absoluta === false || !str_starts_with($absoluta, $base . DIRECTORY_SEPARATOR)) {
            return Response::error('RECURSO_NO_ENCONTRADO', 'Recurso no encontrado.', 404);
        }

        $contenido = file_get_contents($absoluta);
        if ($contenido === false) {
            return Response::error('ERROR_LECTURA', 'Error al leer el recurso.', 500);
        }

        $mime = str_ends_with($ruta, '.css') ? 'text/css; charset=utf-8' : 'application/javascript; charset=utf-8';
        return (new Response(200, $contenido, $mime))
            ->conHeader('Cache-Control', 'public, max-age=31536000, immutable');
    }

    private static function redirect(string $url): Response
    {
        // $url llega sin prefijo ('/login'); acá se antepone BASE_PATH una sola vez.
        $response = new Response(302, '', 'text/html; charset=utf-8');
        return $response->conHeader('Location', Url::a($url));
    }
}
