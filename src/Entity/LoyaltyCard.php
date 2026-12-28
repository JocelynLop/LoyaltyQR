<?php

namespace App\Entity;

use App\Repository\LoyaltyCardRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

/**
 * Entidad que representa la tarjeta digital de sellos de un cliente en un programa concreto.
 *
 * Ciclo de vida de una tarjeta:
 * 1. Nace con `status = 'active'`, `currentStamps = 0`, `redeemedCount = 0` y un `cardToken` único.
 * 2. Cada visita suma sellos (registrando una `StampTransaction` tipo `earn`) y actualiza `lastActivityAt`.
 * 3. Al alcanzar `program.requiredStamps`, pasa a `status = 'reward_ready'` y genera un `rewardToken`
 *    de un solo uso que se incrusta en el QR de la tarjeta (`?r={rewardToken}`).
 * 4. Al canjear el premio, se valida el `rewardToken`, se invalida (`null`), se reinicia
 *    `currentStamps = 0`, se incrementa `redeemedCount`, vuelve a `status = 'active'` y se
 *    registra una transacción tipo `redeem`.
 */
#[ORM\Entity(repositoryClass: LoyaltyCardRepository::class)]
// `idx_card_business_customer` (migración Version20261228034716): conteo de clientes distintos
// del plan, "¿ya es cliente de este negocio?" y agrupar por cliente (índice cubriente). Se
// conserva el índice simple de la FK `business_id` que crea Doctrine: sirve para listar las
// tarjetas del negocio en orden de alta (`ORDER BY id`, la PK va implícita en el índice).
#[ORM\Index(name: 'idx_card_business_customer', columns: ['business_id', 'customer_id'])]
class LoyaltyCard
{
    /** Identificador único autoincremental de la tarjeta. */
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** Negocio emisor de la tarjeta. */
    #[ORM\ManyToOne(inversedBy: 'loyaltyCards')]
    #[ORM\JoinColumn(nullable: false)]
    private ?Business $business = null;

    /** Cliente titular de la tarjeta. */
    #[ORM\ManyToOne(inversedBy: 'loyaltyCards')]
    #[ORM\JoinColumn(nullable: false)]
    private ?Customer $customer = null;

    /** Programa de recompensas al que pertenece la tarjeta. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private ?RewardProgram $program = null;

    /** Número de sellos acumulados en el ciclo actual. */
    #[ORM\Column]
    private ?int $currentStamps = null;

    /** Total histórico de recompensas canjeadas con esta tarjeta. */
    #[ORM\Column]
    private ?int $redeemedCount = null;

    /** Estado actual de la tarjeta: `'active'` o `'reward_ready'`. */
    #[ORM\Column(length: 30)]
    private ?string $status = null;

    /** Token único permanente usado en la URL pública `/tarjeta/{cardToken}` y en el QR del cliente. */
    #[ORM\Column(length: 64, unique: true)]
    private ?string $cardToken = null;

    /**
     * Token efímero de un solo uso generado cuando la tarjeta completa sus sellos.
     * Previene cobros duplicados mediante capturas de pantalla viejas del código QR.
     */
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $rewardToken = null;

    /**
     * Código aleatorio corto (6 dígitos) enviado por WhatsApp al cliente para autorizar
     * el canje del premio. Caduca a los 5 minutos y se limpia inmediatamente al canjear.
     */
    #[ORM\Column(length: 12, nullable: true)]
    private ?string $redeemCode = null;

    /** Fecha y hora de vencimiento del código de canje (5 minutos desde su generación). */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $redeemCodeExpiresAt = null;

    /**
     * Intentos fallidos con el código vigente. Al llegar a
     * `BusinessDashboardController::REDEEM_CODE_MAX_ATTEMPTS` el código se invalida y hay
     * que generar otro (evita adivinar el código de 6 dígitos por fuerza bruta).
     */
    #[ORM\Column(options: ['default' => 0])]
    private int $redeemCodeAttempts = 0;

    /** Fecha y hora de emisión de la tarjeta. */
    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /** Última fecha de actividad registrada (alta, sello o canje); base para detectar inactivos. */
    #[ORM\Column]
    private \DateTimeImmutable $lastActivityAt;

    /** Fecha y hora del último canje de recompensa (nulo si nunca ha canjeado). */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastRedeemedAt = null;

    /** Fecha en que el negocio registró el último envío de recordatorio por WhatsApp. */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastWhatsappSentAt = null;

    /**
     * Historial de movimientos (sellos y canjes) asociados a esta tarjeta.
     *
     * @var Collection<int, StampTransaction>
     */
    #[ORM\OneToMany(targetEntity: StampTransaction::class, mappedBy: 'loyaltyCard', fetch: 'EXTRA_LAZY')]
    private Collection $transactions;

