<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderProduct;
use App\Models\Product;
use App\Models\ProductMovement;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use OpenApi\Attributes as OA;

class AdminPOSController extends Controller
{
    #[OA\Get(
        path: '/api/admin/pos/search',
        summary: 'Search products by barcode/ID or name with live stock for POS counter',
        tags: ['Admin POS'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'q', in: 'query', required: false, schema: new OA\Schema(type: 'string', example: 'paracetamol'))
        ],
        responses: [
            new OA\Response(response: 200, description: 'Matching products with current_stock and active promotions'),
            new OA\Response(response: 401, description: 'Unauthenticated')
        ]
    )]
    public function search(Request $request)
    {
        $query = $request->get('q');
        
        $promotionFilter = function($q) {
            $q->where('is_active', true)
              ->where('start_date', '<=', now())
              ->where('end_date', '>=', now())
              ->with('giftProduct');
        };

        if (!$query) {
            $products = Product::with(['category', 'promotions' => $promotionFilter, 'movements'])->limit(20)->get();
            return response()->json($this->attachStock($products));
        }

        // 1. Try exact ID match first (barcode = product ID)
        $exactProduct = Product::with(['category', 'promotions' => $promotionFilter, 'movements'])->find($query);
        
        if ($exactProduct) {
            return response()->json($this->attachStock(collect([$exactProduct])));
        }

        // 2. Fallback to name search
        $products = Product::with(['category', 'promotions' => $promotionFilter, 'movements'])
            ->where('name', 'like', '%' . $query . '%')
            ->limit(10)
            ->get();

        return response()->json($this->attachStock($products));
    }

    /**
     * Calculate and attach current stock to each product.
     */
    private function attachStock($products)
    {
        return $products->map(function ($product) {
            $movements = $product->movements ?? collect();
            $stock = $movements->reduce(function ($sum, $m) {
                return $m->movement_type !== 'sold-out' 
                    ? $sum + (int)$m->instock_quantity 
                    : $sum + (int)$m->instock_quantity; // instock_quantity is negative for sold-out
            }, 0);
            
            // --- PRICE LOGIC ---
            // If price is not set manually, use 10% markup of latest purchase price
            if (!$product->price || $product->price <= 0) {
                $latestMovement = $movements->whereIn('movement_type', ['current', 'stored'])
                    ->where('purchase_price', '>', 0)
                    ->sortByDesc('id')
                    ->first();
                
                if ($latestMovement) {
                    $product->price = $latestMovement->purchase_price * 1.10;
                }
            }

            $product->current_stock = $stock;
            unset($product->movements); // Don't send full movements to frontend
            return $product;
        });
    }

    #[OA\Post(
        path: '/api/admin/pos/checkout',
        summary: 'Process in-store POS checkout with server-calculated pricing & automated FEFO batch allocation',
        tags: ['Admin POS'],
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['items', 'payment_method'],
                properties: [
                    new OA\Property(
                        property: 'items',
                        type: 'array',
                        items: new OA\Items(
                            type: 'object',
                            required: ['product_id', 'quantity'],
                            properties: [
                                new OA\Property(property: 'product_id', type: 'integer', example: 1),
                                new OA\Property(property: 'quantity', type: 'integer', example: 2),
                            ]
                        )
                    ),
                    new OA\Property(property: 'payment_method', type: 'string', example: 'Cash'),
                    new OA\Property(property: 'received_amount', type: 'number', example: 5000.00),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'POS sale recorded with receipt number and FEFO batch deductions'),
            new OA\Response(response: 403, description: 'Forbidden — requires orders.manage permission'),
            new OA\Response(response: 422, description: 'Validation error or insufficient stock')
        ]
    )]
    public function checkout(Request $request, \App\Actions\AllocateFefoStockAction $allocateFefoStock)
    {
        $validator = Validator::make($request->all(), [
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|exists:products,id',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.isGift' => 'nullable|boolean',
            'items.*.is_gift' => 'nullable|boolean',
            'items.*.parent_id' => 'nullable|integer',
            'payment_method' => 'required|string',
            'received_amount' => 'nullable|numeric|min:0',
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => 'error', 'errors' => $validator->errors()], 422);
        }

        // Separate paid items from client gift rows — never trust client-supplied prices or unentitled gifts
        $regularQuantities = [];
        $requestedGifts = [];
        $clientSentGiftFlags = false;

        foreach ($request->items as $rawItem) {
            if (array_key_exists('isGift', $rawItem) || array_key_exists('is_gift', $rawItem)) {
                $clientSentGiftFlags = true;
            }
            $isGiftRow = !empty($rawItem['isGift']) || !empty($rawItem['is_gift']);
            $pid = (int) $rawItem['product_id'];
            $qty = (int) $rawItem['quantity'];

            if ($isGiftRow) {
                $parentKey = isset($rawItem['parent_id']) ? ((int) $rawItem['parent_id'] . ':' . $pid) : ('any:' . $pid);
                $requestedGifts[$parentKey] = ($requestedGifts[$parentKey] ?? 0) + $qty;
            } else {
                $regularQuantities[$pid] = ($regularQuantities[$pid] ?? 0) + $qty;
            }
        }

        if (empty($regularQuantities)) {
            return response()->json([
                'status' => 'error',
                'message' => 'At least one paid item is required to complete checkout.'
            ], 422);
        }

        DB::beginTransaction();
        try {
            $stockErrors = [];
            $itemsToCreate = [];

            // --- Race Condition Prevention: Pessimistic Locking ---
            $paidProductIds = collect(array_keys($regularQuantities))->values();
            $giftProductIds = \App\Models\PromotionProduct::whereIn('product_id', $paidProductIds)
                ->join('promotions', 'promotion_products.promotion_id', '=', 'promotions.id')
                ->where('promotions.is_active', true)
                ->where('promotions.start_date', '<=', now())
                ->where('promotions.end_date', '>=', now())
                ->whereNotNull('promotions.gift_product_id')
                ->pluck('promotions.gift_product_id');

            $allProductIds = $paidProductIds->concat($giftProductIds)->map(fn($id) => (int) $id)->unique()->sort()->values();

            // Lock all involved products in sorted ID order and load active promotions
            $products = Product::with([
                'latestMovement',
                'promotions' => function ($q) {
                    $q->where('is_active', true)
                      ->where('start_date', '<=', now())
                      ->where('end_date', '>=', now());
                }
            ])->whereIn('id', $allProductIds)->lockForUpdate()->get()->keyBy('id');

            // --- Server-Side Price, Promotion, and Total Calculation ---
            $computedLines = [];
            $paidSubtotal = 0.0;
            $itemDiscountTotal = 0.0;
            $giftDiscountValue = 0.0;
            $hasItemLevelPromo = false;

            foreach ($regularQuantities as $productId => $qty) {
                $product = $products->get($productId);
                if (!$product) {
                    $stockErrors[] = "Product ID {$productId} not found.";
                    continue;
                }

                $originalPrice = (float) $product->getEffectivePrice();
                $finalUnitPrice = $originalPrice;
                $promo = $product->promotions->first();

                if ($promo) {
                    if ($promo->type === 'percentage') {
                        $unitDiscount = $originalPrice * ((float) $promo->discount_value / 100);
                        if ($promo->max_discount_amount && $unitDiscount > (float) $promo->max_discount_amount) {
                            $unitDiscount = (float) $promo->max_discount_amount;
                        }
                        $finalUnitPrice = max(0.0, $originalPrice - $unitDiscount);
                    } elseif ($promo->type === 'fixed_amount') {
                        $finalUnitPrice = max(0.0, $originalPrice - (float) $promo->discount_value);
                    }
                }

                if ($finalUnitPrice < $originalPrice) {
                    $hasItemLevelPromo = true;
                    $itemDiscountTotal += ($originalPrice - $finalUnitPrice) * $qty;
                }

                $paidSubtotal += ($finalUnitPrice * $qty);

                $computedLines[] = [
                    'product_id' => $product->id,
                    'quantity' => $qty,
                    'price' => round($finalUnitPrice, 2),
                    'original_price' => round($originalPrice, 2),
                    'is_gift' => false,
                ];

                // Server-verified BOGO / Free Gift entitlement
                if ($promo && in_array($promo->type, ['buy_one_get_one', 'buy_one_get_gift'], true)) {
                    $minQty = max(1, (int) ($promo->min_qty_requirement ?: 1));
                    $giftQtyPerSet = (int) ($promo->gift_qty ?: ($promo->type === 'buy_one_get_one' ? 1 : 0));

                    if ($qty >= $minQty && $giftQtyPerSet > 0) {
                        $maxGiftQty = intdiv($qty, $minQty) * $giftQtyPerSet;
                        $giftProdId = $promo->type === 'buy_one_get_one' ? $product->id : (int) $promo->gift_product_id;
                        $giftProduct = $giftProdId ? $products->get($giftProdId) : null;

                        if ($giftProduct && $maxGiftQty > 0) {
                            if ($clientSentGiftFlags) {
                                $clientReq = $requestedGifts["{$product->id}:{$giftProdId}"] ?? $requestedGifts["any:{$giftProdId}"] ?? 0;
                                $desiredGiftQty = min($clientReq, $maxGiftQty);
                            } else {
                                $desiredGiftQty = $maxGiftQty;
                            }

                            if ($desiredGiftQty > 0) {
                                $giftOriginalPrice = (float) $giftProduct->getEffectivePrice();
                                $hasItemLevelPromo = true;
                                $giftDiscountValue += ($giftOriginalPrice * $desiredGiftQty);

                                $computedLines[] = [
                                    'product_id' => $giftProduct->id,
                                    'quantity' => $desiredGiftQty,
                                    'price' => 0.0,
                                    'original_price' => round($giftOriginalPrice, 2),
                                    'is_gift' => true,
                                ];
                            }
                        }
                    }
                }
            }

            // Re-verify stock via FEFO inside the transaction lock (tracking batch reservations across paid + BOGO/gift lines)
            $reservedByBatch = [];
            foreach ($computedLines as $line) {
                $product = $products->get($line['product_id']);
                if (!$product) {
                    $stockErrors[] = "Product ID {$line['product_id']} not found.";
                    continue;
                }

                $allocation = $allocateFefoStock->execute($product, $line['quantity'], $reservedByBatch);

                if ($allocation['unmet_quantity'] > 0) {
                    $label = !empty($line['is_gift']) ? "{$product->name} (Free Gift)" : $product->name;
                    $stockErrors[] = "{$label} — only {$allocation['available']} unexpired stock remaining, but {$line['quantity']} requested.";
                } else {
                    $itemsToCreate[] = array_merge($line, [
                        'fefo_batches' => $allocation['batches']
                    ]);
                }
            }

            if (!empty($stockErrors)) {
                DB::rollBack();
                return response()->json([
                    'status' => 'error',
                    'message' => 'Insufficient stock for the following items:',
                    'stock_errors' => $stockErrors
                ], 422);
            }

            // Order-level promotion (applies only when no item-level promotion is active)
            $orderDiscount = 0.0;
            if (!$hasItemLevelPromo) {
                $orderPromo = \App\Models\Promotion::where('is_active', true)
                    ->where('promotion_scope', 'order')
                    ->where('start_date', '<=', now())
                    ->where('end_date', '>=', now())
                    ->where('min_order_value', '<=', $paidSubtotal)
                    ->first();

                if ($orderPromo) {
                    $val = (float) $orderPromo->discount_value;
                    if ($orderPromo->type === 'percentage') {
                        $orderDiscount = $paidSubtotal * ($val / 100);
                        if ($orderPromo->max_discount_amount && $orderDiscount > (float) $orderPromo->max_discount_amount) {
                            $orderDiscount = (float) $orderPromo->max_discount_amount;
                        }
                    } elseif ($orderPromo->type === 'fixed_amount') {
                        $orderDiscount = min($paidSubtotal, $val);
                    }
                }
            }

            $grandTotal = max(0.0, round($paidSubtotal - $orderDiscount, 2));
            $totalDiscount = round($itemDiscountTotal + $giftDiscountValue + $orderDiscount, 2);
            $taxAmount = 0.0;

            $isCash = strtolower(trim($request->payment_method)) === 'cash';
            if ($isCash && $request->filled('received_amount') && ((float) $request->received_amount + 0.01) < $grandTotal) {
                DB::rollBack();
                return response()->json([
                    'status' => 'error',
                    'message' => 'Received amount must be greater than or equal to the order total (' . number_format($grandTotal, 2) . ' Ks).'
                ], 422);
            }

            $receivedAmount = $isCash && $request->filled('received_amount')
                ? round((float) $request->received_amount, 2)
                : $grandTotal;
            $changeReturn = max(0.0, round($receivedAmount - $grandTotal, 2));

            // Generate a unique receipt number
            $receiptNumber = 'VCP-' . strtoupper(Str::random(8)) . '-' . time();

            // Create the order using server-calculated amounts only
            $order = Order::create([
                'user_id' => null, // Walk-in customer
                'order_type' => 'walk-in',
                'total_amount' => $grandTotal,
                'discount_amount' => $totalDiscount,
                'tax_amount' => $taxAmount,
                'received_amount' => $receivedAmount,
                'change_return' => $changeReturn,
                'status' => 'completed',
                'deliver_status' => 'delivered',
                'payment_status' => 'paid',
                'receipt_number' => $receiptNumber,
                'cashier_id' => auth()->id(),
            ]);

            foreach ($itemsToCreate as $item) {
                $product = $products->get($item['product_id']);
                $fefoBatches = $item['fefo_batches'] ?? [];
                
                // Fetch the latest purchase price for profitability tracking
                $latestBatch = ProductMovement::where('product_id', $item['product_id'])
                    ->whereIn('movement_type', ['current', 'stored'])
                    ->where('instock_quantity', '>', 0)
                    ->orderBy('movement_date', 'desc')
                    ->first();
                
                $costPrice = $latestBatch ? $latestBatch->purchase_price : 0;

                // 1. Create OrderProduct record with server-verified price and cost tracking
                $op = OrderProduct::create([
                    'order_id' => $order->id,
                    'product_id' => $item['product_id'],
                    'quantity' => $item['quantity'],
                    'price' => $item['price'],
                    'original_price' => $item['original_price'],
                    'purchase_price' => $costPrice,
                    'is_gift' => !empty($item['is_gift']),
                ]);

                // 2. Insert batch consumption mappings (Guarantees database consistency!)
                foreach ($fefoBatches as $b) {
                    DB::table('order_product_batches')->insert([
                        'order_product_id' => $op->id,
                        'product_movement_id' => $b['product_movement_id'],
                        'quantity' => $b['quantity'],
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }

                // 3. Deduct inventory via ProductMovement
                ProductMovement::create([
                    'product_id' => $item['product_id'],
                    'supply_product_id' => null,
                    'movement_type' => 'sold-out',
                    'instock_quantity' => -$item['quantity'],
                    'expired_date' => now()->toDateString(),
                    'sale_price' => $item['price'],
                    'movement_date' => now(),
                    'created_by' => auth()->id(),
                ]);

                // 4. Low Stock Email Alert
                if ($product && $product->minimum_quantity > 0) {
                    $newStock = ProductMovement::where('product_id', $product->id)->sum('instock_quantity');
                    if ($newStock <= $product->minimum_quantity) {
                        try {
                            $adminEmail = env('ADMIN_EMAIL', 'support@vitalcare.com');
                            \Illuminate\Support\Facades\Mail::to($adminEmail)
                                ->send(new \App\Mail\LowStockAlert($product, $newStock));
                            
                            // Real-time WebSocket Alert
                            event(new \App\Events\LowStockAlert($product));
                        } catch (\Exception $e) {
                            \Illuminate\Support\Facades\Log::error("Failed to send low stock email: " . $e->getMessage());
                        }
                    }
                }
            }

            DB::commit();

            // Real-time WebSocket Alert for New Order
            event(new \App\Events\NewOrderAlert($order->load('orderProducts.product')));

            return response()->json([
                'status' => 'success',
                'message' => 'Checkout completed successfully',
                'order' => $order->load('orderProducts.product')
            ], 201);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'status' => 'error',
                'message' => 'Checkout failed: ' . $e->getMessage()
            ], 500);
        }
    }
}
