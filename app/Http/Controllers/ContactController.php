<?php

namespace App\Http\Controllers;

use App\Mail\ContactMessage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class ContactController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        $message = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'string', 'email', 'max:254'],
            'message' => ['required', 'string', 'max:4000'],
        ]);

        $contact = redirect()->to(route('showcase.home').'#contact', 303);
        $recipient = config('showcase.contact_recipient');
        $isProductionPreviewTransport = app()->isProduction() && in_array(config('mail.default'), ['array', 'log'], true);

        if ($isProductionPreviewTransport || ! is_string($recipient) || ! filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            Log::error('Showcase contact mail is not configured for delivery.');

            return $contact->withInput()->withErrors([
                'contact' => 'Your message could not be sent right now. Please try again later.',
            ]);
        }

        try {
            Mail::to($recipient)->send(new ContactMessage($message['name'], $message['email'], $message['message']));
        } catch (TransportExceptionInterface $exception) {
            Log::error('Showcase contact message failed to send.', ['error_type' => $exception::class]);

            return $contact->withInput()->withErrors([
                'contact' => 'Your message could not be sent right now. Please try again later.',
            ]);
        }

        return $contact->with('contact_status', 'Thanks for reaching out. Your message was sent.');
    }
}
