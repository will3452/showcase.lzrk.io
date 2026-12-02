<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class ContactMessage extends Mailable
{
    public function __construct(
        public readonly string $visitorName,
        public readonly string $visitorEmail,
        public readonly string $visitorMessage,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            replyTo: [new Address($this->visitorEmail)],
            subject: 'New showcase contact message',
        );
    }

    public function content(): Content
    {
        return new Content(view: 'mail.contact');
    }
}
