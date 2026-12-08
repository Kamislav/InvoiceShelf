<?php

use App\Models\Invoice;
use App\Models\RecurringInvoice;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;

/*
 * A schedule is completed by the invoice that reaches its limit, not one run
 * later.
 */

beforeEach(function () {
    Artisan::call('db:seed', ['--class' => 'DatabaseSeeder', '--force' => true]);
    Artisan::call('db:seed', ['--class' => 'DemoSeeder', '--force' => true]);

    Carbon::setTestNow('2026-12-01 10:00:00');
});

afterEach(fn () => Carbon::setTestNow());

function limitedSchedule(array $attributes): RecurringInvoice
{
    return RecurringInvoice::factory()->create(array_merge([
        'status' => RecurringInvoice::ACTIVE,
        'frequency' => '0 0 1 * *',
        'starts_at' => '2026-01-01 00:00:00',
        'created_at' => '2026-01-01 00:00:00',
        'send_automatically' => false,
        'next_invoice_at' => '2026-12-01 00:00:00',
    ], $attributes));
}

test('a schedule limited to one invoice is completed by that invoice', function () {
    $schedule = limitedSchedule(['limit_by' => RecurringInvoice::COUNT, 'limit_count' => 1]);

    Artisan::call('recurring-invoices:generate');

    expect(Invoice::where('recurring_invoice_id', $schedule->id)->count())->toBe(1)
        ->and($schedule->fresh()->status)->toBe(RecurringInvoice::COMPLETED);
});

test('a schedule limited to two invoices stays active after the first', function () {
    $schedule = limitedSchedule(['limit_by' => RecurringInvoice::COUNT, 'limit_count' => 2]);

    Artisan::call('recurring-invoices:generate');
    expect($schedule->fresh()->status)->toBe(RecurringInvoice::ACTIVE);

    Carbon::setTestNow('2027-01-01 10:00:00');
    Artisan::call('recurring-invoices:generate');

    expect(Invoice::where('recurring_invoice_id', $schedule->id)->count())->toBe(2)
        ->and($schedule->fresh()->status)->toBe(RecurringInvoice::COMPLETED);
});

test('a schedule whose end date is the day it just billed is completed by that invoice', function () {
    $schedule = limitedSchedule(['limit_by' => RecurringInvoice::DATE, 'limit_date' => '2026-12-01']);

    Artisan::call('recurring-invoices:generate');

    expect(Invoice::where('recurring_invoice_id', $schedule->id)->count())->toBe(1)
        ->and($schedule->fresh()->status)->toBe(RecurringInvoice::COMPLETED);
});

test('a schedule whose end date is after its next run stays active', function () {
    $schedule = limitedSchedule(['limit_by' => RecurringInvoice::DATE, 'limit_date' => '2027-01-01']);

    Artisan::call('recurring-invoices:generate');

    expect(Invoice::where('recurring_invoice_id', $schedule->id)->count())->toBe(1)
        ->and($schedule->fresh()->status)->toBe(RecurringInvoice::ACTIVE);

    Carbon::setTestNow('2027-01-01 10:00:00');
    Artisan::call('recurring-invoices:generate');

    expect(Invoice::where('recurring_invoice_id', $schedule->id)->count())->toBe(2)
        ->and($schedule->fresh()->status)->toBe(RecurringInvoice::COMPLETED);
});

test('a schedule without a limit stays active', function () {
    $schedule = limitedSchedule(['limit_by' => RecurringInvoice::NONE]);

    Artisan::call('recurring-invoices:generate');

    expect(Invoice::where('recurring_invoice_id', $schedule->id)->count())->toBe(1)
        ->and($schedule->fresh()->status)->toBe(RecurringInvoice::ACTIVE);
});
