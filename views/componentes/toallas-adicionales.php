<?php

declare(strict_types=1);

/**
 * v7.30 (pedido del 02/12/2026): toalla + cantidad de toallas adicionales que tiene la pieza. Se ve siempre, con 0 si
 * no hay. Sin dato (área común, o falló la lectura) no sale. Ver ToallasService::adicionalesVigentes().
 *
 * El dibujo va en línea: es propio y no suma archivos a public/assets (que en producción va al docroot).
 */
if (!function_exists('toallasAdicionales')) {
    /** @param string $expr expresión de Alpine con el objeto que trae `toallas_adicionales` (p. ej. `hab`) */
    function toallasAdicionales(string $expr): string
    {
        $n = htmlspecialchars($expr, ENT_QUOTES, 'UTF-8') . '.toallas_adicionales';
        return <<<HTML
<template x-if="{$n} !== null && {$n} !== undefined">
    <span class="inline-flex items-center gap-1.5 shrink-0" role="img" data-toallas
          :title="'Toallas adicionales: ' + {$n}" :aria-label="'Toallas adicionales: ' + {$n}">
        <svg xmlns="http://www.w3.org/2000/svg" width="28" height="28" viewBox="0 0 32 32" aria-hidden="true">
            <path d="M10 6h16v17H10z" fill="#e11d62" stroke="#312e81" stroke-width="1.5" stroke-linejoin="round"/>
            <path d="M6 6h16v21H6z" fill="#f9a8c4" stroke="#312e81" stroke-width="1.5" stroke-linejoin="round"/>
            <path d="M6.8 21.5h14.4M6.8 24h14.4" stroke="#fff" stroke-width="1.3"/>
            <path d="M3 6h26" stroke="#6366f1" stroke-width="2.6" stroke-linecap="round"/>
            <circle cx="3" cy="6" r="2.2" fill="#6366f1" stroke="#312e81"/><circle cx="29" cy="6" r="2.2" fill="#6366f1" stroke="#312e81"/>
        </svg>
        <span class="font-oswald text-2xl font-semibold leading-none"
              :class="{$n} > 0 ? 'text-rose-600 dark:text-rose-400' : 'text-gray-400 dark:text-gray-500'" x-text="{$n}"></span>
    </span>
</template>
HTML;
    }
}
