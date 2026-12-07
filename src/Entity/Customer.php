<?php

namespace App\Entity;

use App\Repository\CustomerRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;

/**
 * Entidad que representa a un cliente registrado dentro de un negocio específico.
 *
 * Diseño multi-negocio: cada registro `Customer` pertenece estrictamente a un único
 * `Business`. Si la misma persona se registra en dos negocios distintos, existen dos
 * filas independientes de `Customer` (aislando datos entre comercios). Al iniciar sesión
 * en el portal global (`/mi-tarjeta`), el sistema agrupa todas las cuentas del cliente
 * que compartan correo/teléfono y la misma contraseña verificada.
 *
 * Implementa `PasswordAuthenticatedUserInterface` para aprovechar el hasher oficial
 * de Symfony sin requerir un firewall separado para clientes.
 */
#[ORM\Entity(repositoryClass: CustomerRepository::class)]
class Customer implements PasswordAuthenticatedUserInterface
{
    /** Identificador único autoincremental del cliente. */
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** Negocio propietario de este registro de cliente (obligatorio para aislamiento). */
    #[ORM\ManyToOne(inversedBy: 'customers')]
    #[ORM\JoinColumn(nullable: false)]
    private ?Business $business = null;

    /** Nombre completo del cliente. */
    #[ORM\Column(length: 255)]
    private ?string $name = null;

    /** Teléfono del cliente (usado para acceso, búsqueda y recordatorios de WhatsApp). */
    #[ORM\Column(length: 30)]
    private ?string $phone = null;

    /** Correo electrónico del cliente (almacenado en minúsculas en el alta). */
    #[ORM\Column(length: 255)]
    private ?string $email = null;

    /**
     * Hash de contraseña del cliente.
     * Puede ser `null` únicamente en cuentas antiguas (legacy) previas a la migración
     * `Version20261204151000`, las cuales se actualizan al registrarse de nuevo en el QR.
     */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $password = null;

    /** Token aleatorio hexadecimal único (32 caracteres) asignado automáticamente al cliente. */
    #[ORM\Column(length: 64, unique: true)]
    private ?string $qrToken = null;

    /** Hash SHA-256 del token de restablecimiento de contraseña vigente (null si no hay solicitud activa). */
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $resetTokenHash = null;

    /** Fecha de expiración del token de restablecimiento vigente. */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $resetTokenExpiresAt = null;

    /**
     * Tarjetas de lealtad asociadas a este cliente dentro del negocio.
     *
     * @var Collection<int, LoyaltyCard>
     */
    #[ORM\OneToMany(targetEntity: LoyaltyCard::class, mappedBy: 'customer')]
    private Collection $loyaltyCards;

    public function __construct()
    {
        // Genera un identificador criptográficamente seguro de 128 bits en hexadecimal.
        $this->qrToken = bin2hex(random_bytes(16));
        $this->loyaltyCards = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getBusiness(): ?Business
    {
        return $this->business;
    }

    public function setBusiness(?Business $business): static
    {
        $this->business = $business;

        return $this;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function getPhone(): ?string
    {
        return $this->phone;
    }

    public function setPhone(string $phone): static
    {
        $this->phone = $phone;

        return $this;
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function setEmail(string $email): static
    {
        $this->email = $email;

        return $this;
    }

    public function getPassword(): ?string
    {
        return $this->password;
    }

    public function setPassword(?string $password): static
    {
        $this->password = $password;

        return $this;
    }

    public function getQrToken(): ?string
    {
        return $this->qrToken;
    }

    public function setQrToken(string $qrToken): static
    {
        $this->qrToken = $qrToken;

        return $this;
    }

    public function getResetTokenHash(): ?string
    {
        return $this->resetTokenHash;
    }

    public function getResetTokenExpiresAt(): ?\DateTimeImmutable
    {
        return $this->resetTokenExpiresAt;
    }

    public function setResetToken(?string $hash, ?\DateTimeImmutable $expiresAt): static
    {
        $this->resetTokenHash = $hash;
        $this->resetTokenExpiresAt = $expiresAt;

        return $this;
    }

    /**
     * @return Collection<int, LoyaltyCard>
     */
    public function getLoyaltyCards(): Collection
    {
        return $this->loyaltyCards;
    }

    public function addLoyaltyCard(LoyaltyCard $loyaltyCard): static
    {
        if (!$this->loyaltyCards->contains($loyaltyCard)) {
            $this->loyaltyCards->add($loyaltyCard);
            $loyaltyCard->setCustomer($this);
        }

        return $this;
    }

    public function removeLoyaltyCard(LoyaltyCard $loyaltyCard): static
    {
        if ($this->loyaltyCards->removeElement($loyaltyCard)) {
            if ($loyaltyCard->getCustomer() === $this) {
                $loyaltyCard->setCustomer(null);
            }
        }

        return $this;
    }
}
