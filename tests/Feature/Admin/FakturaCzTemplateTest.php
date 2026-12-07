<?php

use App\Http\Resources\CompanyResource;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\CustomField;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\User;
use App\Space\PdfTemplateUtils;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\postJson;

/**
 * The faktura-cz invoice template and the company stamp it prints in its
 * signature box. The stamp is its own company image, uploaded next to the logo;
 * the template used to borrow the signing user's avatar for it.
 */
beforeEach(function () {
    Storage::fake('public');

    Artisan::call('db:seed', ['--class' => 'DatabaseSeeder', '--force' => true]);
    Artisan::call('db:seed', ['--class' => 'DemoSeeder', '--force' => true]);

    $this->user = User::find(1);
    $this->company = $this->user->companies()->first();
    $this->withHeaders(['company' => $this->company->id]);
    Sanctum::actingAs($this->user, ['*']);
});

/**
 * A PNG data URI of a single flat colour, so two images can be told apart in
 * the rendered markup.
 */
function solidPngDataUri(int $red, int $green, int $blue): string
{
    $image = imagecreatetruecolor(4, 4);
    imagefill($image, 0, 0, imagecolorallocate($image, $red, $green, $blue));
    ob_start();
    imagepng($image);

    return 'data:image/png;base64,'.base64_encode(ob_get_clean());
}

function uploadStamp(string $dataUri, string $name = 'stamp.png')
{
    return postJson('/api/v1/company/upload-stamp', [
        'company_stamp' => json_encode(['name' => $name, 'data' => $dataUri]),
    ]);
}

function renderFakturaCz($test, array $attributes = [], array $customerAttributes = []): string
{
    $customer = Customer::factory()->create(['company_id' => $test->company->id, ...$customerAttributes]);
    $invoice = Invoice::factory()->create([
        'company_id' => $test->company->id,
        'customer_id' => $customer->id,
        'template_name' => 'faktura-cz',
        ...$attributes,
    ]);
    InvoiceItem::factory()->create(['invoice_id' => $invoice->id, 'company_id' => $test->company->id]);

    request()->query->set('preview', '1');

    return $invoice->fresh()->getPDFData()->render();
}

test('faktura-cz is offered in the invoice template picker', function () {
    $names = array_column(PdfTemplateUtils::getFormattedTemplates('invoice', ''), 'name');

    expect($names)->toContain('faktura-cz');
});

test('a stamp can be uploaded, is published with the company and can be removed', function () {
    uploadStamp(solidPngDataUri(200, 0, 0))->assertOk();

    $company = $this->company->fresh();

    expect($company->getFirstMedia('stamp'))->not->toBeNull()
        ->and($company->getFirstMedia('logo'))->toBeNull()
        ->and((new CompanyResource($company))->resolve()['stamp'])->toBe($company->getFirstMedia('stamp')->getFullUrl());

    postJson('/api/v1/company/upload-stamp', ['is_company_stamp_removed' => true])->assertOk();

    expect($this->company->fresh()->getFirstMedia('stamp'))->toBeNull();
});

test('a stamp has to be a png or jpeg image', function () {
    $gif = 'data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';

    uploadStamp($gif, 'stamp.gif')->assertUnprocessable()->assertJsonValidationErrors('company_stamp');
});

test('a stamp sent under a name a browser would run as a page is refused', function (string $name) {
    // GHSA-fh4r: a valid PNG named like a page must never land on the public disk under that name.
    uploadStamp(solidPngDataUri(0, 0, 0), $name)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('company_stamp');

    expect($this->company->fresh()->getFirstMedia('stamp'))->toBeNull();
})->with(['stamp.html', 'stamp.svg', 'stamp.png.php']);

test('the template prints the company stamp and not the user avatar', function () {
    $stamp = solidPngDataUri(200, 0, 0);
    $avatar = solidPngDataUri(0, 0, 200);

    // The old wiring: a signature uploaded as the profile picture.
    $this->user->addMediaFromBase64($avatar)->usingFileName('podpis.png')->toMediaCollection('admin_avatar');
    uploadStamp($stamp)->assertOk();

    $html = renderFakturaCz($this);

    expect($html)->toContain('alt="Podpis"')
        ->and($html)->toContain(Str::after($stamp, 'base64,'))
        ->and($html)->not->toContain(Str::after($avatar, 'base64,'));
});

test('without a stamp the signature box stays empty even when the avatar looks like a signature', function () {
    $this->user->addMediaFromBase64(solidPngDataUri(0, 0, 200))->usingFileName('podpis.png')->toMediaCollection('admin_avatar');

    expect(renderFakturaCz($this))->toContain('Razítko a podpis')
        ->and(renderFakturaCz($this))->not->toContain('alt="Podpis"');
});

test('the QR Platba code is drawn by the built-in generator when the invoice has an IBAN', function () {
    CustomField::factory()->create([
        'company_id' => $this->company->id,
        'model_type' => 'Invoice',
        'type' => 'Input',
        'name' => 'IBAN',
        'label' => 'IBAN',
        'slug' => 'CUSTOM_INVOICE_IBAN',
        'string_answer' => 'CZ65 0800 0000 1920 0014 5399',
    ]);

    $czk = Currency::query()->where('code', 'CZK')->value('id');

    $html = renderFakturaCz($this, ['currency_id' => $czk, 'due_amount' => 150000], ['currency_id' => $czk]);

    expect($html)->toContain('alt="QR Platba"')
        ->and($html)->toContain('src="data:image/svg+xml;base64,');
});
