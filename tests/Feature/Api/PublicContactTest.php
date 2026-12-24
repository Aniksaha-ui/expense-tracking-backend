<?php

namespace Tests\Feature\Api;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Tests\TestCase;

#[RequiresPhpExtension('pdo_sqlite')]
class PublicContactTest extends TestCase
{
    use RefreshDatabase;

    private array $form = ['name' => 'Visitor', 'email' => 'visitor@example.com', 'subject' => 'Access request: Free', 'message' => 'Please give me access.'];

    public function test_a_message_is_saved_and_emailed_to_the_owner(): void
    {
        config(['menu.manager_email' => 'owner@example.com', 'mail.from.address' => 'app@example.com']);
        $this->postJson('/api/public/contact', $this->form)->assertCreated();

        $this->assertDatabaseHas('portfolio_contact_messages', ['email' => 'visitor@example.com']);
        $sent = Mail::getSymfonyTransport()->messages()->sole()->getOriginalMessage();
        $this->assertSame('owner@example.com', $sent->getTo()[0]->getAddress());
        $this->assertSame('visitor@example.com', $sent->getReplyTo()[0]->getAddress());
        $this->assertSame('Website message: Access request: Free', $sent->getSubject());
    }

    public function test_a_mail_failure_keeps_the_message_and_spam_sends_nothing(): void
    {
        Mail::shouldReceive('raw')->once()->andThrow(new \RuntimeException('smtp down'));
        $this->postJson('/api/public/contact', $this->form)->assertCreated();
        $this->postJson('/api/public/contact', [...$this->form, 'website' => 'spam'])->assertCreated();
        $this->assertDatabaseCount('portfolio_contact_messages', 1);
    }
}
