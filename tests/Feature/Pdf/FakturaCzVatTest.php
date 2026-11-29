<?php

use App\Domains\Accounts\Models\CompanySetting;
use App\Domains\Accounts\Models\User;
use App\Domains\Contacts\Models\Customer;
use App\Domains\Metadata\Models\CustomField;
use App\Domains\Money\Models\Currency;
use App\Domains\Sales\Application\InvoiceVatSummary;
use App\Domains\Sales\Models\Invoice;
use App\Domains\Sales\Models\InvoiceItem;
use App\Domains\Taxation\Models\Tax;
use App\Domains\Taxation\Models\TaxType;
use App\Platform\Pdf\Rendering\QrCode;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\postJson;

/**
 * faktura-cz for VAT payers: the company setting `invoice_vat_payer` (auto,
 * YES, NO) picks the layout, and auto reads it off the invoice's taxes. A
 * VAT invoice breaks every line and every rate down into base and tax.
 */
beforeEach(function () {
    Artisan::call('db:seed', ['--class' => 'DatabaseSeeder', '--force' => true]);
    Artisan::call('db:seed', ['--class' => 'DemoSeeder', '--force' => true]);

    $this->user = User::find(1);
    $this->company = $this->user->companies()->first();
    $this->withHeaders(['company' => $this->company->id]);
    Sanctum::actingAs($this->user, ['*']);

    $this->czk = Currency::query()->where('code', 'CZK')->value('id');
});

/**
 * An invoice with the given lines, [price, quantity, rate or null] in minor
 * units, taxed per item, or at $invoiceRate on the whole invoice when given.
 */
function vatInvoice($test, array $lines, ?float $invoiceRate = null, int $discount = 0, bool $included = false): Invoice
{
    $perItem = $invoiceRate === null;
    $customer = Customer::factory()->create(['company_id' => $test->company->id, 'currency_id' => $test->czk, 'tax_id' => 'CZ87654321']);
    $invoice = Invoice::factory()->create([
        'company_id' => $test->company->id,
        'customer_id' => $customer->id,
        'currency_id' => $test->czk,
        'template_name' => 'faktura-cz',
        'invoice_number' => 'FV-2026-0042',
        'tax_per_item' => $perItem ? 'YES' : 'NO',
        'tax_included' => $included,
        'discount_per_item' => 'NO',
        'discount_type' => 'fixed',
        'discount' => $discount,
        'discount_val' => $discount,
    ]);

    $type = fn (float $rate) => TaxType::factory()->create(['company_id' => $test->company->id, 'name' => "DPH {$rate} %", 'percent' => $rate]);
    $taxOf = fn (int $amount, float $rate) => (int) round($included ? $amount - $amount * 100 / (100 + $rate) : $amount * $rate / 100);
    $tax = fn (float $rate, int $amount, array $owner) => Tax::factory()->create([
        ...$owner,
        'tax_type_id' => $type($rate)->id,
        'company_id' => $test->company->id,
        'currency_id' => $test->czk,
        'name' => "DPH {$rate} %",
        'percent' => $rate,
        'amount' => $amount,
        'compound_tax' => 0,
    ]);

    $subTotal = 0;
    $taxTotal = 0;

    foreach ($lines as [$price, $quantity, $rate]) {
        $total = $price * $quantity;
        $itemTax = $perItem && $rate !== null ? $taxOf($total, $rate) : 0;
        $item = InvoiceItem::factory()->create([
            'invoice_id' => $invoice->id,
            'company_id' => $test->company->id,
            'price' => $price,
            'quantity' => $quantity,
            'total' => $total,
            'tax' => $itemTax,
            'discount_val' => 0,
            'discount' => 0,
        ]);

        if ($perItem && $rate !== null) {
            $tax($rate, $itemTax, ['invoice_item_id' => $item->id]);
        }

        $subTotal += $total;
        $taxTotal += $itemTax;
    }

    if (! $perItem) {
        $taxTotal = $taxOf($subTotal - $discount, $invoiceRate);
        $tax($invoiceRate, $taxTotal, ['invoice_id' => $invoice->id]);
    }

    $total = $subTotal - $discount + ($included ? 0 : $taxTotal);
    $invoice->update(['sub_total' => $subTotal, 'tax' => $taxTotal, 'total' => $total, 'due_amount' => $total]);

    return $invoice->fresh();
}

function renderVatInvoice(Invoice $invoice): string
{
    request()->query->set('preview', '1');

    return $invoice->getPDFData()->render();
}

test('auto mode prints a VAT invoice only when the invoice carries a tax', function () {
    expect(InvoiceVatSummary::isVatInvoice(vatInvoice($this, [[100000, 1, null]])))->toBeFalse()
        ->and(InvoiceVatSummary::isVatInvoice(vatInvoice($this, [[100000, 1, 21]])))->toBeTrue()
        ->and(InvoiceVatSummary::isVatInvoice(vatInvoice($this, [[100000, 1, null]], 21)))->toBeTrue()
        ->and(InvoiceVatSummary::isVatInvoice(vatInvoice($this, [[100000, 1, 0]])))->toBeTrue();
});

