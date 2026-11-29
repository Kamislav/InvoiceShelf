<?php

use App\Mail\SendInvoiceMail;
use App\Mail\TestMail;
use App\Models\Company;
use App\Models\CompanySetting;
use App\Models\Invoice;
use App\Models\User;
use App\Services\CompanyMailConfigService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

/*
 * A company may mail its customers through its own mail configuration: its
 * own transport and sender. The send dialogs then prefill that sender, and it
 * never carries over to another company mailed for in the same process. A
 * company without one keeps the global configuration.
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
        'company_mail_password' => 'company-secret',
        'company_mail_encryption' => 'tls',
        'company_from_name' => 'Acme Billing',
        'company_from_mail' => 'billing@acme.test',
    ], $companyId);
}

test('the owner saves and reads back the company mail configuration', function () {
    postJson('/api/v1/company/mail/company-config', [
        'use_custom_mail_config' => 'YES',
        'mail_driver' => 'smtp',
        'mail_host' => 'smtp.acme.test',
        'mail_port' => 587,
        'mail_username' => 'billing',
        'mail_password' => 'company-secret',
        'mail_encryption' => 'tls',
        'from_name' => 'Acme Billing',
        'from_mail' => 'billing@acme.test',
    ])->assertOk();

    getJson('/api/v1/company/mail/company-config')
        ->assertOk()
        ->assertJson([
            'use_custom_mail_config' => 'YES',
            'mail_driver' => 'smtp',
            'mail_host' => 'smtp.acme.test',
            'mail_username' => 'billing',
            'from_name' => 'Acme Billing',
            'from_mail' => 'billing@acme.test',
        ]);
});

test('a company mail configuration that is turned on must be complete', function () {
    postJson('/api/v1/company/mail/company-config', [
        'use_custom_mail_config' => 'YES',
        'mail_driver' => 'smtp',
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['mail_host', 'mail_port', 'from_name', 'from_mail']);
});

test('a company mail configuration cannot pick a driver the app does not offer', function () {
    postJson('/api/v1/company/mail/company-config', [
        'use_custom_mail_config' => 'YES',
        'mail_driver' => 'log',
        'from_name' => 'Acme Billing',
        'from_mail' => 'billing@acme.test',
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['mail_driver']);
});

test('turning the company mail configuration off keeps the stored transport for later', function () {
    useCompanySender($this->companyId);

    postJson('/api/v1/company/mail/company-config', ['use_custom_mail_config' => 'NO'])->assertOk();

    expect(CompanySetting::getSetting('use_custom_mail_config', $this->companyId))->toBe('NO')
        ->and(CompanySetting::getSetting('company_mail_host', $this->companyId))->toBe('smtp.acme.test');
});

test('a member who is not the owner cannot read or change the company mail configuration', function () {
    useCompanySender($this->companyId);
    $member = User::factory()->create(['role' => 'user']);
    $member->companies()->attach($this->companyId);
    Sanctum::actingAs($member, ['*']);

    getJson('/api/v1/company/mail/company-config')->assertForbidden();
    postJson('/api/v1/company/mail/company-config', ['use_custom_mail_config' => 'NO'])->assertForbidden();
});

test('the company mail settings are kept out of the generic company settings endpoints', function () {
    useCompanySender($this->companyId);

    getJson('/api/v1/bootstrap')
        ->assertOk()
        ->assertJsonMissingPath('current_company_settings.company_mail_password')
        ->assertJsonMissingPath('current_company_settings.company_mail_host');

    getJson('/api/v1/company/settings?'.http_build_query(['settings' => ['company_mail_password', 'currency']]))
        ->assertOk()
        ->assertJsonMissingPath('company_mail_password');

    postJson('/api/v1/company/settings', ['settings' => ['company_mail_host' => 'smtp.evil.test']])->assertOk();

    expect(CompanySetting::getSetting('company_mail_host', $this->companyId))->toBe('smtp.acme.test');
});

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

    expect(config('mail.default'))->toBe('smtp')
        ->and(config('mail.mailers.smtp.host'))->toBe('smtp.acme.test');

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

test('the company test mail goes through the company mail configuration', function () {
    Mail::fake();
    useCompanySender($this->companyId);

    postJson('/api/v1/company/mail/company-test', [
        'to' => 'owner@example.com',
        'subject' => 'Test',
        'message' => 'Hello',
    ])->assertOk();

    expect(config('mail.mailers.smtp.host'))->toBe('smtp.acme.test')
        ->and(config('mail.from.address'))->toBe('billing@acme.test');

    Mail::assertSent(TestMail::class);
});

test('one company\'s transport and sender do not carry over to the next company mailed for', function () {
    config(['mail.default' => 'array', 'mail.mailers.smtp.host' => 'smtp.global.test']);
    useCompanySender($this->companyId);
    $other = Company::factory()->create();
    $service = app(CompanyMailConfigService::class);

    $service->apply($this->companyId);

    expect(config('mail.default'))->toBe('smtp')
        ->and(config('mail.mailers.smtp.host'))->toBe('smtp.acme.test')
        ->and(config('mail.from.address'))->toBe('billing@acme.test')
        ->and($service->sender($other->id))->toBe(['from_name' => 'Global Mailer', 'from_mail' => 'global@example.com']);

    $service->apply($other->id);

    expect(config('mail.default'))->toBe('array')
        ->and(config('mail.mailers.smtp.host'))->toBe('smtp.global.test')
        ->and(config('mail.from.address'))->toBe('global@example.com')
        ->and(config('mail.from.name'))->toBe('Global Mailer');
});
