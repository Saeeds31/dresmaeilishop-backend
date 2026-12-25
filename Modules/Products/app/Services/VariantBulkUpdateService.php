<?php

namespace Modules\Products\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Products\Models\Product;
use Modules\Products\Models\ProductVariant;

class VariantBulkUpdateService
{
    public function __construct(
        protected ProductStockService $stockService,
    ) {}

    public function bulkUpdate(array $rows, int $adminId): array
    {
        if (empty($rows)) {
            return ['updated' => 0, 'skipped' => 0, 'synced_products' => 0];
        }

        $variantIds = array_column($rows, 'variant_id');

        $existingIds = ProductVariant::whereIn('id', $variantIds)
            ->pluck('id')
            ->all();

        $missingIds = array_values(array_diff($variantIds, $existingIds));
        if (!empty($missingIds)) {
            throw new \RuntimeException(
                'واریانت‌های زیر یافت نشدند: ' . implode(', ', $missingIds)
            );
        }

        $variantToProduct = ProductVariant::whereIn('id', $variantIds)
            ->pluck('product_id', 'id')
            ->all();

        $updatedCount = 0;
        $skippedCount = 0;
        $affectedProductIds = [];
        $singleVariantProductIds = []; // محصولاتی که بعد از آپدیت، تک‌تنوع هستند

        DB::transaction(function () use (
            $rows,
            $variantToProduct,
            &$updatedCount,
            &$skippedCount,
            &$affectedProductIds,
            &$singleVariantProductIds,
            $adminId
        ) {
            foreach ($rows as $row) {
                $variant = ProductVariant::lockForUpdate()->find($row['variant_id']);
                if (!$variant) {
                    $skippedCount++;
                    continue;
                }

                $changed = false;
                $before = [
                    'stock' => $variant->stock,
                    'price' => $variant->price,
                    'in_store_price' => $variant->in_store_price,
                    'discount_value' => $variant->discount_value,
                    'discount_type' => $variant->discount_type,
                    'discount_end_at' => $variant->discount_end_at,
                ];

                if ((int) $variant->stock !== $row['stock']) {
                    $variant->stock = $row['stock'];
                    $changed = true;
                }
                if ((int) $variant->price !== $row['price']) {
                    $variant->price = $row['price'];
                    $changed = true;
                }
                if ((int) ($variant->in_store_price ?? 0) !== (int) ($row['in_store_price'] ?? 0)) {
                    $variant->in_store_price = $row['in_store_price'];
                    $changed = true;
                }

                // --- منطق تخفیف ---
                if (!empty($row['discount_touched'])) {
                    if (!empty($row['discount_clear'])) {
                        if (
                            $variant->discount_value !== null
                            || $variant->discount_type !== null
                            || $variant->discount_end_at !== null
                        ) {
                            $variant->discount_value = null;
                            $variant->discount_type = null;
                            $variant->discount_end_at = null;
                            $changed = true;
                        }
                    } else {
                        if ((int) ($variant->discount_value ?? -1) !== (int) $row['discount_value']) {
                            $variant->discount_value = $row['discount_value'];
                            $changed = true;
                        }
                        if ((string) ($variant->discount_type ?? '') !== (string) ($row['discount_type'] ?? '')) {
                            $variant->discount_type = $row['discount_type'];
                            $changed = true;
                        }

                        $currentEnd = $variant->discount_end_at
                            ? \Carbon\Carbon::parse($variant->discount_end_at)->format('Y-m-d H:i:s')
                            : null;
                        if ($currentEnd !== ($row['discount_end_at'] ?? null)) {
                            $variant->discount_end_at = $row['discount_end_at'] ?? null;
                            $changed = true;
                        }
                    }
                }

                if (!$changed) {
                    $skippedCount++;
                    continue;
                }

                $variant->save();
                $updatedCount++;
                $affectedProductIds[$variant->product_id] = true;

                Log::channel('excel_import')->info('variant updated', [
                    'admin_id' => $adminId,
                    'variant_id' => $variant->id,
                    'product_id' => $variant->product_id,
                    'before' => $before,
                    'after' => [
                        'stock' => $variant->stock,
                        'price' => $variant->price,
                        'in_store_price' => $variant->in_store_price,
                        'discount_value' => $variant->discount_value,
                        'discount_type' => $variant->discount_type,
                        'discount_end_at' => $variant->discount_end_at,
                    ],
                ]);
            }

            // --- تشخیص محصولات تک‌تنوع در بین محصولات تأثیرگرفته ---
            if (!empty($affectedProductIds)) {
                $productIds = array_keys($affectedProductIds);

                // تعداد تنوع‌های هر محصول در یک کوئری
                $variantCounts = ProductVariant::whereIn('product_id', $productIds)
                    ->selectRaw('product_id, COUNT(*) as cnt')
                    ->groupBy('product_id')
                    ->pluck('cnt', 'product_id')
                    ->all();

                foreach ($productIds as $pid) {
                    if (($variantCounts[$pid] ?? 0) === 1) {
                        $singleVariantProductIds[$pid] = true;
                    }
                }

                // --- کپی مقادیر از تنوع به محصول برای محصولات تک‌تنوع ---
                if (!empty($singleVariantProductIds)) {
                    // تنوع همان محصولات را بگیر (همان یک تنوع)
                    $singleVariants = ProductVariant::whereIn('product_id', array_keys($singleVariantProductIds))
                        ->lockForUpdate()
                        ->get()
                        ->keyBy('product_id');

                    $products = Product::whereIn('id', array_keys($singleVariantProductIds))
                        ->lockForUpdate()
                        ->get()
                        ->keyBy('id');

                    foreach ($singleVariants as $productId => $variant) {
                        $product = $products->get($productId);
                        if (!$product) {
                            continue;
                        }

                        $product->price           = $variant->price;
                        $product->stock           = $variant->stock;
                        $product->in_store_price  = $variant->in_store_price;
                        $product->discount_value  = $variant->discount_value;
                        $product->discount_type   = $variant->discount_type;
                        $product->discount_end_at = $variant->discount_end_at;
                        // discount_start_at دست‌نخورده می‌ماند (در اکسل نیست)
                        $product->save();
                    }
                }
            }
        });

        // بعد از commit، sync محصولات (فقط stock/status) مثل قبل
        $syncedCount = 0;
        foreach (array_keys($affectedProductIds) as $productId) {
            try {
                $product = Product::find($productId);
                if ($product) {
                    $this->stockService->sync($product);
                    $syncedCount++;
                }
            } catch (\Throwable $e) {
                Log::channel('excel_import')->error('sync failed', [
                    'product_id' => $productId,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return [
            'updated' => $updatedCount,
            'skipped' => $skippedCount,
            'synced_products' => $syncedCount,
        ];
    }
}