<?php

namespace App;

use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

/**
 * Núcleo principal de la aplicación Symfony (Loyalty QR).
 *
 * Configura la zona horaria predeterminada de PHP al iniciar el Kernel
 * para que todas las fechas de sellos, filtros por día/mes y reglas de
 * "1 sello por día" utilicen la hora local de México.
 */
class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    /**
     * Inicializa el Kernel fijando la zona horaria local antes del arranque estándar.
     */
    public function boot(): void
    {
        // Garantiza consistencia en cálculos de "hoy", inactividad y registros diarios.
        date_default_timezone_set('America/Mexico_City');
        parent::boot();
    }
}
