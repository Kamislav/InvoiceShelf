<?php

use App\Domains\Accounts\Models\Company;
use App\Domains\Accounts\Models\CompanySetting;
use App\Domains\Accounts\Models\User;
use App\Domains\Sales\Application\Composition\InvoiceMailDefaults;
use App\Domains\Sales\Mail\SendInvoiceMail;
use App\Domains\Sales\Models\Invoice;
use App\Platform\Mail\Application\MailConfigurationService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

/*
 * A company that sends through its own mail configuration sends as its own
 * sender: the send dialogs prefill it, and it never carries over to another
 * company mailed for in the same process. A company without one keeps the
 * global sender.
 */

beforeEach(function () {
    Artisan::call('db:seed', ['--class' => 'DatabaseSeeder', '--force' => true]);
    Artisan::call('db:seed', ['--class' => 'DemoSeeder', '--force' => true]);

    $this->user = User::find(1);
    $this->companyId = $this->user->companies()->first()->id;
    $this->withHeaders(['company' => $this->companyId]);
    Sanctum::actingAs($this->user, ['*']);

    config(['mail.from.address' => 'global@example.com', 'mail.from.name' => 'Global Mailer']);
});

function useCompanySender(int|string $companyId): void
{
    CompanySetting::setSettings([
        'use_custom_mail_config' => 'YES',
        'company_mail_driver' => 'smtp',
        'company_mail_host' => 'smtp.acme.test',
        'company_mail_port' => '587',
        'company_mail_encryption' => 'tls',
        'company_from_name' => 'Acme Billing',
        'company_from_mail' => 'billing@acme.test',
    ], $companyId);
}

test('the send dialog prefills the company sender when the company has its own mail configuration', function () {
    useCompanySender($this->companyId);

    getJson('/api/v1/company/mail/config')
        ->assertOk()
        ->assertExactJson(['from_name' => 'Acme Billing', 'from_mail' => 'billing@acme.test']);
});

test('the send dialog prefills the global sender when the company has none', function () {
    getJson('/api/v1/company/mail/config')
        ->assertOk()
        ->assertExactJson(['from_name' => 'Global Mailer', 'from_mail' => 'global@example.com']);
});

test('a company that turned its own mail configuration off falls back to the global sender', function () {
    useCompanySender($this->companyId);
    CompanySetting::setSettings(['use_custom_mail_config' => 'NO'], $this->companyId);

    getJson('/api/v1/company/mail/config')
        ->assertOk()
        ->assertJson(['from_mail' => 'global@example.com']);
});

test('the assistant tools prefill the company sender too', function () {
    useCompanySender($this->companyId);
    $invoice = Invoice::factory()->create(['company_id' => $this->companyId]);

    expect(app(InvoiceMailDefaults::class)->for($invoice, 'en')['from'])->toBe('billing@acme.test');
});

test('an invoice sent with the prefilled sender goes out from the company sender', function () {
    Mail::fake();
    useCompanySender($this->companyId);
    $invoice = Invoice::factory()->create(['company_id' => $this->companyId]);

    postJson("api/v1/invoices/{$invoice->id}/send", [
        'from' => getJson('/api/v1/company/mail/config')->json('from_mail'),
        'to' => 'client@example.com',
        'subject' => 'Invoice',
        'body' => 'Attached.',
    ])->assertOk();

    Mail::assertSent(SendInvoiceMail::class, fn (SendInvoiceMail $mail) => $mail->build()->hasFrom('billing@acme.test', 'Acme Billing'));
});

test('an invoice from a company without its own configuration goes out from the global sender', function () {
    Mail::fake();
    $invoice = Invoice::factory()->create(['company_id' => $this->companyId]);

    postJson("api/v1/invoices/{$invoice->id}/send", [
        'from' => getJson('/api/v1/company/mail/config')->json('from_mail'),
        'to' => 'client@example.com',
        'subject' => 'Invoice',
        'body' => 'Attached.',
    ])->assertOk();

    Mail::assertSent(SendInvoiceMail::class, fn (SendInvoiceMail $mail) => $mail->build()->hasFrom('global@example.com', 'Global Mailer'));
});

test('one company\'s transport and sender do not carry over to the next company mailed for', function () {
    config(['mail.default' => 'array', 'mail.mailers.smtp.host' => 'smtp.global.test']);
    useCompanySender($this->companyId);
    $other = Company::factory()->create();
    $service = app(MailConfigurationService::class);

    $service->applyCompanyConfig($this->companyId);

    expect(config('mail.default'))->toBe('smtp')
        ->and(config('mail.mailers.smtp.host'))->toBe('smtp.acme.test')
        ->and(config('mail.from.address'))->toBe('billing@acme.test');

    $service->applyCompanyConfig($other->id);

    expect(config('mail.default'))->toBe('array')
        ->and(config('mail.mailers.smtp.host'))->toBe('smtp.global.test')
        ->and(config('mail.from.address'))->toBe('global@example.com')
        ->and(config('mail.from.name'))->toBe('Global Mailer')
        ->and(config('mail.company_transport'))->toBeFalse();
});
