<?php

namespace Modules\Products\Exports;

use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Events\AfterSheet;
use Modules\Products\Models\Product;
use PhpOffice\PhpSpreadsheet\Style\Protection;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use Modules\Products\Models\ProductVariant;

class VariantsExport implements
    FromQuery,
    WithHeadings,
    WithMapping,
    WithStyles,
    ShouldAutoSize,
    WithColumnFormatting,
    WithEvents
{
    protected array $categoryIds;

    public function __construct(array $categoryIds = [])
    {
        $this->categoryIds = $categoryIds;
    }

    public function query()
    {
        $productIdsQuery = Product::query()
            ->select('id')
            ->when(!empty($this->categoryIds), function ($q) {
                $q->whereHas('categories', function ($c) {
                    $c->whereIn('categories.id', $this->categoryIds);
                });
            })
            ->limit(1000)
            ->pluck('id');

        return ProductVariant::query()
            ->whereIn('product_id', $productIdsQuery)
            ->with(['product:id,title', 'values.attribute:id,name'])
            ->orderBy('product_id')
            ->orderBy('id');
    }

    public function headings(): array
    {
        return [
            'variant_id',       // A - قفل
            'product_title',    // B - قفل
            'attributes',       // C - قفل
            'stock',            // D - قابل ویرایش
            'price',            // E - قابل ویرایش
            'in_store_price',   // F - قابل ویرایش
            'discount_value',   // G - قابل ویرایش
            'discount_type',    // H - قابل ویرایش (percent | fixed)
            'discount_end_at',  // I - قابل ویرایش (تاریخ شمسی)
        ];
    }

    public function map($variant): array
    {
        $attributes = $variant->values
            ->map(fn($v) => "{$v->attribute->name}: {$v->value}")
            ->join(' | ');

        return [
            $variant->id,
            $variant->product?->title ?? '-',
            $attributes ?: '-',
            (int) $variant->stock,
            (int) $variant->price,
            $variant->in_store_price !== null ? (int) $variant->in_store_price : null,
            $variant->discount_value !== null ? (int) $variant->discount_value : null,
            $variant->discount_type ?? null,
            $variant->discount_end_at
                ? \Morilog\Jalali\Jalalian::fromCarbon(
                    \Carbon\Carbon::parse($variant->discount_end_at)
                )->format('Y/m/d')
                : null,
        ];
    }

    public function columnFormats(): array
    {
        return [
            'D' => NumberFormat::FORMAT_NUMBER,
            'E' => NumberFormat::FORMAT_NUMBER,
            'F' => NumberFormat::FORMAT_NUMBER,
            'G' => NumberFormat::FORMAT_NUMBER,
        ];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();

                $sheet->getProtection()->setSheet(true);
                $sheet->getProtection()->setPassword('no-edit-please');

                $highestRow = $sheet->getHighestRow();
                for ($row = 2; $row <= $highestRow; $row++) {
                    foreach (['A', 'B', 'C'] as $col) {
                        $sheet->getStyle("{$col}{$row}")
                            ->getProtection()
                            ->setLocked(Protection::PROTECTION_PROTECTED);
                    }
                    foreach (['D', 'E', 'F', 'G', 'H', 'I'] as $col) {
                        $sheet->getStyle("{$col}{$row}")
                            ->getProtection()
                            ->setLocked(Protection::PROTECTION_UNPROTECTED);
                    }
                }

                $sheet->getStyle('A1:I1')->getFont()->setBold(true);
                $sheet->getStyle('A1:I1')->getFill()
                    ->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)
                    ->getStartColor()->setRGB('D9E1F2');

                $sheet->getStyle("D2:I{$highestRow}")->getFill()
                    ->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)
                    ->getStartColor()->setRGB('FFF9C4');

                // Data validation برای ستون H (نوع تخفیف)
                for ($row = 2; $row <= $highestRow; $row++) {
                    $validation = $sheet->getCell("H{$row}")->getDataValidation();
                    $validation->setType(\PhpOffice\PhpSpreadsheet\Cell\DataValidation::TYPE_LIST);
                    $validation->setErrorStyle(\PhpOffice\PhpSpreadsheet\Cell\DataValidation::STYLE_INFORMATION);
                    $validation->setAllowBlank(true);
                    $validation->setShowDropDown(true);
                    $validation->setFormula1('"percent,fixed"');
                    $validation->setError('فقط مقادیر percent یا fixed مجاز است');
                }
            },
        ];
    }

    public function styles($sheet)
    {
        return [];
    }
}