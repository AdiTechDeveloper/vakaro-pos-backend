<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Cell\StringValueBinder;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class PurchaseBillTemplateExport implements WithMultipleSheets
{
    /**
     * @param  array  $branches  branch names the user can purchase for
     * @param  array  $suppliers  supplier names
     * @param  array  $products  [[name, barcode], ...]
     * @param  array  $gstRates  active GST rates of the store
     */
    public function __construct(
        private array $branches,
        private array $suppliers,
        private array $products,
        private array $gstRates,
        private bool $isPharmacy,
        private bool $hasBatchEntry
    ) {}

    public function sheets(): array
    {
        // The importer reads only the first sheet.
        $showBatch = $this->isPharmacy || $this->hasBatchEntry; // same rule as the purchase bill form

        return [
            new PurchaseBillDataTemplateSheet($this->branches[0] ?? 'Main Branch', $showBatch, [
                'branch' => ['A', count($this->branches)],
                'supplier_name' => ['B', count($this->suppliers)],
                'product_name' => ['C', count($this->products)],
                'gst_rate' => ['E', count($this->gstRates)],
            ]),
            new PurchaseBillInstructionsSheet($this->isPharmacy, $showBatch),
            new PurchaseBillReferenceSheet($this->branches, $this->suppliers, $this->products, $this->gstRates),
        ];
    }
}

/** Sheet 1: one row per product. Rows with the same supplier + bill_no make one bill. */
class PurchaseBillDataTemplateSheet implements FromArray, ShouldAutoSize, WithColumnFormatting, WithHeadings, WithStyles, WithTitle
{
    /** Same order as the purchase bill form. */
    private const HEADINGS = [
        'branch', 'supplier_name', 'bill_date', 'bill_no', 'product_name',
        'qty', 'free_qty', 'purchase_rate', 'mrp', 'selling_price',
        'discount_type', 'discount', 'gst_rate', 'batch_no', 'expiry_date', 'hsn_code',
    ];

    private const TEXT_COLUMNS = ['bill_date', 'bill_no', 'batch_no', 'expiry_date', 'hsn_code'];

    /** @param  array  $lists  heading => [column on the Reference sheet, number of values] */
    public function __construct(private string $branch, private bool $showBatch, private array $lists) {}

    public function title(): string
    {
        return 'Purchase Bills';
    }

    public function headings(): array
    {
        return array_values(array_filter(self::HEADINGS, fn ($h) => $h !== 'batch_no' || $this->showBatch));
    }

    public function array(): array
    {
        $date = now()->format('d/m/Y');
        $expiry = now()->addYear()->format('d/m/Y');

        $rows = [
            // SAMPLE-001: one bill with two products
            [
                'branch' => $this->branch, 'supplier_name' => 'Sample Supplier 1', 'bill_date' => $date, 'bill_no' => 'SAMPLE-001',
                'product_name' => 'Sample Rice 1kg', 'qty' => 10, 'free_qty' => 1,
                'purchase_rate' => 80, 'mrp' => 120, 'selling_price' => 110,
                'discount_type' => 'percent', 'discount' => 2, 'gst_rate' => 5,
                'batch_no' => 'B101', 'expiry_date' => $expiry, 'hsn_code' => '100630',
            ],
            [
                'branch' => $this->branch, 'supplier_name' => 'Sample Supplier 1', 'bill_date' => $date, 'bill_no' => 'SAMPLE-001',
                'product_name' => 'Sample Oil 1L', 'qty' => 12,
                'purchase_rate' => 130, 'mrp' => 165, 'selling_price' => 155, 'gst_rate' => 5,
                'batch_no' => 'B202', 'expiry_date' => $expiry, 'hsn_code' => '151219',
            ],
            // SAMPLE-002: a second bill
            [
                'branch' => $this->branch, 'supplier_name' => 'Sample Supplier 2', 'bill_date' => $date, 'bill_no' => 'SAMPLE-002',
                'product_name' => 'Sample Face Wash 100ml', 'qty' => 24,
                'purchase_rate' => 90, 'mrp' => 150, 'selling_price' => 140,
                'discount_type' => 'fixed', 'discount' => 50, 'gst_rate' => 18,
                'batch_no' => 'FW-9', 'expiry_date' => $expiry, 'hsn_code' => '340130',
            ],
        ];

        return array_map(
            fn ($row) => array_map(fn ($heading) => $row[$heading] ?? null, $this->headings()),
            $rows
        );
    }

    /**
     * Whole columns as text: Excel then keeps leading zeros and long barcodes,
     * and does not swap day and month in the dates that the user types.
     */
    public function columnFormats(): array
    {
        $formats = [];
        foreach ($this->headings() as $index => $heading) {
            if (in_array($heading, self::TEXT_COLUMNS, true)) {
                $column = Coordinate::stringFromColumnIndex($index + 1);
                $formats["{$column}:{$column}"] = NumberFormat::FORMAT_TEXT;
            }
        }

        return $formats;
    }

