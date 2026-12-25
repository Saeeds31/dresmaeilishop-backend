<?php

namespace Modules\Products\Imports;

use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Illuminate\Support\Collection;
use Morilog\Jalali\Jalalian;

class VariantsImport implements ToCollection, WithHeadingRow
{
    /** @var array آرایه‌ی خطاها */
    public array $errors = [];

    /** @var array آرایه‌ی ردیف‌های سالم */
    public array $rows = [];

    /** ستون‌های اجباری */
    protected const REQUIRED_HEADERS = [
        'variant_id', 'product_title', 'attributes', 'stock', 'price', 'in_store_price',
        'discount_value', 'discount_type', 'discount_end_at',
    ];

    /** مقادیر مجاز نوع تخفیف */
    protected const ALLOWED_DISCOUNT_TYPES = ['percent', 'fixed'];

    public function collection(Collection $rows): void
    {
        if ($rows->isEmpty()) {
            $this->errors[] = ['row' => 0, 'column' => '-', 'message' => 'فایل اکسل خالی است'];
            return;
        }

        // بررسی هدرها
        $firstRow = $rows->first();
        $headers = array_keys($firstRow->toArray());
        foreach (self::REQUIRED_HEADERS as $header) {
            if (!in_array($header, $headers, true)) {
                $this->errors[] = [
                    'row' => 1,
                    'column' => $header,
                    'message' => "ستون «{$header}» در فایل یافت نشد",
                ];
            }
        }
        if (!empty($this->errors)) {
            return;
        }

        // اعتبارسنجی ردیف به ردیف
        foreach ($rows as $index => $row) {
            $excelRowNumber = $index + 2;

            $variantId        = $row['variant_id'] ?? null;
            $stock            = $row['stock'] ?? null;
            $price            = $row['price'] ?? null;
            $inStore          = $row['in_store_price'] ?? null;
            $discountValueRaw = $row['discount_value'] ?? null;
            $discountTypeRaw  = $row['discount_type'] ?? null;
            $discountEndRaw   = $row['discount_end_at'] ?? null;

            $rowHasError = false;

            // variant_id
            if ($variantId === null || $variantId === '' || !is_numeric($variantId)) {
                $this->errors[] = [
                    'row' => $excelRowNumber,
                    'column' => 'variant_id',
                    'value' => (string) $variantId,
                    'message' => 'شناسه واریانت نامعتبر است',
                ];
                $rowHasError = true;
            }

            // stock
            if ($stock === null || $stock === '' || !is_numeric($stock) || (int) $stock < 0) {
                $this->errors[] = [
                    'row' => $excelRowNumber,
                    'column' => 'stock',
                    'value' => (string) $stock,
                    'message' => 'موجودی باید عدد صحیح و بزرگ‌تر یا مساوی صفر باشد',
                ];
                $rowHasError = true;
            }

            // price
            if ($price === null || $price === '' || !is_numeric($price) || (float) $price < 0) {
                $this->errors[] = [
                    'row' => $excelRowNumber,
                    'column' => 'price',
                    'value' => (string) $price,
                    'message' => 'قیمت باید عدد و بزرگ‌تر یا مساوی صفر باشد',
                ];
                $rowHasError = true;
            }

            // in_store_price (اختیاری)
            if ($inStore !== null && $inStore !== '') {
                if (!is_numeric($inStore) || (float) $inStore < 0) {
                    $this->errors[] = [
                        'row' => $excelRowNumber,
                        'column' => 'in_store_price',
                        'value' => (string) $inStore,
                        'message' => 'قیمت حضوری باید عدد و بزرگ‌تر یا مساوی صفر باشد (یا خالی)',
                    ];
                    $rowHasError = true;
                }
            }

            // --- تخفیف ---
            // قرارداد:
            // - اگر discount_value خالی باشد → کل تخفیف این سطر نادیده گرفته می‌شود (null در rows)
            // - اگر discount_value = 0 یا discount_type خالی یا discount_end_at گذشته باشد → تخفیف پاک می‌شود
            //   (rows با 'discount_clear' => true ذخیره می‌شود و سرویس مقادیر را null می‌کند)
            // - اگر discount_end_at خالی باشد → تخفیف نامحدود (null برای end_at)
            $discountValue = null;
            $discountType  = null;
            $discountEnd   = null;
            $discountClear = false;
            $discountTouched = false; // آیا ستون تخفیف در این سطر ارسال شده؟

            if ($discountValueRaw !== null && $discountValueRaw !== '') {
                $discountTouched = true;

                if (!is_numeric($discountValueRaw) || (int) $discountValueRaw < 0) {
                    $this->errors[] = [
                        'row' => $excelRowNumber,
                        'column' => 'discount_value',
                        'value' => (string) $discountValueRaw,
                        'message' => 'مقدار تخفیف باید عدد صحیح و بزرگ‌تر یا مساوی صفر باشد',
                    ];
                    $rowHasError = true;
                } else {
                    $discountValue = (int) $discountValueRaw;
                }

                // نوع تخفیف
                $typeNormalized = $discountTypeRaw !== null
                    ? strtolower(trim((string) $discountTypeRaw))
                    : '';

                if ($typeNormalized !== '') {
                    if (!in_array($typeNormalized, self::ALLOWED_DISCOUNT_TYPES, true)) {
                        $this->errors[] = [
                            'row' => $excelRowNumber,
                            'column' => 'discount_type',
                            'value' => (string) $discountTypeRaw,
                            'message' => 'نوع تخفیف فقط می‌تواند percent یا fixed باشد (یا خالی)',
                        ];
                        $rowHasError = true;
                    } else {
                        $discountType = $typeNormalized;
                    }
                }

                // اعتبارسنجی درصد
                if (
                    $discountType === 'percent'
                    && $discountValue !== null
                    && $discountValue > 100
                ) {
                    $this->errors[] = [
                        'row' => $excelRowNumber,
                        'column' => 'discount_value',
                        'value' => (string) $discountValue,
                        'message' => 'مقدار تخفیف درصدی باید بین ۰ تا ۱۰۰ باشد',
                    ];
                    $rowHasError = true;
                }

                // تاریخ پایان تخفیف (شمسی → میلادی)
                if ($discountEndRaw !== null && $discountEndRaw !== '') {
                    try {
                        $endCarbon = $this->parseJalaliDate((string) $discountEndRaw);
                        // اگر تاریخ قبل از امروز است → تخفیف پاک شود
                        if ($endCarbon->lt(now()->startOfDay())) {
                            $discountClear = true;
                        } else {
                            $discountEnd = $endCarbon->format('Y-m-d H:i:s');
                        }
                    } catch (\Throwable $e) {
                        $this->errors[] = [
                            'row' => $excelRowNumber,
                            'column' => 'discount_end_at',
                            'value' => (string) $discountEndRaw,
                            'message' => 'تاریخ شمسی نامعتبر است (فرمت صحیح: 1403/12/25)',
                        ];
                        $rowHasError = true;
                    }
                }

                // اگر مقدار صفر بود یا نوع خالی بود یا تاریخ گذشته بود → پاک شود
                if (!$rowHasError && !$discountClear) {
                    if ($discountValue === 0 || $discountType === null) {
                        $discountClear = true;
                    }
                }
            }

            // اگه این ردیف خطا داشت، به rows اضافه نکن
            if ($rowHasError) {
                continue;
            }

            $this->rows[] = [
                'excel_row'            => $excelRowNumber,
                'variant_id'           => (int) $variantId,
                'stock'                => (int) $stock,
                'price'                => (int) $price,
                'in_store_price'       => ($inStore === null || $inStore === '') ? null : (int) $inStore,
                'discount_touched'     => $discountTouched,
                'discount_clear'       => $discountClear,
                'discount_value'       => $discountClear ? null : $discountValue,
                'discount_type'        => $discountClear ? null : $discountType,
                'discount_end_at'      => $discountClear ? null : $discountEnd,
            ];
        }
    }

    /**
     * تبدیل تاریخ شمسی به Carbon میلادی
     * فرمت‌های پشتیبانی‌شده: 1403/12/25 یا 1403-12-25
     */
    private function parseJalaliDate(string $value): \Carbon\Carbon
    {
        $value = trim($value);
        $normalized = str_replace(['-', '.'], '/', $value);

        if (!preg_match('/^(\d{4})\/(\d{1,2})\/(\d{1,2})$/', $normalized, $m)) {
            throw new \InvalidArgumentException('فرمت تاریخ نامعتبر است');
        }

        [$year, $month, $day] = [(int) $m[1], (int) $m[2], (int) $m[3]];

        return (new Jalalian($year, $month, $day))->toCarbon();
    }
}