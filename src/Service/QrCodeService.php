<?php

namespace App\Service;

use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QRGdImagePNG;
use chillerlan\QRCode\Output\QRMarkupSVG;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;

/**
 * Servicio generador de códigos QR en formato SVG (embebido) y PNG (descargable)
 * apoyado en la librería `chillerlan/php-qrcode`.
 *
 * Se utiliza en dos puntos:
 * 1. QR público de cada programa de recompensa (dashboard + descarga PNG imprimible).
 * 2. QR individual de la tarjeta del cliente (con `?r={rewardToken}` cuando tiene premio listo).
 */
class QrCodeService
{
    /**
     * Genera un código QR en SVG codificado como Data URI (`data:image/svg+xml;base64,...`)
     * ideal para renderizar directamente en etiquetas `<img src="...">` sin pérdida de calidad.
     */
    public function generateSvgDataUri(string $content): string
    {
        $options = new QROptions([
            'outputInterface' => QRMarkupSVG::class,
            'eccLevel' => EccLevel::M, // Corrección de errores nivel M (~15% de daño tolerable)
            'outputBase64' => true,
            'addQuietzone' => true,
            'quietzoneSize' => 2,
            'svgPreserveAspectRatio' => 'xMidYMid meet',
        ]);

        return (new QRCode($options))->render($content);
    }

    /**
     * Genera el binario PNG de alta resolución (requiere extensión PHP GD) para descarga e impresión.
     *
     * @param int $scale Factor de escala por módulo (por defecto 10; 12 en descarga de programa).
     */
    public function generatePngBinary(string $content, int $scale = 10): string
    {
        $options = new QROptions([
            'outputInterface' => QRGdImagePNG::class,
            'eccLevel' => EccLevel::M,
            'outputBase64' => false,
            'addQuietzone' => true,
            'quietzoneSize' => 2,
            'scale' => $scale,
            'imageTransparent' => false, // Fondo blanco sólido para asegurar contraste al imprimir
        ]);

        return (new QRCode($options))->render($content);
    }
}
