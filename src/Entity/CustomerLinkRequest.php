<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use App\Repository\CustomerLinkRequestRepository;

/**
 * Vinculación en mostrador: para un cliente que solo dejó WhatsApp (sin correo) y cambia de
 * dispositivo, un empleado del negocio lo identifica en persona y genera aquí un código corto
 * de un solo uso. El cliente lo escribe (o escanea, si se muestra como QR) en SU nuevo
 * dispositivo, que de inmediato recibe su `CustomerDevice` — sin enviar nada por WhatsApp ni
 * depender de ninguna API externa de mensajería.
 *
 * El código vive en texto plano a propósito: su seguridad no viene de ser secreto sino de que
 * (a) caduca en minutos, (b) es de un solo uso, y (c) solo existe tras una confirmación humana
 * presencial del propio negocio — no se puede solicitar a distancia.
 */
#[ORM\Entity(repositoryClass: CustomerLinkRequestRepository::class)]
class CustomerLinkRequest
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?Customer $customer = null;

    /** Negocio cuyo empleado confirmó la identidad del cliente en mostrador. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?Business $confirmedByBusiness = null;

    /** Código corto (6 dígitos) que el cliente teclea en su nuevo dispositivo. */
    #[ORM\Column(length: 10, unique: true)]
    private ?string $code = null;

    #[ORM\Column]
    private ?\DateTimeImmutable $createdAt = null;

    #[ORM\Column]
    private ?\DateTimeImmutable $expiresAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $usedAt = null;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCustomer(): ?Customer
    {
        return $this->customer;
    }

    public function setCustomer(?Customer $customer): static
    {
        $this->customer = $customer;

        return $this;
    }

    public function getConfirmedByBusiness(): ?Business
    {
        return $this->confirmedByBusiness;
    }

    public function setConfirmedByBusiness(?Business $business): static
    {
        $this->confirmedByBusiness = $business;

        return $this;
    }

    public function getCode(): ?string
    {
        return $this->code;
    }

    public function setCode(string $code): static
    {
        $this->code = $code;

        return $this;
    }

    public function getExpiresAt(): ?\DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function setExpiresAt(\DateTimeImmutable $expiresAt): static
    {
        $this->expiresAt = $expiresAt;

        return $this;
    }

    public function getUsedAt(): ?\DateTimeImmutable
    {
        return $this->usedAt;
    }

    public function markUsed(): static
    {
        $this->usedAt = new \DateTimeImmutable();

        return $this;
    }

    public function isValid(): bool
    {
        return $this->usedAt === null && $this->expiresAt > new \DateTimeImmutable();
    }
}