test('the company setting forces either layout', function () {
    $untaxed = vatInvoice($this, [[100000, 1, null]]);
    $taxed = vatInvoice($this, [[100000, 1, 21]]);

    CompanySetting::setSettings([InvoiceVatSummary::SETTING => 'YES'], $this->company->id);
    expect(InvoiceVatSummary::isVatInvoice($untaxed))->toBeTrue();

    CompanySetting::setSettings([InvoiceVatSummary::SETTING => 'NO'], $this->company->id);
    expect(InvoiceVatSummary::isVatInvoice($taxed))->toBeFalse();

    CompanySetting::setSettings([InvoiceVatSummary::SETTING => 'auto'], $this->company->id);
    expect(InvoiceVatSummary::isVatInvoice($taxed))->toBeTrue();
});

test('taxes per item are summed up per rate', function () {
    $summary = InvoiceVatSummary::summarize(vatInvoice($this, [[100000, 2, 21], [50000, 1, 12], [30000, 1, 21]]));

    expect($summary['rates'])->toBe([
        ['rate' => '21', 'base' => 230000, 'vat' => 48300, 'total' => 278300],
        ['rate' => '12', 'base' => 50000, 'vat' => 6000, 'total' => 56000],
    ])
        ->and(array_column($summary['lines'], 'vat'))->toBe([42000, 6000, 6300])
        ->and($summary['base'])->toBe(280000)
        ->and($summary['vat'])->toBe(54300);
});

test('an invoice-level tax is split over the lines and taxes the discounted total', function () {
    $summary = InvoiceVatSummary::summarize(vatInvoice($this, [[33333, 1, null], [33333, 1, null], [33334, 1, null]], 21, 10000));

    expect($summary['rates'])->toBe([['rate' => '21', 'base' => 90000, 'vat' => 18900, 'total' => 108900]])
        ->and(array_sum(array_column($summary['lines'], 'vat')))->toBe(18900)
        ->and($summary['base'])->toBe(90000);
});

test('prices that include the tax are broken down into base and tax', function () {
    $summary = InvoiceVatSummary::summarize(vatInvoice($this, [[121000, 1, 21]], included: true));

    expect($summary['lines'][0])->toMatchArray(['unit_price' => 100000, 'base' => 100000, 'vat' => 21000, 'total' => 121000])
        ->and($summary['base'])->toBe(100000);
});

test('a VAT invoice shows both tax ids, the supply date, the breakdown and pays the total with tax', function () {
    $this->company->update(['vat_id' => 'CZ12345678']);
    CustomField::factory()->create([
        'company_id' => $this->company->id, 'model_type' => 'Invoice', 'type' => 'Input',
        'name' => 'IBAN', 'label' => 'IBAN', 'slug' => 'CUSTOM_INVOICE_IBAN',
        'string_answer' => 'CZ65 0800 0000 1920 0014 5399',
    ]);

    $html = renderVatInvoice(vatInvoice($this, [[100000, 2, 21], [50000, 1, 12]]));
    $spd = 'SPD*1.0*ACC:CZ6508000000192000145399*AM:2980.00*CC:CZK*X-VS:20260042*MSG:FAKTURA FV-2026-0042';

    expect($html)->toContain('Faktura - daňový doklad')
        ->and($html)->toContain('DIČ: CZ12345678')
        ->and($html)->toContain('DIČ: CZ87654321')
        ->and($html)->toContain('Datum zdan. plnění:')
        ->and($html)->toMatch('/Sazba 21 %<\/td>\s*<td class="r">2 000,00<\/td>\s*<td class="r">420,00<\/td>\s*<td class="r">2 420,00</u')
        ->and($html)->toMatch('/Sazba 12 %<\/td>\s*<td class="r">500,00<\/td>\s*<td class="r">60,00<\/td>\s*<td class="r">560,00</u')
        ->and($html)->toMatch('/Celkem bez DPH<\/td><td class="r">2 500,00</u')
        ->and($html)->toMatch('/<td>DPH<\/td><td class="r">480,00</u')
        ->and($html)->toContain('2 980,00')
        ->and($html)->toContain(QrCode::svgDataUri($spd, 232, 'M', 0))
        ->and($html)->not->toContain('Nejsem plátce DPH.');
});

test('the supply date comes from the invoice custom field when it is filled in', function () {
    CustomField::factory()->create([
        'company_id' => $this->company->id, 'model_type' => 'Invoice', 'type' => 'Date',
        'name' => 'DUZP', 'label' => 'DUZP', 'slug' => 'CUSTOM_INVOICE_DUZP',
        'date_answer' => '2026-10-31',
    ]);
    CompanySetting::setSettings(['carbon_date_format' => 'd.m.Y'], $this->company->id);

    expect(renderVatInvoice(vatInvoice($this, [[100000, 1, 21]])))->toMatch('/Datum zdan\. plnění:<\/td><td[^>]*>31\.10\.2026</u');
});

test('a non-payer invoice keeps its layout and says so even when the company has a tax id', function () {
    $this->company->update(['vat_id' => 'CZ12345678']);

    $html = renderVatInvoice(vatInvoice($this, [[100000, 2, null]]));

    expect($html)->toContain('Nejsem plátce DPH.')
        ->and($html)->toContain('<td>Faktura</td>')
        ->and($html)->not->toContain('Rekapitulace DPH')
        ->and($html)->not->toContain('Datum zdan. plnění');
});

test('the setting accepts only auto, YES and NO', function () {
    postJson('/api/v1/company/settings', ['settings' => [InvoiceVatSummary::SETTING => 'YES']])->assertOk();
    expect(InvoiceVatSummary::mode($this->company->id))->toBe(InvoiceVatSummary::YES);

    postJson('/api/v1/company/settings', ['settings' => [InvoiceVatSummary::SETTING => 'maybe']])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('settings.'.InvoiceVatSummary::SETTING);
});
