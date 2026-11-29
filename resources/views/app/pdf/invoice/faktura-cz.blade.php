{{--
    Šablona "faktura-cz": česká faktura pro neplátce i plátce DPH (vzhled podle faktur z ABRA FlexiBee).

    Neplátce / plátce DPH: Nastavení → Přizpůsobení → Faktury → Plátce DPH. Automaticky (výchozí) se faktura
    vytiskne jako daňový doklad, když nese nějakou daň (daně položek, nebo daně faktury, podle nastavení
    „daň za položku“); jinak jako faktura neplátce. Daňový doklad (§ 29 zákona o DPH) má DIČ obou stran,
    DUZP, u položek cenu za MJ bez DPH, sazbu, základ a daň a rekapitulaci DPH podle sazeb.

    Data:
    - Dodavatel: název, IČ (tax_id), DIČ (vat_id), adresa, telefon a web z Nastavení → Firma.
    - Logo a razítko s podpisem: Nastavení → Firma → Logo / Razítko a podpis.
    - Platební a dodací údaje: vlastní pole faktury (Invoice) se slugy níže. Prázdné pole na faktuře
      bere výchozí hodnotu pole, takže účet a banku stačí nastavit jednou pro každou firmu.
        CUSTOM_INVOICE_BANKA, CUSTOM_INVOICE_BANKOVNI_UCET, CUSTOM_INVOICE_IBAN, CUSTOM_INVOICE_BIC,
        CUSTOM_INVOICE_VARIABILNI_SYMBOL (prázdné = číslice z čísla faktury),
        CUSTOM_INVOICE_KONSTANTNI_SYMBOL, CUSTOM_INVOICE_SPECIFICKY_SYMBOL,
        CUSTOM_INVOICE_FORMA_UHRADY, CUSTOM_INVOICE_ZPUSOB_DOPRAVY, CUSTOM_INVOICE_CISLO_SMLOUVY,
        CUSTOM_INVOICE_ZAKAZKA, CUSTOM_INVOICE_MISTO_URCENI,
        CUSTOM_INVOICE_DUZP (datum uskutečnění zdanitelného plnění, typ Datum; prázdné = datum vystavení)
    - IČ odběratele: vlastní pole zákazníka CUSTOM_CUSTOMER_IC (jinak se odvodí z DIČ CZxxxxxxxx).
    - QR Platba se vytiskne, když je vyplněný IBAN, měna je CZK nebo EUR a zbývá něco uhradit.
--}}
@php
    $company   = $invoice->company;
    $cAddr     = $company?->address;
    $customer  = $invoice->customer;
    $bAddr     = $customer?->billingAddress;
    $sAddr     = $customer?->shippingAddress;
    $currency  = $customer?->currency;
    $prec      = $currency->precision ?? 2;
    $decSep    = $currency->decimal_separator ?? ',';
    $thSep     = $currency->thousand_separator ?? ' ';
    $curSym    = $currency->symbol ?? 'Kč';

    $money = function ($minor) use ($prec, $decSep, $thSep) {
        return number_format(((float) $minor) / 100, $prec, $decSep, $thSep);
    };
    $qty = fn ($q) => number_format((float) $q, 2, $decSep, $thSep);

    // Hodnota vlastního pole faktury; když na faktuře chybí, vezme se výchozí hodnota pole.
    // Výchozí hodnota se bere jen z polí firmy, které faktura patří (každá firma má vlastní sadu polí).
    $cf = function ($model, $slug) use ($invoice) {
        try {
            $v = $model?->getCustomFieldValueBySlug($slug);
            if ($v !== null && $v !== '') return trim((string) $v);
            $f = \App\Domains\Metadata\Models\CustomField::where('company_id', $invoice->company_id)->where('slug', $slug)->first();
            return $f ? trim((string) ($f->defaultAnswer ?? '')) : '';
        } catch (\Throwable $e) { return ''; }
    };
    $inv = fn ($slug) => $cf($invoice, $slug);

    $zip = function ($z) {
        $z = trim((string) $z);
        return preg_match('/^\d{5}$/', $z) ? substr($z, 0, 3).' '.substr($z, 3) : $z;
    };
    $country = function ($a) {
        if (! $a || ! $a->country) return '';
        return $a->country->code === 'CZ' ? 'Česká republika' : $a->country->name;
    };
    // Řádky adresy: ulice 1, ulice 2, PSČ + město, stát. Stát vepsaný do kraje se přeskakuje.
    $addrLines = function ($a) use ($zip, $country) {
        if (! $a) return [];
        $l = [];
        if ($a->address_street_1) $l[] = $a->address_street_1;
        if ($a->address_street_2) $l[] = $a->address_street_2;
        $city = trim($zip($a->zip).'  '.$a->city);
        if ($a->state && ! preg_match('/^(česk|czech)/iu', $a->state)) $city .= ', '.$a->state;
        if (trim($city) !== '') $l[] = $city;
        if ($c = $country($a)) $l[] = $c;
        return $l;
    };

    // Dodavatel
    $supName  = $company->name ?? '';
    $supIc    = $company->tax_id ?? '';
    $supDic   = $company->vat_id ?? '';
    // Osoba, za kterou firma fakturuje (e-mail a „Vystavil“): uživatel firmy se stejným jménem jako firma, jinak vlastník firmy.
    $signer = null;
    try {
        $signer = $company?->users()->get()->first(fn ($u) => mb_strtolower(trim($u->name)) === mb_strtolower(trim($company->name)));
    } catch (\Throwable $e) { $signer = null; }
    $signer   = $signer ?: $company?->owner;
    $supEmail = $signer?->email ?? '';
    $supPhone = $cAddr->phone ?? '';
    $supFax   = $cAddr->fax ?? '';
    $supWeb   = $cAddr->website ?? '';

    // Odběratel
    $custName = ($bAddr && $bAddr->name) ? $bAddr->name : ($customer->name ?? '');
    $custDic  = trim((string) ($customer->tax_id ?? ''));
    $custIc   = $cf($customer, 'CUSTOM_CUSTOMER_IC');
    if ($custIc === '' && preg_match('/^CZ(\d{8})$/', $custDic, $m)) $custIc = $m[1];
    $shipName = ($sAddr && $sAddr->name) ? $sAddr->name : $custName;

    // Platební údaje
    $bank    = $inv('CUSTOM_INVOICE_BANKA');
    $account = $inv('CUSTOM_INVOICE_BANKOVNI_UCET');
    $iban    = $inv('CUSTOM_INVOICE_IBAN');
    $bic     = $inv('CUSTOM_INVOICE_BIC');
    $vs      = $inv('CUSTOM_INVOICE_VARIABILNI_SYMBOL');
    if ($vs === '') { $vs = ltrim(preg_replace('/\D/', '', (string) $invoice->invoice_number), '0'); $vs = substr($vs, -10); }
    $ks      = $inv('CUSTOM_INVOICE_KONSTANTNI_SYMBOL');
    $ss      = $inv('CUSTOM_INVOICE_SPECIFICKY_SYMBOL');
    $payForm = $inv('CUSTOM_INVOICE_FORMA_UHRADY');
    $shipBy  = $inv('CUSTOM_INVOICE_ZPUSOB_DOPRAVY');
    $contract= $inv('CUSTOM_INVOICE_CISLO_SMLOUVY');
    $order   = trim((string) ($invoice->reference_number ?? ''));
    $job     = $inv('CUSTOM_INVOICE_ZAKAZKA');
    $dest    = $inv('CUSTOM_INVOICE_MISTO_URCENI');

    $paid = max(0, (int) $invoice->total - (int) $invoice->due_amount);
    $due  = (int) $invoice->due_amount;

    // QR Platba (SPD) – jen pokud je IBAN a měna CZK/EUR
    $qrSrc = null;
    $ibanClean = strtoupper(preg_replace('/\s+/', '', $iban));
    if ($ibanClean !== '' && in_array($currency->code ?? 'CZK', ['CZK', 'EUR']) && $due > 0) {
        $spd = 'SPD*1.0*ACC:'.$ibanClean.($bic !== '' ? '+'.strtoupper($bic) : '')
            .'*AM:'.number_format($due / 100, 2, '.', '')
            .'*CC:'.($currency->code ?? 'CZK');
        if ($vs !== '') $spd .= '*X-VS:'.substr(preg_replace('/\D/', '', $vs), 0, 10);
        if ($ks !== '') $spd .= '*X-KS:'.substr(preg_replace('/\D/', '', $ks), 0, 10);
        if ($ss !== '') $spd .= '*X-SS:'.substr(preg_replace('/\D/', '', $ss), 0, 10);
        $spd .= '*MSG:'.substr(preg_replace('/[^A-Z0-9 \/\-.]/', '', strtoupper(\Illuminate\Support\Str::ascii('Faktura '.$invoice->invoice_number))), 0, 60);
        try {
            $qrSrc = \App\Platform\Pdf\Rendering\QrCode::svgDataUri($spd, 232, 'M', 0);
        } catch (\InvalidArgumentException $e) { $qrSrc = null; }
    }

    // Razítko a podpis firmy (Nastavení → Firma → Razítko a podpis).
    $sigSrc = null;
    try {
        if (! empty($stamp) && is_file($stamp)) $sigSrc = \App\Platform\Pdf\Rendering\ImageUtils::toBase64Src($stamp);
    } catch (\Throwable $e) { $sigSrc = null; }

    // Logo firmy (Nastavení → Firma). Na výšku → vyřízne se čtverec ze středu, aby sedělo do hlavičky.
    $logoSrc = null;
    try {
        if (! empty($logo) && is_file($logo)) {
            $raw = file_get_contents($logo);
            $logoSrc = \App\Platform\Pdf\Rendering\ImageUtils::toBase64Src($logo);
            if (function_exists('imagecreatefromstring') && ($img = @imagecreatefromstring($raw))) {
                $w = imagesx($img); $h = imagesy($img);
                if ($h > $w * 1.15) {
                    $side = min($w, $h);
                    $sq = imagecrop($img, ['x' => intdiv($w - $side, 2), 'y' => intdiv($h - $side, 2), 'width' => $side, 'height' => $side]);
                    if ($sq) {
                        $sq = imagescale($sq, 300, 300) ?: $sq;
                        ob_start(); imagejpeg($sq, null, 88); $logoSrc = 'data:image/jpeg;base64,'.base64_encode(ob_get_clean());
                    }
                }
            }
        }
    } catch (\Throwable $e) { }

    $showDiscount = $invoice->discount_per_item === 'YES' && $invoice->items->contains(fn ($i) => (float) $i->discount_val > 0);

    // Plátce DPH: daňový doklad s rozpisem DPH (viz hlavička šablony).
    $vatInvoice = \App\Domains\Sales\Application\InvoiceVatSummary::isVatInvoice($invoice);
    $vat = $vatInvoice ? \App\Domains\Sales\Application\InvoiceVatSummary::summarize($invoice) : null;
    $rate = fn ($r) => $r === null ? '–' : str_replace('.', ',', $r).(is_numeric($r) ? ' %' : '');
    $duzp = $invoice->formattedInvoiceDate;
    if ($vatInvoice && ($duzpRaw = $inv('CUSTOM_INVOICE_DUZP')) !== '') {
        try {
            $duzp = \Carbon\Carbon::parse($duzpRaw)->format(\App\Domains\Accounts\Models\CompanySetting::getSetting('carbon_date_format', $invoice->company_id) ?: 'd.m.Y');
        } catch (\Throwable $e) { $duzp = $duzpRaw; }
    }
