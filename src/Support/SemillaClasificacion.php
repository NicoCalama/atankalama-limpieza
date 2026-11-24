<?php

declare(strict_types=1);

namespace Atankalama\Limpieza\Support;

/**
 * v7.29: la clasificación de problemas por hotel (Lugar › Dónde › Qué pasó, lista `ticket_tipo` de
 * `listas_opciones`) convertida en sentencias SQL. Es la ÚNICA siembra del árbol: la usan
 * scripts/seed.php, TestDatabase::sembrarClasificacion(), scripts/migrate-add-clasificacion-tickets.php
 * y el SQL de producción. Ver docs/ajustes.md §2.3.
 *
 * Cada sentencia es un `INSERT … SELECT … WHERE NOT EXISTS` portable (token `#__`, dialecto SQLite, sin
 * parámetros): se puede correr dos veces sin duplicar, y cada una busca su padre adentro (sin variables
 * `@` ni tablas derivadas de literales), así que un pegado cortado o repetido no deja huérfanos.
 *  - Los lugares fijos se reconocen por su marca `pide`: si alguien renombró «Pieza», no se crea otra.
 *  - Los demás nodos se reconocen por su nombre bajo su padre.
 */
final class SemillaClasificacion
{
    private const LISTA = 'ticket_tipo';

    /** Nombre de la raíz común y apagada que agrupa las opciones de antes de la v7.29 (dec. 23). */
    public const ANTERIOR = 'Clasificación anterior';

    /** @return list<array{nombre: string, pide: ?string, donde: array<string, list<string>>}> */
    public static function arbol(): array
    {
        return require dirname(__DIR__, 2) . '/database/seeds/ticket_tipo_arbol.php';
    }

    /**
     * Las sentencias de la semilla, en orden (cada padre antes que sus hijos). Sin $codigoHotel cubren
     * todos los hoteles de la tabla `hoteles`; con él, solo ese: es la forma de sembrar un hotel nuevo en
     * su deploy sin volver a sembrar las listas ya editadas de los otros (dec. 14).
     *
     * @return list<string>
     */
    public static function sentencias(?string $codigoHotel = null): array
    {
        $filtroHotel = '';
        $joinHotel = '';
        if ($codigoHotel !== null) {
            if (preg_match('/^[a-z0-9_]+$/', $codigoHotel) !== 1) {
                throw new \InvalidArgumentException("Código de hotel no válido: {$codigoHotel}");
            }
            $filtroHotel = " AND h.codigo = '{$codigoHotel}'";
            $joinHotel = ' JOIN #__hoteles h ON h.id = l.hotel_id';
        }
        $lista = self::LISTA;
        $sentencias = [];
        foreach (self::arbol() as $iLugar => $lugar) {
            $nombreLugar = self::literal($lugar['nombre']);
            $pide = $lugar['pide'];
            // Cómo se encuentra este lugar desde sus hijos (alias l): por la marca si es fijo, si no por nombre.
            $esteLugar = $pide !== null
                ? "l.pide = '{$pide}'"
                : "l.nombre = {$nombreLugar} AND l.pide IS NULL";
            $existeLugar = $pide !== null
                ? "o.pide = '{$pide}'"
                : "o.nombre = {$nombreLugar}";
            $pideSql = $pide !== null ? "'{$pide}'" : 'NULL';
            $ordenLugar = $iLugar + 1;
            $sentencias[] = "INSERT INTO #__listas_opciones (lista, hotel_id, padre_id, nombre, pide, activo, orden)"
                . " SELECT '{$lista}', h.id, 0, {$nombreLugar}, {$pideSql}, 1, {$ordenLugar} FROM #__hoteles h"
                . " WHERE NOT EXISTS (SELECT 1 FROM #__listas_opciones o WHERE o.lista = '{$lista}'"
                . " AND o.hotel_id = h.id AND o.padre_id = 0 AND {$existeLugar}){$filtroHotel}";

            $iDonde = 0;
            foreach ($lugar['donde'] as $nombreDonde => $quePaso) {
                $iDonde++;
                $donde = self::literal($nombreDonde);
                $sentencias[] = "INSERT INTO #__listas_opciones (lista, hotel_id, padre_id, nombre, pide, activo, orden)"
                    . " SELECT '{$lista}', l.hotel_id, l.id, {$donde}, NULL, 1, {$iDonde} FROM #__listas_opciones l{$joinHotel}"
                    . " WHERE l.lista = '{$lista}' AND l.hotel_id <> 0 AND l.padre_id = 0 AND {$esteLugar}{$filtroHotel}"
                    . " AND NOT EXISTS (SELECT 1 FROM #__listas_opciones o WHERE o.lista = '{$lista}'"
                    . " AND o.hotel_id = l.hotel_id AND o.padre_id = l.id AND o.nombre = {$donde})";

                foreach ($quePaso as $iQue => $nombreQue) {
                    $que = self::literal($nombreQue);
                    $ordenQue = $iQue + 1;
                    $sentencias[] = "INSERT INTO #__listas_opciones (lista, hotel_id, padre_id, nombre, pide, activo, orden)"
                        . " SELECT '{$lista}', d.hotel_id, d.id, {$que}, NULL, 1, {$ordenQue}"
                        . " FROM #__listas_opciones d JOIN #__listas_opciones l ON l.id = d.padre_id{$joinHotel}"
                        . " WHERE d.lista = '{$lista}' AND d.hotel_id <> 0 AND d.nombre = {$donde}"
                        . " AND l.lista = '{$lista}' AND l.padre_id = 0 AND {$esteLugar}{$filtroHotel}"
                        . " AND NOT EXISTS (SELECT 1 FROM #__listas_opciones o WHERE o.lista = '{$lista}'"
                        . " AND o.hotel_id = d.hotel_id AND o.padre_id = d.id AND o.nombre = {$que})";
                }
            }
        }
        return $sentencias;
    }

