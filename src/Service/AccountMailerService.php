<?php

namespace App\Service;

use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;

/**
 * Envío de correos de cuenta (restablecimiento/activación de contraseña).
 *
 * Extraído de `PasswordResetController` para que `AdminBusinessController` pueda
 * reutilizar exactamente el mismo correo al generar el enlace de activación de un
 * negocio nuevo (mismo patrón de token de un solo uso, solo cambia quién lo dispara).
 */
class AccountMailerService
{
    public function __construct(
        private readonly MailerInterface $mailer,
    ) {
    }

    public function sendResetLinkEmail(
        ?string $toEmail,
        string $toName,
        string $subject,
        string $resetUrl,
        int $ttlSeconds,
        ?string $extraContext = null,
    ): void {
        if ($toEmail === null || $toEmail === '') {
            return;
        }

        $email = (new TemplatedEmail())
            ->from(new Address('no-reply@loyaltyqr.local', 'Loyalty QR'))
            ->to(new Address($toEmail, $toName))
            ->subject($subject)
            ->htmlTemplate('emails/password_reset.html.twig')
            ->context([
                'resetUrl' => $resetUrl,
                'recipientName' => $toName,
                'businessNames' => $extraContext,
                'ttlMinutes' => (int) ($ttlSeconds / 60),
            ]);

        $this->mailer->send($email);
    }
}
