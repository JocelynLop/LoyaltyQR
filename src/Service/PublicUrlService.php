<?php

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;

/**
 * Resuelve la mejor URL base pública alcanzable para incrustar en códigos QR y enlaces compartibles.
 *
 * Problema que resuelve: cuando el dueño del negocio abre el panel desde `localhost` o una IP LAN,
 * los QR generados con esa dirección local no funcionarían al escanearse desde celulares externos.
 *
 * Orden de prioridad para resolver el origen (`resolveBaseOrigin`):
 * 1. El host de la petición actual si ya es público (dominio o IP pública).
 * 2. La variable de entorno opcional `PUBLIC_BASE_URL`.
 * 3. El último origen público recordado automáticamente en `var/share/public_base_url.txt`
 *    (registrado por `PublicUrlSubscriber` cuando se accede vía túnel como Cloudflare/ngrok).
 * 4. Como último recurso, el esquema y host de la petición actual.
 */
class PublicUrlService
{
    private readonly string $cacheFile;

    public function __construct(
        #[Autowire('%kernel.project_dir%')]
        string $projectDir,
    ) {
        $this->cacheFile = $projectDir . '/var/share/public_base_url.txt';
    }

    /**
     * Persiste el origen actual en archivo de caché si la petición llegó mediante un host público.
     */
    public function rememberIfPublic(Request $request): void
    {
        $host = $request->getHost();
        if (!$this->isPublicHost($host)) {
            return;
        }

        $origin = rtrim($request->getSchemeAndHttpHost(), '/');
        if ($origin === '') {
            return;
        }

        $current = $this->readCachedPublicOrigin();
        if ($current === $origin) {
            return;
        }

        $dir = dirname($this->cacheFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        @file_put_contents($this->cacheFile, $origin);
    }

    /**
     * Combina el origen público resuelto con una ruta relativa de Symfony.
     */
    public function buildPublicUrl(Request $request, string $relativePath): string
    {
        $path = '/' . ltrim($relativePath, '/');
        $base = $this->resolveBaseOrigin($request);

        return rtrim($base, '/') . $path;
    }

    /**
     * Determina el esquema + host base que debe utilizarse para URLs externas.
     */
    public function resolveBaseOrigin(Request $request): string
    {
        $requestHost = $request->getHost();
        if ($this->isPublicHost($requestHost)) {
            return rtrim($request->getSchemeAndHttpHost(), '/');
        }

        $envBase = trim((string) ($_ENV['PUBLIC_BASE_URL'] ?? $_SERVER['PUBLIC_BASE_URL'] ?? ''));
        if ($envBase !== '' && filter_var($envBase, FILTER_VALIDATE_URL)) {
            return rtrim($envBase, '/');
        }

        $cached = $this->readCachedPublicOrigin();
        if ($cached !== null) {
            return $cached;
        }

        return rtrim($request->getSchemeAndHttpHost(), '/');
    }

    /**
     * Determina si un host es públicamente accesible (descarta `localhost`, `.local` e IPs privadas/reservadas).
     */
    public function isPublicHost(string $host): bool
    {
        $clean = strtolower(trim($host));
        if ($clean === '' || $clean === 'localhost' || str_ends_with($clean, '.local')) {
            return false;
        }

        if (filter_var($clean, FILTER_VALIDATE_IP) !== false) {
            return filter_var(
                $clean,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
            ) !== false;
        }

        return true;
    }

    /**
     * Lee y valida el último origen público almacenado en disco.
     */
    private function readCachedPublicOrigin(): ?string
    {
        if (!is_file($this->cacheFile)) {
            return null;
        }

        $content = trim((string) @file_get_contents($this->cacheFile));
        if ($content === '' || filter_var($content, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        $host = parse_url($content, PHP_URL_HOST);
        if (!is_string($host) || !$this->isPublicHost($host)) {
            return null;
        }

        return rtrim($content, '/');
    }
}
