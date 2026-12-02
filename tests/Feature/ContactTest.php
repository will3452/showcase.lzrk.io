<?php

namespace Tests\Feature;

use App\Mail\ContactMessage;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

class ContactTest extends TestCase
{
    public function test_contact_sends_to_the_configured_recipient_with_the_visitor_as_reply_to(): void
    {
        config(['showcase.contact_recipient' => 'owner@example.test']);
        Mail::fake();

        $this->post(route('contact.send'), [
            'name' => 'Sam Visitor',
            'email' => 'visitor@example.test',
            'message' => 'I would like to discuss a project.',
            'recipient' => 'someone-else@example.test',
        ])->assertStatus(303)
            ->assertRedirect(route('showcase.home').'#contact')
            ->assertSessionHas('contact_status');

        Mail::assertSent(ContactMessage::class, function (ContactMessage $mail): bool {
            return $mail->hasTo('owner@example.test')
                && ! $mail->hasTo('someone-else@example.test')
                && $mail->hasReplyTo('visitor@example.test')
                && $mail->visitorMessage === 'I would like to discuss a project.';
        });
    }

    public function test_contact_rejects_an_invalid_submission_before_sending(): void
    {
        Mail::fake();

        $this->from(route('showcase.home'))
            ->post(route('contact.send'), ['email' => 'invalid'])
            ->assertRedirect(route('showcase.home'))
            ->assertSessionHasErrors(['name', 'email', 'message']);

        Mail::assertNothingSent();
    }

    public function test_contact_preserves_form_input_when_mail_transport_fails(): void
    {
        config(['showcase.contact_recipient' => 'owner@example.test']);
        Mail::shouldReceive('to')->with('owner@example.test')->andReturnSelf();
        Mail::shouldReceive('send')->with(ContactMessage::class)->andThrow(new TransportException('SMTP detail'));

        $this->post(route('contact.send'), [
            'name' => 'Sam Visitor',
            'email' => 'visitor@example.test',
            'message' => 'Following up on your showcase.',
        ])->assertRedirect(route('showcase.home').'#contact')
            ->assertSessionHasErrors('contact')
            ->assertSessionHasInput('message', 'Following up on your showcase.')
            ->assertSessionMissing('contact_status');
    }
}