    public function __construct()
    {
        $now = new \DateTimeImmutable();
        $this->transactions = new ArrayCollection();
        $this->currentStamps = 0;
        $this->redeemedCount = 0;
        $this->status = 'active';
        $this->cardToken = bin2hex(random_bytes(16));
        $this->createdAt = $now;
        $this->lastActivityAt = $now;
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

    public function getCustomer(): ?Customer
    {
        return $this->customer;
    }

    public function setCustomer(?Customer $customer): static
    {
        $this->customer = $customer;

        return $this;
    }

    public function getProgram(): ?RewardProgram
    {
        return $this->program;
    }

    public function setProgram(?RewardProgram $program): static
    {
        $this->program = $program;

        return $this;
    }

    public function getCurrentStamps(): ?int
    {
        return $this->currentStamps;
    }

    public function setCurrentStamps(int $currentStamps): static
    {
        $this->currentStamps = $currentStamps;

        return $this;
    }

    public function getRedeemedCount(): ?int
    {
        return $this->redeemedCount;
    }

    public function setRedeemedCount(int $redeemedCount): static
    {
        $this->redeemedCount = $redeemedCount;

        return $this;
    }

    public function getStatus(): ?string
    {
        return $this->status;
    }

    public function setStatus(string $status): static
    {
        $this->status = $status;

        return $this;
    }

    public function getCardToken(): ?string
    {
        return $this->cardToken;
    }

    public function setCardToken(string $cardToken): static
    {
        $this->cardToken = $cardToken;

        return $this;
    }

    public function getRewardToken(): ?string
    {
        return $this->rewardToken;
    }

    public function setRewardToken(?string $rewardToken): static
    {
        $this->rewardToken = $rewardToken;

        return $this;
    }

    public function getRedeemCode(): ?string
    {
        return $this->redeemCode;
    }

    public function setRedeemCode(?string $redeemCode): static
    {
        $this->redeemCode = $redeemCode;

        return $this;
    }

    public function getRedeemCodeExpiresAt(): ?\DateTimeImmutable
    {
        return $this->redeemCodeExpiresAt;
    }

    public function setRedeemCodeExpiresAt(?\DateTimeImmutable $redeemCodeExpiresAt): static
    {
        $this->redeemCodeExpiresAt = $redeemCodeExpiresAt;

        return $this;
    }

    public function hasActiveRedeemCode(?\DateTimeImmutable $now = null): bool
    {
        if ($this->redeemCode === null || $this->redeemCodeExpiresAt === null) {
            return false;
        }

        return $this->redeemCodeExpiresAt > ($now ?? new \DateTimeImmutable());
    }

    public function clearRedeemCode(): static
    {
        $this->redeemCode = null;
        $this->redeemCodeExpiresAt = null;
        $this->redeemCodeAttempts = 0;

        return $this;
    }

    /** Intentos fallidos acumulados con el código de canje vigente. */
    public function getRedeemCodeAttempts(): int
    {
        return $this->redeemCodeAttempts;
    }

    /** Suma un intento fallido y devuelve el total (el controlador invalida el código al llegar al máximo). */
    public function registerFailedRedeemAttempt(): int
    {
        return ++$this->redeemCodeAttempts;
    }

    /** Reinicia el contador de fallos (se llama al generar un código nuevo). */
    public function resetRedeemCodeAttempts(): static
    {
        $this->redeemCodeAttempts = 0;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function setCreatedAt(\DateTimeImmutable $createdAt): static
    {
        $this->createdAt = $createdAt;

        return $this;
    }

    public function getLastActivityAt(): \DateTimeImmutable
    {
        return $this->lastActivityAt;
    }

    public function setLastActivityAt(\DateTimeImmutable $lastActivityAt): static
    {
        $this->lastActivityAt = $lastActivityAt;

        return $this;
    }

    public function getLastRedeemedAt(): ?\DateTimeImmutable
    {
        return $this->lastRedeemedAt;
    }

    public function setLastRedeemedAt(?\DateTimeImmutable $lastRedeemedAt): static
    {
        $this->lastRedeemedAt = $lastRedeemedAt;

        return $this;
    }

    public function getLastWhatsappSentAt(): ?\DateTimeImmutable
    {
        return $this->lastWhatsappSentAt;
    }

    public function setLastWhatsappSentAt(?\DateTimeImmutable $lastWhatsappSentAt): static
    {
        $this->lastWhatsappSentAt = $lastWhatsappSentAt;

        return $this;
    }

    /**
     * @return Collection<int, StampTransaction>
     */
    public function getTransactions(): Collection
    {
        return $this->transactions;
    }

    public function addTransaction(StampTransaction $transaction): static
    {
        if (!$this->transactions->contains($transaction)) {
            $this->transactions->add($transaction);
            $transaction->setLoyaltyCard($this);
        }

        return $this;
    }

    public function removeTransaction(StampTransaction $transaction): static
    {
        if ($this->transactions->removeElement($transaction)) {
            // set the owning side to null (unless already changed)
            if ($transaction->getLoyaltyCard() === $this) {
                $transaction->setLoyaltyCard(null);
            }
        }

        return $this;
    }
}
