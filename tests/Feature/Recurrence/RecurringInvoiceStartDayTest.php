<?php

use App\Domains\Accounts\Models\CompanySetting;
use App\Domains\Accounts\Models\User;
use App\Domains\Sales\Models\Invoice;
use App\Domains\Sales\Models\RecurringInvoice;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\artisan;

/**
 * A schedule whose start day is also a day it runs on: a monthly invoice on
 * the 1st that starts on the 1st. The form's start date is a day in the
 * company's calendar, so the first invoice belongs on that day.
 */
beforeEach(function () {
    Artisan::call('db:seed', ['--class' => 'DatabaseSeeder', '--force' => true]);
    Artisan::call('db:seed', ['--class' => 'DemoSeeder', '--force' => true]);

    $user = User::find(1);
    $this->companyId = $user->companies()->first()->id;
    $this->withHeaders(['company' => $this->companyId]);
    Sanctum::actingAs($user, ['*']);

    config(['app.timezone' => 'UTC']);
    CompanySetting::setSettings(['time_zone' => 'Europe/Prague'], $this->companyId);
});

afterEach(fn () => Carbon::setTestNow());

function startDayPayload(array $overrides = []): array
{
    $template = RecurringInvoice::factory()->make();

    return [
        ...$template->only(['customer_id', 'discount_type', 'discount', 'discount_val', 'template_name', 'exchange_rate', 'currency_id']),
        'starts_at' => '2026-12-01',
        'frequency' => '0 0 1 * *',
        'limit_by' => 'NONE',
        'status' => 'ACTIVE',
        'send_automatically' => false,
        'items' => [['name' => 'Retainer', 'quantity' => 1, 'price' => 1000, 'discount_type' => 'fixed', 'discount' => 0, 'discount_val' => 0, 'tax' => 0, 'total' => 1000]],
        'taxes' => [],
        'sub_total' => 1000,
        'total' => 1000,
        'tax' => 0,
        ...$overrides,
    ];
}

function startDayInvoices(int $scheduleId): int
{
    return Invoice::query()->where('recurring_invoice_id', $scheduleId)->count();
}

test('a monthly schedule starting on the 1st first runs on that 1st where the company is', function () {
    Carbon::setTestNow('2026-11-20 10:00:00');

    $id = $this->postJson('/api/v1/recurring-invoices', startDayPayload())
        ->assertSuccessful()
        ->json('data.id');

    // Midnight on 1 December in Prague, not 1 January.
    expect(RecurringInvoice::find($id)->next_invoice_at)->toBe('2026-11-30 23:00:00');
});

test('the frequency preview shows the start day when the frequency runs on it', function () {
    Carbon::setTestNow('2026-11-20 10:00:00');

    $this->getJson('/api/v1/recurring-invoice-frequency?frequency=0 0 1 * *&starts_at=2026-12-01')
        ->assertOk()
        ->assertJsonPath('next_invoice_at', '2026-11-30 23:00:00');
});

test('the first invoice is made on the start day and repeated runs do not make it again', function () {
    Carbon::setTestNow('2026-11-20 10:00:00');
    $id = $this->postJson('/api/v1/recurring-invoices', startDayPayload())->json('data.id');

    Carbon::setTestNow('2026-11-30 23:00:00');
    artisan('recurring-invoices:generate')->assertSuccessful();

    $invoice = Invoice::query()->where('recurring_invoice_id', $id)->sole();

    expect($invoice->invoice_date)->toBe('2026-12-01')
        ->and(RecurringInvoice::find($id)->next_invoice_at)->toBe('2026-12-31 23:00:00');

    foreach (['2026-11-30 23:00:00', '2026-11-30 23:30:00', '2026-12-01 00:00:00', '2026-12-15 12:00:00'] as $moment) {
        Carbon::setTestNow($moment);
        artisan('recurring-invoices:generate')->assertSuccessful();
    }

    expect(startDayInvoices($id))->toBe(1);

    Carbon::setTestNow('2026-12-31 23:00:00');
    artisan('recurring-invoices:generate')->assertSuccessful();
    artisan('recurring-invoices:generate')->assertSuccessful();

    expect(startDayInvoices($id))->toBe(2);
});

test('a start day that is not a run first runs on the next run after it', function () {
    Carbon::setTestNow('2026-11-20 10:00:00');

    $id = $this->postJson('/api/v1/recurring-invoices', startDayPayload(['starts_at' => '2026-12-15']))
        ->json('data.id');

    expect(RecurringInvoice::find($id)->next_invoice_at)->toBe('2026-12-31 23:00:00');
});

test('a start date is read as that day in a company west of UTC', function () {
    CompanySetting::setSettings(['time_zone' => 'America/New_York'], $this->companyId);
    Carbon::setTestNow('2026-11-20 10:00:00');

    $id = $this->postJson('/api/v1/recurring-invoices', startDayPayload())->json('data.id');

    expect(RecurringInvoice::find($id)->next_invoice_at)->toBe('2026-12-01 05:00:00');
});

test('a start day that has already begun counts from now', function () {
    Carbon::setTestNow('2026-12-08 10:00:00');

    $id = $this->postJson('/api/v1/recurring-invoices', startDayPayload())->json('data.id');

    expect(RecurringInvoice::find($id)->next_invoice_at)->toBe('2026-12-31 23:00:00');

    artisan('recurring-invoices:generate')->assertSuccessful();

    expect(startDayInvoices($id))->toBe(0);
});

test('editing the frequency of a schedule that has not started keeps its first run on the start day', function () {
    Carbon::setTestNow('2026-11-20 10:00:00');
    $id = $this->postJson('/api/v1/recurring-invoices', startDayPayload(['frequency' => '0 0 15 * *']))->json('data.id');

    $this->putJson('/api/v1/recurring-invoices/'.$id, startDayPayload())->assertSuccessful();

    expect(RecurringInvoice::find($id)->next_invoice_at)->toBe('2026-11-30 23:00:00');
});
