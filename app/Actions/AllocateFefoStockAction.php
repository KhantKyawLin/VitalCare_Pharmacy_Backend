<?php

namespace App\Actions;

use App\Models\Product;
use App\Models\ProductMovement;
use Illuminate\Support\Facades\DB;

class AllocateFefoStockAction
{
    /**
     * Determine which FEFO batches to consume for a given quantity requirement,
     * accounting for batch units already reserved earlier in the same order.
     *
     * @param Product $product
     * @param int $quantity
     * @param array<int, int> $reservedByBatch In-memory [product_movement_id => reserved_qty] tracker
     * @return array
     */
    public function execute(Product $product, int $quantity, array &$reservedByBatch = []): array
    {
        $batches = ProductMovement::where('product_id', $product->id)
            ->whereIn('movement_type', ['current', 'stored'])
            ->where('expired_date', '>=', now())
            ->orderBy('expired_date', 'asc')
            ->get();

        $qtyNeeded = $quantity;
        $fefoBatchesToConsume = [];
        $totalAvailable = 0;

        foreach ($batches as $batch) {
            $consumedInDb = (int) DB::table('order_product_batches')
                ->where('product_movement_id', $batch->id)
                ->sum('quantity');
            $alreadyReserved = (int) ($reservedByBatch[$batch->id] ?? 0);
            $available = max(0, (int) $batch->instock_quantity - $consumedInDb - $alreadyReserved);
            
            if ($available > 0) {
                $totalAvailable += $available;
                if ($qtyNeeded > 0) {
                    $take = min($available, $qtyNeeded);
                    if ($take > 0) {
                        $fefoBatchesToConsume[] = [
                            'product_movement_id' => $batch->id,
                            'quantity' => $take
                        ];
                        $qtyNeeded -= $take;
                    }
                }
            }
        }

        if ($qtyNeeded <= 0) {
            foreach ($fefoBatchesToConsume as $allocated) {
                $bId = $allocated['product_movement_id'];
                $reservedByBatch[$bId] = ($reservedByBatch[$bId] ?? 0) + $allocated['quantity'];
            }
        }

        return [
            'batches' => $fefoBatchesToConsume,
            'available' => $totalAvailable,
            'unmet_quantity' => max(0, $qtyNeeded)
        ];
    }
}
