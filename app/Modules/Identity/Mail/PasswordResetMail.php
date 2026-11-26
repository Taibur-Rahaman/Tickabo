<?php

namespace App\Modules\Identity\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Task 21: the password-reset email. Built and sent only by PasswordResetController::forgot(), to the
 * account's own address, from the global MAIL_FROM_ADDRESS. Same conventions as Task 10's TicketsIssuedMail.
 *
 * Deliberately NOT ShouldQueue: the link carries the plain reset token and must not be serialized into a
 * jobs table. When queues arrive (Phase 3), queue a job that creates the token in the worker instead.
 * Carries nothing about the user except what the link needs (token + their own email).
 */
final class PasswordResetMail extends Mailable
{
    public function __construct(
        public readonly string $url,
        public readonly int $expiresInMinutes,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Reset your '.config('app.name', 'Tickabo').' password');
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.password-reset',
            text: 'mail.password-reset-text',
            with: [
                'appName' => (string) config('app.name', 'Tickabo'),
                'url' => $this->url,
                'expiresInMinutes' => $this->expiresInMinutes,
            ],
        );
    }
}