    public function styles(Worksheet $sheet): array
    {
        $sheet->freezePane('A2');

        // Dropdowns help while typing but do not block: the importer checks the values and explains errors
        foreach ($this->headings() as $index => $heading) {
            [$source, $count] = $this->lists[$heading] ?? ['', 0];
            $formula = $heading === 'discount_type' ? '"percent,fixed"' : "Reference!\$$source\$2:\$$source\$".($count + 1);

            if ($heading === 'discount_type' || $count > 0) {
                $column = Coordinate::stringFromColumnIndex($index + 1);
                $sheet->setDataValidation("{$column}2:{$column}100001", (new DataValidation)
                    ->setType(DataValidation::TYPE_LIST)
                    ->setAllowBlank(true)
                    ->setShowDropDown(true)
                    ->setFormula1($formula));
            }
        }

        return [1 => ['font' => ['bold' => true]]];
    }
}

/** Sheet 2: what every column means. */
class PurchaseBillInstructionsSheet implements FromArray, ShouldAutoSize, WithHeadings, WithStyles, WithTitle
{
    public function __construct(private bool $isPharmacy, private bool $showBatch) {}

    public function title(): string
    {
        return 'Instructions';
    }

    public function headings(): array
    {
        return ['Column', 'Required', 'Description', 'Example / Allowed Values'];
    }

    public function array(): array
    {
        $batchRequired = $this->isPharmacy ? 'Yes' : 'No';

        $rows = [
            ['HOW IT WORKS', '', 'Write one row per product. Rows with the same supplier and bill_no are saved as one purchase bill.', 'A bill with 5 products = 5 rows'],
            ['HOW IT WORKS', '', 'Replace the sample rows with your own bills. Rows with bill_no SAMPLE-001 and SAMPLE-002 are not imported.', ''],
            ['HOW IT WORKS', '', 'Suppliers and products must already exist in the software. Choose them from the dropdown in the cell or copy them from the Reference sheet.', ''],
            ['HOW IT WORKS', '', 'If any row of a bill has an error, that whole bill is skipped and the other bills are still saved. Fix it and upload again; bills already saved are not saved twice.', ''],
            ['HOW IT WORKS', '', 'Do not change the column headings. Maximum 1,00,000 rows in a file and 200 products in a bill.', ''],
            ['branch', 'Yes', 'Branch name. Can be blank if you have only one branch.', 'Main Branch'],
            ['supplier_name', 'Yes', 'Supplier name as saved in the software.', 'ABC Traders'],
            ['bill_date', 'Yes', 'Day/month/year. Cannot be in the future.', '25/12/2026'],
            ['bill_no', 'Yes', 'Supplier bill number, at most 20 characters (letters, numbers and / - _ .).', 'INV/2627/101'],
            ['product_name', 'Yes', 'Product name as saved in the software. Its barcode or SKU can be written instead.', 'Basmati Rice 1kg'],
            ['qty', 'Yes', 'Purchased quantity. Whole number, except for products sold by weight.', '10'],
            ['free_qty', 'No', 'Free / scheme quantity.', '1'],
            ['purchase_rate', 'Yes', 'Rate of one unit (one pack) without GST. Cannot be more than MRP.', '80'],
            ['mrp', 'Yes', 'MRP of one unit (one pack).', '120'],
            ['selling_price', 'Yes', 'Cannot be more than MRP. Products sold by weight always use their saved price per kg.', '110'],
            ['discount_type', 'If discount given', 'percent = % of the line, fixed = rupees on the whole line.', 'percent, fixed'],
            ['discount', 'No', 'Write only the number: 10 for 10%.', '10'],
            ['gst_rate', 'No', 'GST %. Must be one of your GST rates. Blank = GST rate saved on the product.', '5, 18'],
            ['batch_no', $batchRequired, $this->isPharmacy ? 'Batch number printed on the pack.' : 'Blank = batch number is created automatically.', 'B101'],
            ['expiry_date', $batchRequired, 'Day/month/year or month/year (month/year is saved as the 1st of that month). Expired items are not accepted.', '31/12/2027, 12/2027'],
            ['hsn_code', 'No', '4 to 8 digits. Blank = HSN saved on the product.', '100630'],
        ];

        return array_values(array_filter($rows, fn ($row) => $row[0] !== 'batch_no' || $this->showBatch));
    }

    public function styles(Worksheet $sheet): array
    {
        return [1 => ['font' => ['bold' => true]]];
    }
}

/** Sheet 3: this store's own values, to copy from. Everything is written as plain text. */
class PurchaseBillReferenceSheet extends StringValueBinder implements FromArray, ShouldAutoSize, WithCustomValueBinder, WithHeadings, WithStyles, WithTitle
{
    public function __construct(
        private array $branches,
        private array $suppliers,
        private array $products,
        private array $gstRates
    ) {}

    public function title(): string
    {
        return 'Reference';
    }

    public function headings(): array
    {
        return ['branch', 'supplier_name', 'product_name', 'product_barcode', 'gst_rate'];
    }

    public function array(): array
    {
        $rows = [];
        $count = max(count($this->branches), count($this->suppliers), count($this->products), count($this->gstRates));

        for ($i = 0; $i < $count; $i++) {
            $rows[] = [
                $this->branches[$i] ?? '',
                $this->suppliers[$i] ?? '',
                $this->products[$i][0] ?? '',
                $this->products[$i][1] ?? '',
                $this->gstRates[$i] ?? '',
            ];
        }

        return $rows;
    }

    public function styles(Worksheet $sheet): array
    {
        return [1 => ['font' => ['bold' => true]]];
    }
}
