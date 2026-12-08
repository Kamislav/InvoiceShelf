<?php

use App\Domains\Accounts\Models\CompanySetting;
use App\Domains\Sales\Mail\SendInvoiceMail;
use App\Domains\Sales\Models\Invoice;
use App\Domains\Sales\Models\RecurringInvoice;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;

/*
 * An invoice a recurring schedule mails on its own goes out from the sender of
 * the company it belongs to, not from the global one. A company that mails
 * through its own SMTP account has a server that refuses any other sender.
 */

beforeEach(function () {
    Artisan::call('db:seed', ['--class' => 'DatabaseSeeder', '--force' => true]);
    Artisan::call('db:seed', ['--class' => 'DemoSeeder', '--force' => true]);

    config(['mail.from.address' => 'global@example.com', 'mail.from.name' => 'Global Mailer']);
});

function dueMailingSchedule(): RecurringInvoice
{
    $schedule = RecurringInvoice::factory()->create([
        'status' => RecurringInvoice::ACTIVE,
        'frequency' => '0 0 1 1 *',
        'starts_at' => Carbon::now()->subYears(2)->toDateTimeString(),
        'created_at' => Carbon::now()->subYears(2)->toDateTimeString(),
        'limit_by' => RecurringInvoice::NONE,
        'send_automatically' => true,
        'next_invoice_at' => Carbon::now()->subMinute()->toDateTimeString(),
    ]);

    CompanySetting::setSettings(['invoice_email_attachment' => 'NO'], $schedule->company_id);

    return $schedule;
}

test('a recurring invoice is mailed from the company sender when the company has its own mail configuration', function () {
    Mail::fake();
    $schedule = dueMailingSchedule();
    CompanySetting::setSettings([
        'use_custom_mail_config' => 'YES',
        'company_mail_driver' => 'smtp',
        'company_mail_host' => 'smtp.acme.test',
        'company_mail_port' => '587',
        'company_mail_encryption' => 'tls',
        'company_from_name' => 'Acme Billing',
        'company_from_mail' => 'billing@acme.test',
    ], $schedule->company_id);

    Artisan::call('recurring-invoices:generate');

    expect(Invoice::where('recurring_invoice_id', $schedule->id)->sole()->status)->toBe(Invoice::STATUS_SENT);
    Mail::assertSent(SendInvoiceMail::class, fn (SendInvoiceMail $mail) => $mail->build()->hasFrom('billing@acme.test', 'Acme Billing'));
});

test('a recurring invoice is mailed from the global sender when the company has no mail configuration of its own', function () {
    Mail::fake();
    $schedule = dueMailingSchedule();

    Artisan::call('recurring-invoices:generate');

    expect(Invoice::where('recurring_invoice_id', $schedule->id)->sole()->status)->toBe(Invoice::STATUS_SENT);
    Mail::assertSent(SendInvoiceMail::class, fn (SendInvoiceMail $mail) => $mail->build()->hasFrom('global@example.com', 'Global Mailer'));
});
