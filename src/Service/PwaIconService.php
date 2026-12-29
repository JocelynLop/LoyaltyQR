<?php

namespace App\Service;

use App\Entity\Business;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Genera, en memoria y al vuelo (sin GD no funciona: requiere la extensión PHP GD), el
 * icono PWA personalizado de un negocio para `PwaController` (manifest dinámico por
 * negocio, ver F8 → personalización PWA).
 *
 * Reglas visuales:
 * - Fondo: `Business::primaryColor` (el mismo color de marca que ya usa toda su tarjeta).
 * - Si el negocio subió logotipo (`logoPath`), se centra sobre ese fondo conservando su
 *   transparencia original (PNG/WEBP) y sin deformarlo (se ajusta por el lado más grande).
 * - Si no hay logotipo, se dibujan en blanco sus iniciales (igual que el avatar circular
 *   del panel, `_topbar.html.twig`) con la tipografía de marca de la app (Plus Jakarta
 *   Sans, vendorizada en `src/Resources/fonts/` bajo licencia SIL OFL).
 */
class PwaIconService
{
    private const SAFE_ZONE_RATIO = 0.64; // deja margen para el recorte de iconos "maskable"

    public function __construct(
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
    }

    /** @return string Bytes PNG listos para enviar como respuesta HTTP. */
    public function generatePng(Business $business, int $size): string
    {
        $canvas = imagecreatetruecolor($size, $size);
        [$r, $g, $b] = $this->hexToRgb($business->getBrandColor());
        $bgColor = imagecolorallocate($canvas, $r, $g, $b);
        imagefill($canvas, 0, 0, $bgColor);

        $logoFile = $this->resolveLogoPath($business);
        if ($logoFile !== null) {
            $this->compositeLogo($canvas, $logoFile, $size);
        } else {
            $this->drawInitials($canvas, $size, $business->getBusinessName() ?? '');
        }

        ob_start();
        imagepng($canvas);
        $bytes = (string) ob_get_clean();
        imagedestroy($canvas);

        return $bytes;
    }

    /** Hash corto que cambia si cambia cualquier dato visual del icono (para ETag/cache-busting). */
    public function fingerprint(Business $business): string
    {
        $logoFile = $this->resolveLogoPath($business);
        $logoStamp = $logoFile !== null ? (string) @filemtime($logoFile) : 'none';

        return substr(md5(implode('|', [
            $business->getId(),
            $business->getBusinessName(),
            $business->getBrandColor(),
            $business->getLogoPath(),
            $logoStamp,
        ])), 0, 16);
    }

    private function resolveLogoPath(Business $business): ?string
    {
        $logoPath = $business->getLogoPath();
        if ($logoPath === null) {
            return null;
        }

        $fullPath = $this->projectDir . '/public' . $logoPath;

        return is_file($fullPath) ? $fullPath : null;
    }

    private function compositeLogo(\GdImage $canvas, string $logoFile, int $size): void
    {
        $extension = strtolower(pathinfo($logoFile, PATHINFO_EXTENSION));
        $source = match ($extension) {
            'png' => @imagecreatefrompng($logoFile),
            'jpg', 'jpeg' => @imagecreatefromjpeg($logoFile),
            'webp' => @imagecreatefromwebp($logoFile),
            default => false,
        };

        if (!$source instanceof \GdImage) {
            return;
        }

        imagealphablending($source, false);
        imagesavealpha($source, true);

        $srcWidth = imagesx($source);
        $srcHeight = imagesy($source);
        $safeSize = (int) round($size * self::SAFE_ZONE_RATIO);
        $scale = min($safeSize / $srcWidth, $safeSize / $srcHeight, 1.0);
        $dstWidth = max(1, (int) round($srcWidth * $scale));
        $dstHeight = max(1, (int) round($srcHeight * $scale));
        $dstX = (int) round(($size - $dstWidth) / 2);
        $dstY = (int) round(($size - $dstHeight) / 2);

        imagecopyresampled($canvas, $source, $dstX, $dstY, 0, 0, $dstWidth, $dstHeight, $srcWidth, $srcHeight);
        imagedestroy($source);
    }

    private function drawInitials(\GdImage $canvas, int $size, string $businessName): void
    {
        $fontFile = $this->projectDir . '/src/Resources/fonts/PlusJakartaSans-Variable.ttf';
        $initials = mb_strtoupper(mb_substr(trim($businessName) ?: 'LQ', 0, 2));
        $white = imagecolorallocate($canvas, 255, 255, 255);
        $fontSize = $size * 0.36;

        $bbox = imagettfbbox($fontSize, 0, $fontFile, $initials);
        $textWidth = abs($bbox[4] - $bbox[0]);
        $textHeight = abs($bbox[5] - $bbox[1]);
        $x = (int) round(($size - $textWidth) / 2 - $bbox[0]);
        $y = (int) round(($size - $textHeight) / 2 - $bbox[1]);

        imagettftext($canvas, $fontSize, 0, $x, $y, $white, $fontFile, $initials);
    }

    /** @return array{0: int, 1: int, 2: int} */
    private function hexToRgb(?string $hex): array
    {
        $hex = ltrim((string) $hex, '#');
        if (!preg_match('/^[0-9a-fA-F]{6}$/', $hex)) {
            return [0x1e, 0x3a, 0x8a]; // Business::DEFAULT_PRIMARY_COLOR (getBrandColor() ya lo garantiza)
        }

        return [hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2))];
    }
}
