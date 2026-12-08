<?php

namespace App\Service;

use App\Entity\Customer;
use App\Entity\CustomerDevice;
use App\Repository\CustomerDeviceRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;

/**
 * Emite y valida la cookie de "dispositivo recordado" del cliente (sin contraseña).
 *
 * Patrón selector+validador: la cookie guarda `selector:validador` en claro. `selector`
 * se busca tal cual en BD; solo entonces se compara el hash SHA-256 del validador recibido
 * contra `CustomerDevice::validatorHash`, con `hash_equals()` para evitar timing attacks.
 * Una fuga de la tabla `customer_device` nunca entrega cookies utilizables, porque el
 * validador en claro nunca se guarda.
 */
class CustomerDeviceService
{
    public const COOKIE_NAME = 'lq_customer_device';
    private const DEVICE_TTL_DAYS = 180;

    public function __construct(
        private readonly CustomerDeviceRepository $deviceRepository,
        private readonly EntityManagerInterface $em,
    ) {
    }

    /** Empareja un dispositivo nuevo a `$customer` y devuelve la cookie lista para adjuntar a la respuesta. */
    public function issueCookie(Customer $customer, Request $request): Cookie
    {
        $selector = bin2hex(random_bytes(16));
        $validator = bin2hex(random_bytes(32));
        $expiresAt = new \DateTimeImmutable('+' . self::DEVICE_TTL_DAYS . ' days');

        $device = new CustomerDevice();
        $device->setCustomer($customer);
        $device->setSelector($selector);
        $device->setValidatorHash(hash('sha256', $validator));
        $device->setExpiresAt($expiresAt);
        $device->setUserAgent(mb_substr((string) $request->headers->get('User-Agent'), 0, 255));

        $this->em->persist($device);
        $this->em->flush();

        return Cookie::create(self::COOKIE_NAME)
            ->withValue($selector . ':' . $validator)
            ->withExpires($expiresAt)
            ->withHttpOnly(true)
            ->withSecure($request->isSecure())
            ->withSameSite(Cookie::SAMESITE_LAX)
            ->withPath('/');
    }

    /** Resuelve el cliente dueño de una cookie `selector:validador`, o `null` si no es válida. */
    public function resolveFromCookie(string $cookieValue): ?Customer
    {
        $parts = explode(':', $cookieValue, 2);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            return null;
        }
        [$selector, $validator] = $parts;

        $device = $this->deviceRepository->findOneBySelector($selector);
        if ($device === null || $device->isExpired()) {
            return null;
        }

        if (!hash_equals($device->getValidatorHash(), hash('sha256', $validator))) {
            return null;
        }

        $device->touch();
        $this->em->flush();

        return $device->getCustomer();
    }

    /** Cookie de borrado, usada al cerrar sesión de cliente. */
    public function expiredCookie(): Cookie
    {
        return Cookie::create(self::COOKIE_NAME)
            ->withValue('')
            ->withExpires(new \DateTimeImmutable('-1 year'))
            ->withHttpOnly(true)
            ->withSameSite(Cookie::SAMESITE_LAX)
            ->withPath('/');
    }
}
