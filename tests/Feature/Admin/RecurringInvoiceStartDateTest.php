<?php

use App\Models\CompanySetting;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\RecurringInvoice;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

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

function startDateSchedulePayload(array $overrides = []): array
{
    $payload = RecurringInvoice::factory()->raw(array_merge([
        'status' => RecurringInvoice::ACTIVE,
        'frequency' => '0 0 1 * *',
        'starts_at' => '2026-12-01',
        'limit_by' => RecurringInvoice::NONE,
        'send_automatically' => false,
    ], $overrides));
    $payload['items'] = [InvoiceItem::factory()->raw()];

    return $payload;
}

function invoicesOfSchedule(int $id): int
{
    return Invoice::where('recurring_invoice_id', $id)->count();
}

test('a monthly schedule starting on the 1st first runs on that 1st in the company time zone', function () {
    // Saved on 20 November, as the production schedule was.
    Carbon::setTestNow('2026-11-20 10:00:00');

    $id = postJson('api/v1/recurring-invoices', startDateSchedulePayload())
        ->assertSuccessful()
        ->json('data.id');

    $schedule = RecurringInvoice::find($id);

    // The form's date is stored as midnight UTC, 01:00 in Prague.
    expect(Carbon::parse($schedule->starts_at)->format('Y-m-d H:i:s'))->toBe('2026-12-01 00:00:00')
        // Midnight on 1 December in Prague, not 1 January.
        ->and($schedule->next_invoice_at)->toBe('2026-11-30 23:00:00');
});

test('the frequency preview shows the start day when the frequency runs on it', function () {
    Carbon::setTestNow('2026-11-20 10:00:00');

    $query = http_build_query(['frequency' => '0 0 1 * *', 'starts_at' => '2026-12-01']);

    getJson("api/v1/recurring-invoice-frequency?{$query}")
        ->assertOk()
        ->assertJsonPath('next_invoice_at', '2026-11-30 23:00:00');
});

test('the first invoice is billed on the start day and repeated scheduler runs do not bill it again', function () {
    Carbon::setTestNow('2026-11-20 10:00:00');
    $id = postJson('api/v1/recurring-invoices', startDateSchedulePayload())->json('data.id');

    // Midnight on 1 December in Prague.
    Carbon::setTestNow('2026-11-30 23:00:00');
    Artisan::call('recurring-invoices:generate');

    expect(invoicesOfSchedule($id))->toBe(1)
        ->and(RecurringInvoice::find($id)->next_invoice_at)->toBe('2026-12-31 23:00:00');

    Artisan::call('recurring-invoices:generate');
    Carbon::setTestNow('2026-11-30 23:30:00');
    Artisan::call('recurring-invoices:generate');
    Carbon::setTestNow('2026-12-01 00:00:00');
    Artisan::call('recurring-invoices:generate');
    Carbon::setTestNow('2026-12-15 12:00:00');
    Artisan::call('recurring-invoices:generate');

    expect(invoicesOfSchedule($id))->toBe(1);

    // The next month's run is billed once.
    Carbon::setTestNow('2026-12-31 23:00:00');
    Artisan::call('recurring-invoices:generate');
    Artisan::call('recurring-invoices:generate');

    expect(invoicesOfSchedule($id))->toBe(2);
});

test('a schedule saved earlier the same day as a run later that day keeps that run', function () {
    Carbon::setTestNow('2026-11-20 10:00:00');

    $id = postJson('api/v1/recurring-invoices', startDateSchedulePayload([
        'frequency' => '0 9 * * *',
        'starts_at' => '2026-12-01',
    ]))->json('data.id');

    // 09:00 on 1 December in Prague.
    expect(RecurringInvoice::find($id)->next_invoice_at)->toBe('2026-12-01 08:00:00');
});

test('a start day that is not a run first runs on the next run after it', function () {
    Carbon::setTestNow('2026-11-20 10:00:00');

    $id = postJson('api/v1/recurring-invoices', startDateSchedulePayload(['starts_at' => '2026-12-15']))
        ->json('data.id');

    expect(RecurringInvoice::find($id)->next_invoice_at)->toBe('2026-12-31 23:00:00');
});

test('a start date behind the company, west of UTC, is read as that day there', function () {
    CompanySetting::setSettings(['time_zone' => 'America/New_York'], $this->companyId);
    Carbon::setTestNow('2026-11-20 10:00:00');

    $id = postJson('api/v1/recurring-invoices', startDateSchedulePayload())->json('data.id');

    // Midnight on 1 December in New York (UTC-5).
    expect(RecurringInvoice::find($id)->next_invoice_at)->toBe('2026-12-01 05:00:00');
});

test('a start date in the past still counts from now', function () {
    Carbon::setTestNow('2026-12-08 10:00:00');

    $id = postJson('api/v1/recurring-invoices', startDateSchedulePayload(['starts_at' => '2026-12-01']))
        ->json('data.id');

    $schedule = RecurringInvoice::find($id);

    expect($schedule->next_invoice_at)->toBe('2026-12-31 23:00:00');

    Artisan::call('recurring-invoices:generate');

    expect(invoicesOfSchedule($id))->toBe(0);
});

test('a start-day run from before the schedule was saved is not billed', function () {
    // Saved at 00:30 on 1 December in Prague, after that day's midnight run.
    Carbon::setTestNow('2026-11-30 23:30:00');
    $id = postJson('api/v1/recurring-invoices', startDateSchedulePayload())->json('data.id');

    Carbon::setTestNow('2026-12-01 10:00:00');
    Artisan::call('recurring-invoices:generate');

    expect(invoicesOfSchedule($id))->toBe(0)
        ->and(RecurringInvoice::find($id)->next_invoice_at)->toBe('2026-12-31 23:00:00');
});

test('a schedule whose start day has not begun is not billed by a stale next run', function () {
    Carbon::setTestNow('2026-11-20 10:00:00');
    $schedule = RecurringInvoice::factory()->create([
        'company_id' => $this->companyId,
        'status' => RecurringInvoice::ACTIVE,
        'frequency' => '0 0 1 * *',
        'starts_at' => '2026-12-01 00:00:00',
        'limit_by' => RecurringInvoice::NONE,
        'send_automatically' => false,
        'next_invoice_at' => '2026-11-01 00:00:00',
    ]);

    Artisan::call('recurring-invoices:generate');

    expect(invoicesOfSchedule($schedule->id))->toBe(0)
        ->and($schedule->fresh()->next_invoice_at)->toBe('2026-11-30 23:00:00');
});
