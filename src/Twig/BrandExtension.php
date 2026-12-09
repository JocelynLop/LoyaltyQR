<?php

namespace App\Twig;

use App\Service\BrandThemeService;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Extensión personalizada de Twig para exponer utilidades de marca y personalización.
 *
 * Funciones registradas en plantillas:
 * - `lq_stamp_icon_svg(iconKey, class)`: devuelve el `<svg>` seguro del icono de sello elegido.
 * - `lq_brand_catalog()`: expone estilos de tarjeta, iconos, formas y paletas de colores.
 * - `lq_on_brand_color(primary, secondary)`: color de texto (blanco o casi-negro) legible
 *   sobre el degradado `--lq-brand-color`/`--lq-brand-secondary` elegido por el negocio.
 */
class BrandExtension extends AbstractExtension
{
    public function __construct(
        private readonly BrandThemeService $brandThemeService,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            // Marcado como `is_safe: ['html']` porque `getIconSvg()` devuelve SVG controlado y escapado.
            new TwigFunction('lq_stamp_icon_svg', [$this, 'renderStampIconSvg'], ['is_safe' => ['html']]),
            new TwigFunction('lq_brand_catalog', [$this, 'getCatalog']),
            new TwigFunction('lq_on_brand_color', [$this->brandThemeService, 'resolveOnBrandTextColor']),
        ];
    }

    /**
     * Renderiza el SVG en línea para un icono de sello a partir de su clave del catálogo.
     */
    public function renderStampIconSvg(string $iconKey, string $class = 'stamp-check'): string
    {
        return $this->brandThemeService->getIconSvg($iconKey, $class);
    }

    /**
     * Devuelve el catálogo completo de opciones de personalización visual.
     *
     * @return array<string, mixed>
     */
    public function getCatalog(): array
    {
        return [
            'cardStyles' => BrandThemeService::CARD_STYLES,
            'stampIcons' => BrandThemeService::STAMP_ICONS,
            'stampShapes' => BrandThemeService::STAMP_SHAPES,
            'colorPresets' => BrandThemeService::COLOR_PRESETS,
        ];
    }
}
