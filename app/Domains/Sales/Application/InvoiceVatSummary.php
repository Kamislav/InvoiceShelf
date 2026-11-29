<?php

namespace App\Domains\Sales\Application;

use App\Domains\Accounts\Models\CompanySetting;
use App\Domains\Sales\Models\Invoice;
use App\Domains\Sales\Models\InvoiceItem;
use App\Domains\Taxation\Models\Tax;
use Illuminate\Support\Collection;

/**
 * The VAT side of an invoice, for templates that print a VAT invoice (a tax
 * document): whether to print one, and the base, rate and tax of every line
 * and of every rate.
 *
 * Whether an invoice is a VAT invoice comes from the company setting
 * `invoice_vat_payer`: YES or NO forces it; `auto` (the default) makes an
 * invoice a VAT invoice when it carries any tax that counts toward its total,
 * that is the item taxes when taxes are per item, otherwise the invoice
 * taxes. A 0 % tax counts too: a VAT payer issues it for exempt supplies.
 *
 * All amounts are integer minor units, as stored.
 */
class InvoiceVatSummary
{
    public const SETTING = 'invoice_vat_payer';

    public const AUTO = 'auto';

    public const YES = 'YES';

    public const NO = 'NO';

    /**
     * The company's mode: auto, YES or NO.
     */
    public static function mode(int|string $companyId): string
    {
        $mode = CompanySetting::getSetting(self::SETTING, $companyId);

        return in_array($mode, [self::YES, self::NO], true) ? $mode : self::AUTO;
    }

    /**
     * Whether the invoice is printed as a VAT invoice.
     */
    public static function isVatInvoice(Invoice $invoice): bool
    {
        return match (self::mode($invoice->company_id)) {
            self::YES => true,
            self::NO => false,
            default => self::countedTaxes($invoice)->isNotEmpty(),
        };
    }

    /**
     * The taxes that make up the invoice's tax total.
     *
     * @return Collection<int, Tax>
     */
    public static function countedTaxes(Invoice $invoice): Collection
    {
        return self::perItem($invoice)
            ? $invoice->items->flatMap(fn (InvoiceItem $item) => $item->taxes)
            : $invoice->taxes;
    }

    /**
     * Every line with its unit price, base, rate and tax, every rate with its
     * base and tax, and the invoice's base and tax totals.
     *
     * @return array{
     *     lines: list<array{item: InvoiceItem, rate: string|null, unit_price: int, base: int, vat: int, total: int}>,
     *     rates: list<array{rate: string|null, base: int, vat: int, total: int}>,
     *     base: int,
     *     vat: int,
     * }
     */
    public static function summarize(Invoice $invoice): array
    {
        $included = (bool) $invoice->tax_included;
        $items = $invoice->items->values();
        $rates = [];

        $add = function (?string $rate, int $base, int $vat) use (&$rates): void {
            $key = $rate ?? '';
            $rates[$key] ??= ['rate' => $rate, 'base' => 0, 'vat' => 0, 'total' => 0];
            $rates[$key]['base'] += $base;
            $rates[$key]['vat'] += $vat;
            $rates[$key]['total'] += $base + $vat;
        };

        if (self::perItem($invoice)) {
            $vats = $items->map(fn (InvoiceItem $item) => (int) $item->taxes->sum('amount'))->all();
            $lineTaxes = $items->map(fn (InvoiceItem $item) => $item->taxes)->all();
        } else {
            $vats = self::allocate((int) $invoice->taxes->sum('amount'), $items->map(fn (InvoiceItem $item) => (int) $item->total)->all());
            $lineTaxes = array_fill(0, $items->count(), $invoice->taxes);
        }

        $lines = [];

        foreach ($items as $i => $item) {
            $vat = $vats[$i];
            $base = (int) $item->total - ($included ? $vat : 0);
            $percent = (float) $lineTaxes[$i]->where('calculation_type', '!=', 'fixed')->sum('percent');

            $lines[] = [
                'item' => $item,
                'rate' => self::rateLabel($lineTaxes[$i]),
                'unit_price' => $included && $percent > 0 ? (int) round($item->price * 100 / (100 + $percent)) : (int) $item->price,
                'base' => $base,
                'vat' => $vat,
                'total' => $base + $vat,
            ];

            if (self::perItem($invoice)) {
                if ($lineTaxes[$i]->isEmpty()) {
                    $add(null, $base, 0);
                }

                foreach ($lineTaxes[$i] as $tax) {
                    $add(self::rateLabel(collect([$tax])), $base, (int) $tax->amount);
                }
            }
        }

        if (! self::perItem($invoice)) {
            $base = (int) $invoice->sub_total - (int) $invoice->discount_val - ($included ? (int) $invoice->tax : 0);

            if ($invoice->taxes->isEmpty()) {
                $add(null, $base, 0);
            }

            foreach ($invoice->taxes as $tax) {
                $add(self::rateLabel(collect([$tax])), $base, (int) $tax->amount);
            }
        }

        uasort($rates, fn ($a, $b) => (float) $b['rate'] <=> (float) $a['rate']);

        return [
            'lines' => $lines,
            'rates' => array_values($rates),
            'base' => (int) $invoice->total - (int) $invoice->tax,
            'vat' => (int) $invoice->tax,
        ];
    }

    private static function perItem(Invoice $invoice): bool
    {
        return $invoice->tax_per_item === 'YES';
    }

    /**
     * The rate of a set of taxes as printed: the percentages added up ("21"),
     * a fixed tax by its name; null when there is no tax.
     *
     * @param  Collection<int, Tax>  $taxes
     */
    private static function rateLabel(Collection $taxes): ?string
    {
        if ($taxes->isEmpty()) {
            return null;
        }

        $fixed = $taxes->where('calculation_type', 'fixed')->pluck('name');
        $percent = $taxes->where('calculation_type', '!=', 'fixed')->sum('percent');

        $label = $taxes->contains(fn (Tax $tax) => $tax->calculation_type !== 'fixed')
            ? rtrim(rtrim(number_format((float) $percent, 3, '.', ''), '0'), '.')
            : null;

        return $fixed->prepend($label)->filter(fn ($part) => $part !== null)->implode(' + ');
    }

    /**
     * Split an amount over the lines in proportion to their totals, so that
     * the parts add up to the amount exactly (largest remainder).
     *
     * @param  list<int>  $weights
     * @return list<int>
     */
    private static function allocate(int $amount, array $weights): array
    {
        if ($amount < 0) {
            return array_map(fn (int $part) => -$part, self::allocate(-$amount, $weights));
        }

        $sum = array_sum($weights);

        if ($sum <= 0) {
            return array_map(fn () => 0, $weights);
        }

        $exact = array_map(fn (int $weight) => $amount * $weight / $sum, $weights);
        $parts = array_map(fn (float $part) => (int) floor($part), $exact);
        $left = $amount - array_sum($parts);

        $order = array_keys($exact);
        usort($order, fn ($a, $b) => ($exact[$b] - $parts[$b]) <=> ($exact[$a] - $parts[$a]));

        foreach (array_slice($order, 0, $left) as $i) {
            $parts[$i]++;
        }

        return $parts;
    }
}
