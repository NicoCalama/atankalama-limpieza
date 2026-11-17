<?php

declare(strict_types=1);

namespace Atankalama\Limpieza\Services;

use Atankalama\Limpieza\Core\Database;
use Atankalama\Limpieza\Core\Logger;

/**
 * v7.28 (pedido del 16/11/2026): catálogo de opciones «Cada N días» que se eligen por pieza en la ventana «Sábanas»
 * del menú ⋮ de la tarjeta. Se edita en Ajustes → Checklists y listas → Sábanas (permiso sabanas.editar_opciones: Admin y Supervisora).
 *
 * Solo se agregan y se activan/desactivan: no se borran ni se les cambia el número, porque las piezas que ya tienen
 * una opción la usan hasta su fecha (desactivarla solo la saca del selector). El orden es por número de días.
 */
final class SabanasOpcionesService
{
    public const MIN_DIAS = 1;
    public const MAX_DIAS = 30;

    /**
     * @return list<array{id: int, cada_n_dias: int, nombre: string, activo: bool}>
     */
    public function listar(bool $soloActivas = true): array
    {
        $filas = Database::fetchAll(
            'SELECT id, cada_n_dias, activo FROM #__sabanas_opciones'
            . ($soloActivas ? ' WHERE activo = 1' : '')
            . ' ORDER BY cada_n_dias, id'
        );
        return array_map(self::publica(...), $filas);
    }

    public function crear(int $cadaNDias, int $actorId): int
    {
        if ($cadaNDias < self::MIN_DIAS || $cadaNDias > self::MAX_DIAS) {
            throw new SabanasException(
                'DIAS_INVALIDOS',
                'Los días van de ' . self::MIN_DIAS . ' a ' . self::MAX_DIAS . '.',
                400
            );
        }
        $existente = Database::fetchOne('SELECT id, activo FROM #__sabanas_opciones WHERE cada_n_dias = ?', [$cadaNDias]);
        if ($existente !== null) {
            $mensaje = (int) $existente['activo'] === 1
                ? 'Ya existe la opción «' . self::nombre($cadaNDias) . '».'
                : 'Ya existe la opción «' . self::nombre($cadaNDias) . '», desactivada: actívala en vez de crearla de nuevo.';
            throw new SabanasException('OPCION_DUPLICADA', $mensaje, 409);
        }
        try {
            Database::execute(
                'INSERT INTO #__sabanas_opciones (cada_n_dias, creado_por) VALUES (?, ?)',
                [$cadaNDias, $actorId]
            );
        } catch (\PDOException $e) {
            // Carrera del doble toque: el UNIQUE frena al segundo.
            if ((string) $e->getCode() === '23000') {
                throw new SabanasException('OPCION_DUPLICADA', 'Ya existe la opción «' . self::nombre($cadaNDias) . '».', 409);
            }
            throw $e;
        }
        $id = Database::lastInsertId();
        Logger::audit($actorId, 'sabanas.opcion_crear', 'sabanas_opcion', $id, ['cada_n_dias' => $cadaNDias], 'ui');
        return $id;
    }

    /** Activa o desactiva una opción (desactivada sale del selector; las piezas que la tienen la usan hasta su fecha). */
    public function cambiarActivo(int $id, bool $activo, int $actorId): void
    {
        $fila = Database::fetchOne('SELECT id, cada_n_dias, activo FROM #__sabanas_opciones WHERE id = ?', [$id]);
        if ($fila === null) {
            throw new SabanasException('OPCION_NO_ENCONTRADA', 'No encontramos esa opción.', 404);
        }
        if (((int) $fila['activo'] === 1) === $activo) {
            return;
        }
        Database::execute(
            "UPDATE #__sabanas_opciones SET activo = ?, updated_at = strftime('%Y-%m-%dT%H:%M:%fZ', 'now') WHERE id = ?",
            [$activo ? 1 : 0, $id]
        );
        Logger::audit($actorId, $activo ? 'sabanas.opcion_activar' : 'sabanas.opcion_desactivar', 'sabanas_opcion', $id, [
            'cada_n_dias' => (int) $fila['cada_n_dias'],
        ], 'ui');
    }

    /**
     * Una opción que se puede elegir para una pieza. $permitirInactivaId: la que la pieza ya tiene se puede volver a
     * guardar (p. ej. para correr la fecha) aunque se haya desactivado.
     *
     * @return array{id: int, cada_n_dias: int, nombre: string, activo: bool}
     */
    public function elegible(int $id, ?int $permitirInactivaId = null): array
    {
        $fila = Database::fetchOne('SELECT id, cada_n_dias, activo FROM #__sabanas_opciones WHERE id = ?', [$id]);
        if ($fila === null || ((int) $fila['activo'] !== 1 && $id !== $permitirInactivaId)) {
            throw new SabanasException('OPCION_INVALIDA', 'Esa opción de sábanas ya no está disponible.', 400);
        }
        return self::publica($fila);
    }

    public static function nombre(int $cadaNDias): string
    {
        return $cadaNDias === 1 ? 'Todos los días' : "Cada {$cadaNDias} días";
    }

    /**
     * @param array<string, mixed> $fila
     * @return array{id: int, cada_n_dias: int, nombre: string, activo: bool}
     */
    private static function publica(array $fila): array
    {
        $n = (int) $fila['cada_n_dias'];
        return [
            'id' => (int) $fila['id'],
            'cada_n_dias' => $n,
            'nombre' => self::nombre($n),
            'activo' => (int) $fila['activo'] === 1,
        ];
    }
}