@endphp
<!DOCTYPE html>
<html lang="cs">
<head>
    <title>Faktura {{ $invoice->invoice_number }}</title>
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8" />
    <style type="text/css">
        @page { margin: 12mm 9mm 16mm 9mm; }
        /* Řádkování: dompdf (font_height_ratio 0.7342) násobí deklarovanou výšku řádku pro DejaVu Sans
           zhruba 0,855×, proto jsou hodnoty 1,5× vyšší než v původní šabloně a vychází stejně jako dřív. */
        body { font-family: "DejaVu Sans"; font-size: 7.3pt; line-height: 1.5; color: #000; margin: 0; }
        table { border-collapse: collapse; }
        td { vertical-align: top; padding: 0; }
        .b { font-weight: bold; }
        .r { text-align: right; }
        .c { text-align: center; }

        /* Barvy sladěné s logem: tmavě modrá #141c33, akcent modrá #2a5aa8 */
        .title { width: 100%; border-bottom: 2.6pt solid #141c33; }
        .title td { font-size: 12.5pt; font-weight: bold; padding-bottom: 2pt; color: #141c33; vertical-align: bottom; }
        .title .logo { width: 1%; padding-right: 8pt; }
        .title .logo img { height: 44pt; max-width: 160pt; display: block; }
        .title .num { color: #2a5aa8; }

        .grid { width: 100%; }
        .grid > tbody > tr > td, .grid > tr > td { border: 0.6pt solid #2b3346; padding: 4pt 5pt; }
        .lbl { font-size: 6.6pt; color: #2a5aa8; }
        .sup-name { font-size: 10.5pt; font-weight: bold; color: #141c33; margin: 5pt 0 4pt 10pt; }
        .sup-addr { font-size: 10pt; line-height: 22.5pt; margin-left: 10pt; }
        .sup-ids { margin: 8pt 0 0 10pt; line-height: 13.5pt; }
        .kv td { padding: 0 0 0 0; line-height: 13.5pt; }
        .kv td.k { width: 57pt; }
        .boxed { border: 0.9pt solid #2a5aa8; color: #141c33; padding: 0 5pt 2.5pt 5pt; font-weight: bold; }
        .cust-name td { line-height: 13.5pt; }
        .post { border: 1.5pt solid #2a5aa8 !important; }
        .post-addr { font-size: 8.4pt; font-weight: bold; line-height: 17.25pt; margin: 8pt 0 0 65pt; }

        .items { width: 100%; margin-top: 18pt; }
        .items th { font-weight: bold; text-align: left; padding: 2pt 0 4pt 0; border-bottom: 1pt solid #141c33; color: #141c33; }
        .items td { padding: 1.5pt 0; }
        .items .first td { padding-top: 4pt; }
        .items .sep td { border-bottom: 0.4pt solid #888; padding: 0; height: 2pt; }
        .desc { color: #333; font-size: 6.6pt; }

        .vat-recap th { font-weight: bold; text-align: right; padding: 0 0 2pt 14pt; border-bottom: 0.6pt solid #141c33; color: #141c33; }
        .vat-recap td { padding: 1.5pt 0 0 14pt; }
        .vat-recap td:first-child, .vat-recap th:first-child { padding-left: 4pt; }

        .totals { border-collapse: collapse; }
        .totals td { border: 0.6pt solid #2b3346; padding: 4pt 4pt; }
        .totals .big { font-size: 12pt; font-weight: bold; color: #141c33; }
        .totals tr.due td { border: 1.2pt solid #2a5aa8; background: #eef2f9; }

        .sig-line { border-top: 1pt dashed #141c33; width: 175pt; margin-left: auto; margin-right: 25pt; text-align: center; padding-top: 4pt; }
        .notes { margin-top: 10pt; font-size: 7pt; }
        .notes p { margin: 0 0 2pt 0; }

        #footer { position: fixed; bottom: -11mm; left: 0; right: 0; height: 10mm; font-size: 6.6pt; }
        .pagenum:after { content: counter(page); }
        .fold { position: fixed; left: -9mm; width: 4mm; border-top: 0.5pt solid #000; }
        .fold-r { position: fixed; right: -9mm; width: 4mm; border-top: 0.5pt solid #000; }
    </style>
</head>
<body>
    {{-- Značky pro přeložení (jako na původní faktuře) --}}
    <div class="fold" style="top: 88mm;"></div><div class="fold" style="top: 186mm;"></div>
    <div class="fold-r" style="top: 88mm;"></div><div class="fold-r" style="top: 186mm;"></div>

    <div id="footer">
        <table width="100%"><tr>
            <td width="30%"></td>
            <td width="40%" class="c" style="padding-top: 9pt;">Vystaveno v systému InvoiceShelf.</td>
            <td width="30%" class="r">Vystavil: {{ $signer?->name ?? $supName }}<br>Stránka <span class="pagenum"></span></td>
        </tr></table>
    </div>

    <table class="title"><tr>
        @if ($logoSrc)<td class="logo"><img src="{{ $logoSrc }}" alt="Logo"></td>@endif
        <td>{{ $vatInvoice ? 'Faktura - daňový doklad' : 'Faktura' }}</td>
        <td class="r num">{{ $invoice->invoice_number }}</td>
    </tr></table>

    <table class="grid" style="margin-top: 2pt;">
        {{-- Řádek 1: dodavatel | odběratel + poštovní adresa --}}
        <tr>
            <td width="50%" style="height: 205pt;">
                <div class="lbl">Dodavatel:</div>
                <div class="sup-name">{{ $supName }}</div>
                <div class="sup-addr">
                    @foreach ($addrLines($cAddr) as $line){{ $line }}<br>@endforeach
                </div>
                <div class="sup-ids">
                    @if ($supIc) IČ: {{ $supIc }}<br>@endif
                    @if ($supDic) DIČ: {{ $supDic }}<br>@endif
                </div>
                <table class="kv" style="margin-top: 26pt;">
                    <tr><td class="k">Telefon:</td><td></td></tr>
                    <tr><td class="k">Fax:</td><td>{{ $supFax }}</td></tr>
                    <tr><td class="k">Mobil:</td><td>{{ $supPhone }}</td></tr>
                    <tr><td class="k">E-mail:</td><td>{{ $supEmail }}</td></tr>
                    <tr><td class="k">WWW:</td><td>{{ $supWeb }}</td></tr>
                </table>
            </td>
            <td width="50%" style="padding: 0; border: 0.6pt solid #2b3346;">
                <div style="padding: 4pt 5pt; height: 74pt;">
                    <table class="cust-name" width="100%"><tr>
                        <td class="lbl" style="width: 72pt;">Odběratel - sídlo:</td>
                        <td class="b">{{ $custName }}<br>@foreach ($addrLines($bAddr) as $line){{ $line }}<br>@endforeach</td>
                    </tr></table>
                    <div class="lbl" style="margin-top: 6pt;">
                        {{ implode(', ', array_filter([$custIc !== '' ? 'IČ: '.$custIc : '', $custDic !== '' ? 'DIČ: '.$custDic : ''])) }}
                    </div>
                </div>
                <div class="post" style="padding: 4pt 5pt; height: 112pt; margin-right: 2pt;">
                    <div class="lbl">Poštovní adresa:</div>
                    @if ($sAddr)
                        <div class="post-addr">{{ $shipName }}<br>@foreach ($addrLines($sAddr) as $line){{ $line }}<br>@endforeach</div>
                    @endif
                </div>
            </td>
        </tr>
        {{-- Řádek 2: banka + QR | místo určení + smlouva --}}
        <tr>
            <td style="height: 80pt;">
                <table width="100%"><tr>
                    <td>
                        <table class="kv">
                            <tr><td class="k">Banka:</td><td>{{ $bank }}</td></tr>
                            <tr><td class="k">Bankovní účet:</td><td>@if ($account)<span class="boxed">{{ $account }}</span>@endif</td></tr>
                            <tr><td class="k">IBAN:</td><td>{{ $iban }}</td></tr>
                            <tr><td class="k">BIC:</td><td>{{ $bic }}</td></tr>
                            <tr><td class="k">Var. sym.:</td><td class="b">{{ $vs }}</td></tr>
                            <tr><td class="k">Konst. sym.:</td><td class="b">{{ $ks }}</td></tr>
                            <tr><td class="k">Spec. sym.:</td><td class="b">{{ $ss }}</td></tr>
                        </table>
                    </td>
                    <td class="r" style="width: 62pt; padding-top: 10pt;">
                        @if ($qrSrc)<img src="{{ $qrSrc }}" style="width: 58pt; height: 58pt;" alt="QR Platba">@endif
                    </td>
                </tr></table>
            </td>
            <td style="padding: 0;">
                <div style="padding: 4pt 5pt; height: 46pt; border-bottom: 0.6pt solid #2b3346;">
                    <div class="lbl">Místo určení:</div>
                    @if ($dest)<div style="margin: 2pt 0 0 65pt;">{!! nl2br(e($dest)) !!}</div>@endif
                </div>
                <div style="padding: 4pt 5pt;">
                    <table class="kv">
                        <tr><td class="k">Číslo smlouvy:</td><td>{{ $contract }}</td></tr>
                        <tr><td class="k">Objednávka:</td><td>{{ $order }}</td></tr>
                        <tr><td class="k">Zakázka:</td><td>{{ $job }}</td></tr>
                    </table>
                </div>
            </td>
        </tr>
        {{-- Řádek 3: forma úhrady | data --}}
        <tr>
            <td style="height: 34pt;">
                <table class="kv">
                    <tr><td class="k" style="width: 70pt;">Forma úhrady:</td><td>{{ $payForm }}</td></tr>
                    <tr><td class="k" style="width: 70pt;">Způsob dopravy:</td><td>{{ $shipBy }}</td></tr>
                </table>
            </td>
            <td>
                <table class="kv" style="margin-left: auto;">
                    <tr><td class="r" style="padding-right: 6pt;">Vystaveno:</td><td style="padding: 0 6pt;">{{ $invoice->formattedInvoiceDate }}</td></tr>
                    @if ($vatInvoice)<tr><td class="r" style="padding-right: 6pt;">Datum zdan. plnění:</td><td style="padding: 0 6pt;">{{ $duzp }}</td></tr>@endif
                    <tr><td class="r" style="padding-right: 6pt;">Datum splatnosti:</td><td><span class="boxed">{{ $invoice->formattedDueDate }}</span></td></tr>
                </table>
            </td>
        </tr>
    </table>

    {{-- Položky --}}
    @if ($vatInvoice)
    @php $cols = $showDiscount ? 8 : 7; @endphp
    <table class="items">
        <thead>
            <tr>
                <th width="{{ $showDiscount ? 19 : 24 }}%">Označení dodávky</th>
                <th width="12%" class="r" style="text-align: right; padding-right: 8pt;">Množství&nbsp;&nbsp;MJ</th>
                <th width="14%" style="text-align: right;">Cena/MJ bez DPH</th>
                @if ($showDiscount)<th width="8%" style="text-align: right;">Sleva</th>@endif
                <th width="7%" style="text-align: right;">Sazba</th>
                <th width="13%" style="text-align: right;">Základ</th>
                <th width="12%" style="text-align: right;">DPH [{{ $curSym }}]</th>
                <th style="text-align: right;">Celkem s DPH [{{ $curSym }}]</th>
            </tr>
        </thead>
        <tbody>
        @foreach ($vat['lines'] as $line)
            @php $item = $line['item']; @endphp
            <tr class="{{ $loop->first ? 'first' : '' }}">
                <td colspan="{{ $cols }}">{{ $item->name }}@if ($item->description)<br><span class="desc">{!! nl2br(e($item->description)) !!}</span>@endif</td>
            </tr>
            <tr>
                <td></td>
                <td class="r" style="padding-right: 8pt;">{{ $qty($item->quantity) }}@if ($item->unit_name) {{ $item->unit_name }}@else &nbsp;&nbsp;&nbsp;&nbsp;@endif</td>
                <td class="r">{{ $money($line['unit_price']) }}</td>
                @if ($showDiscount)
                    @php $base = (float) $item->price * (float) $item->quantity; $pct = $base > 0 ? round($item->discount_val / $base * 100, 2) : 0; @endphp
                    <td class="r">@if ($item->discount_type === 'percentage'){{ rtrim(rtrim(number_format($pct, 2, ',', ''), '0'), ',') }} % @else {{ $money($item->discount_val) }} @endif</td>
                @endif
                <td class="r">{{ $rate($line['rate']) }}</td>
                <td class="r">{{ $money($line['base']) }}</td>
                <td class="r">{{ $money($line['vat']) }}</td>
                <td class="r">{{ $money($line['total']) }}</td>
            </tr>
        @endforeach
            <tr class="sep"><td colspan="{{ $cols }}"></td></tr>
        </tbody>
    </table>
    @else
    <table class="items">
        <thead>
            <tr>
                <th width="34%">Označení dodávky</th>
                <th width="16%" class="r" style="text-align: right; padding-right: 20pt;">Množství&nbsp;&nbsp;MJ</th>
                <th width="18%" style="text-align: right;">Cena za MJ</th>
                @if ($showDiscount)<th width="12%" style="text-align: right;">Sleva</th>@endif
                <th style="text-align: right;">Celkem [{{ $curSym }}]</th>
            </tr>
        </thead>
        <tbody>
        @foreach ($invoice->items as $item)
            <tr class="{{ $loop->first ? 'first' : '' }}">
                <td colspan="{{ $showDiscount ? 5 : 4 }}">{{ $item->name }}@if ($item->description)<br><span class="desc">{!! nl2br(e($item->description)) !!}</span>@endif</td>
            </tr>
            <tr>
                <td></td>
                <td class="r" style="padding-right: 20pt;">{{ $qty($item->quantity) }}@if ($item->unit_name) {{ $item->unit_name }}@else &nbsp;&nbsp;&nbsp;&nbsp;@endif</td>
                <td class="r">{{ $money($item->price) }}</td>
                @if ($showDiscount)
                    @php $base = (float) $item->price * (float) $item->quantity; $pct = $base > 0 ? round($item->discount_val / $base * 100, 2) : 0; @endphp
                    <td class="r">@if ($item->discount_type === 'percentage'){{ rtrim(rtrim(number_format($pct, 2, ',', ''), '0'), ',') }} % @else {{ $money($item->discount_val) }} @endif</td>
                @endif
                <td class="r">{{ $money($item->total) }}</td>
            </tr>
        @endforeach
            <tr class="sep"><td colspan="{{ $showDiscount ? 5 : 4 }}"></td></tr>
        </tbody>
    </table>

    @endif

    @unless ($vatInvoice)
        <div style="margin: 16pt 0 0 4pt;">Nejsem plátce DPH.</div>
    @endunless

    <table width="100%" style="margin-top: 10pt; page-break-inside: avoid;">
        <tr>
            <td width="58%">
                @if ($vatInvoice)
                    <table class="vat-recap" style="margin-right: 14pt;">
                        <tr><th style="text-align: left;">Rekapitulace DPH [{{ $curSym }}]</th><th>Základ</th><th>DPH</th><th>Celkem</th></tr>
                        @foreach ($vat['rates'] as $row)
                            <tr>
                                <td>{{ $row['rate'] === null ? 'Bez DPH' : 'Sazba '.$rate($row['rate']) }}</td>
                                <td class="r">{{ $money($row['base']) }}</td>
                                <td class="r">{{ $money($row['vat']) }}</td>
                                <td class="r">{{ $money($row['total']) }}</td>
                            </tr>
                        @endforeach
                    </table>
                @endif
                @if ($notes)
                    <div class="notes">{!! $notes !!}</div>
                @endif
            </td>
            <td>
                <table class="totals" width="100%">
                    @if ((int) $invoice->discount_val > 0)
                        @unless ($vatInvoice)<tr><td>Mezisoučet</td><td class="r">{{ $money($invoice->sub_total) }}</td></tr>@endunless
                        <tr><td>Sleva @if ($invoice->discount_type === 'percentage')({{ rtrim(rtrim(number_format((float) $invoice->discount, 2, ',', ''), '0'), ',') }} %)@endif</td><td class="r">-{{ $money($invoice->discount_val) }}</td></tr>
                    @endif
                    @if ($vatInvoice)
                        <tr><td>Celkem bez DPH</td><td class="r">{{ $money($vat['base']) }}</td></tr>
                        <tr><td>DPH</td><td class="r">{{ $money($vat['vat']) }}</td></tr>
                    @endif
                    <tr><td>Celkem k úhradě</td><td class="r b" style="width: 45%;">{{ $money($invoice->total) }}</td></tr>
                    <tr><td>Zálohy</td><td class="r b">{{ $money($paid) }}</td></tr>
                    <tr class="due"><td>Zbývá uhradit [{{ $curSym }}]</td><td class="r big">{{ $money($due) }}</td></tr>
                </table>
            </td>
        </tr>
    </table>

    <div style="margin-top: 22pt; page-break-inside: avoid;">
        <div style="height: 48pt; text-align: right; padding-right: 60pt;">
            @if ($sigSrc)<img src="{{ $sigSrc }}" style="height: 50pt; width: auto; max-width: 170pt; position: relative; top: 6pt;" alt="Podpis">@endif
        </div>
        <div class="sig-line">Razítko a podpis</div>
    </div>
</body>
</html>