    /**
     * Las 2 sentencias de «Clasificación anterior» (dec. 23): crean la raíz común y apagada SOLO si hay
     * opciones de antes de la v7.29 (nodos de `ticket_tipo` con hotel 0 en el nivel de arriba), y cuelgan
     * de ella todas esas opciones, apagadas, sin renombrar y con su id. Van DESPUÉS de la semilla: si la
     * semilla falla a medias, las opciones viejas siguen encendidas. Solo tocan hotel 0, nunca la semilla.
     *
     * @return list<string>
     */
    public static function sentenciasAnterior(): array
    {
        $lista = self::LISTA;
        $anterior = self::literal(self::ANTERIOR);
        $buscarAnterior = "SELECT a.id FROM #__listas_opciones a WHERE a.lista = '{$lista}'"
            . " AND a.hotel_id = 0 AND a.padre_id = 0 AND a.nombre = {$anterior}";
        return [
            "INSERT INTO #__listas_opciones (lista, hotel_id, padre_id, nombre, pide, activo, orden)"
                . " SELECT '{$lista}', 0, 0, {$anterior}, NULL, 0, 0 FROM #__listas_opciones v"
                . " WHERE v.lista = '{$lista}' AND v.hotel_id = 0 AND v.padre_id = 0"
                . " AND NOT EXISTS ({$buscarAnterior}) LIMIT 1",
            // La tabla derivada con LIMIT 1 evita el error #1093 de MariaDB (leer la tabla que se actualiza).
            "UPDATE #__listas_opciones SET padre_id = (SELECT x.id FROM ({$buscarAnterior} LIMIT 1) x), activo = 0"
                . " WHERE lista = '{$lista}' AND hotel_id = 0 AND padre_id = 0 AND nombre <> {$anterior}",
        ];
    }

    /** Literal SQL con la comilla simple duplicada. Las comillas dobles y la barra invertida no se aceptan. */
    private static function literal(string $texto): string
    {
        if (str_contains($texto, '"') || str_contains($texto, '\\')) {
            throw new \InvalidArgumentException("Nombre no válido para la semilla: {$texto}");
        }
        return "'" . str_replace("'", "''", $texto) . "'";
    }
}
