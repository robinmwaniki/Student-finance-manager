<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class UserNotificationMail extends Mailable
{
    use Queueable;

    public function __construct(
        public readonly string $notificationType,
        public readonly string $message,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Student Finance Manager notification');
    }

    public function content(): Content
    {
        return new Content(view: 'emails.user-notification');
    }
}
