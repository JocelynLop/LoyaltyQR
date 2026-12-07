<?php

namespace App\Service;

use App\Controller\CustomerPortalController;
use App\Entity\Customer;
use App\Repository\CustomerRepository;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Lógica de autenticación global de clientes (`Customer`), compartida entre:
 * - `CustomerPortalController::lookup()` (portal `/mi-tarjeta`).
 * - `BusinessAuthenticator` (formulario unificado de `/` y `/login`: cuando el
 *   identificador introducido no corresponde a ninguna cuenta `Business`, se intenta
 *   aquí como cliente antes de mostrar un error).
 *
 * A diferencia de `Business`, los clientes no usan Symfony Security: la sesión de
 * cliente autenticado se marca manualmente con la clave
 * `CustomerPortalController::SESSION_CUSTOMER_AUTH`.
 */
class CustomerAuthService
{
    public function __construct(
        private readonly CustomerRepository $customerRepository,
        private readonly UserPasswordHasherInterface $passwordHasher,
    ) {
    }

    /**
     * Busca cuentas `Customer` (en cualquier negocio) que coincidan con el correo o
     * teléfono dado y cuya contraseña sea válida. En éxito guarda la sesión de cliente
     * autenticado y devuelve `null`; en fallo devuelve un mensaje de error legible sin
     * modificar la sesión.
     */
    public function attemptGlobalLogin(SessionInterface $session, string $identifier, string $plainPassword): ?string
    {
        $identifier = trim($identifier);
        $candidates = $this->customerRepository->findAllByEmailOrPhone($identifier);

        $verified = [];
        $hasLegacyWithoutPassword = false;

        foreach ($candidates as $candidate) {
            if ($candidate->getPassword() === null) {
                $hasLegacyWithoutPassword = true;
                continue;
            }
            if ($this->passwordHasher->isPasswordValid($candidate, $plainPassword)) {
                $verified[] = $candidate;
            }
        }

        if ($verified !== []) {
            $this->storeAuth($session, $identifier, $verified);

            return null;
        }

        if ($candidates === []) {
            return 'No encontramos una cuenta con ese correo o teléfono.';
        }

        if ($hasLegacyWithoutPassword) {
            return 'Esta cuenta fue creada antes de activar contraseñas. Escanea el QR del negocio para configurar tu contraseña y proteger tu acceso.';
        }

        return 'Correo/teléfono o contraseña incorrectos.';
    }

    /**
     * Guarda en sesión las cuentas `Customer` ya verificadas por contraseña.
     *
     * @param Customer[] $customers
     */
    public function storeAuth(SessionInterface $session, string $identifier, array $customers): void
    {
        $ids = [];
        $name = '';
        foreach ($customers as $customer) {
            if ($customer->getId() !== null) {
                $ids[] = $customer->getId();
                if ($name === '') {
                    $name = (string) $customer->getName();
                }
            }
        }

        $session->set(CustomerPortalController::SESSION_CUSTOMER_AUTH, [
            'identifier' => $identifier,
            'customer_ids' => array_values(array_unique($ids)),
            'name' => $name,
        ]);
        $session->remove('lq_customer_identifier');
    }
}
