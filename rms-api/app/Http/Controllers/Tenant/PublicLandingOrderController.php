<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Central\Restaurant;
use App\Models\MenuItem;
use App\Models\RestaurantTable;
use App\Services\OrderService;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

class PublicLandingOrderController extends Controller
{
    public function store(
        Request $request,
        string $tenantKey,
        TenantConnectionManager $connectionManager,
        OrderService $orderService,
    ): JsonResponse {
        $restaurant = Restaurant::on('central')
            ->with('tenantDatabase')
            ->where('tenant_key', strtolower(trim($tenantKey)))
            ->first();

        if (
            ! $restaurant
            || $restaurant->status !== 'active'
            || ! $restaurant->tenantDatabase
            || $restaurant->tenantDatabase->status !== 'active'
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Restaurant is not available for online orders.',
                'data' => null,
            ], 404);
        }

        try {
            $connectionManager->connect($restaurant);

            $data = Validator::make($request->all(), [
                'customer_name' => ['required', 'string', 'min:2', 'max:150'],
                'customer_phone' => ['required', 'string', 'min:7', 'max:30'],
                'customer_email' => ['nullable', 'email:rfc', 'max:190'],
                'date_of_birth' => ['nullable', 'date', 'before_or_equal:today'],
                'restaurant_table_id' => ['nullable', 'integer', 'exists:restaurant_tables,id'],
                'order_note' => ['nullable', 'string', 'max:2000'],
                'items' => ['required', 'array', 'min:1', 'max:30'],
                'items.*.menu_item_id' => ['required', 'integer', 'exists:menu_items,id'],
                'items.*.menu_item_variant_id' => ['nullable', 'integer', 'exists:menu_item_variants,id'],
                'items.*.quantity' => ['required', 'integer', 'min:1', 'max:99'],
            ])->validate();

            $itemIds = collect($data['items'])->pluck('menu_item_id')->unique()->values();
            $availableItemCount = MenuItem::query()
                ->whereIn('id', $itemIds)
                ->where('is_available', true)
                ->whereHas('category', fn ($query) => $query->where('is_available', true))
                ->count();
            if ($availableItemCount !== $itemIds->count()) {
                throw ValidationException::withMessages([
                    'items' => ['One or more selected menu items are no longer available.'],
                ]);
            }
            $tableId = $data['restaurant_table_id'] ?? null;
            $order = DB::transaction(function () use ($data, $tableId, $orderService) {
                if ($tableId && ! RestaurantTable::availableNow()->lockForUpdate()->whereKey($tableId)->exists()) {
                    throw ValidationException::withMessages([
                        'restaurant_table_id' => ['That table is no longer available. Please choose another table or continue as a walk-in.'],
                    ]);
                }

                $payload = [
                    ...$data,
                    'restaurant_table_id' => $tableId,
                    'fulfillment_type' => $tableId ? 'dine_in' : 'takeaway',
                    'reservation_id' => null,
                    'merged_table_ids' => [],
                    'discount_amount' => 0,
                    'paid_amount' => 0,
                    'items' => array_map(static fn (array $item): array => [
                        'menu_item_id' => (int) $item['menu_item_id'],
                        'menu_item_variant_id' => isset($item['menu_item_variant_id']) ? (int) $item['menu_item_variant_id'] : null,
                        'quantity' => (int) $item['quantity'],
                        'addon_ids' => [],
                    ], $data['items']),
                ];

                return $orderService->createOrder($payload, null);
            });

            return response()->json([
                'success' => true,
                'message' => 'Your order has been placed.',
                'data' => [
                    'id' => $order->id,
                    'order_number' => $order->order_number,
                    'total_amount' => (float) $order->total_amount,
                    'payment_status' => $order->payment_status,
                    'status' => $order->status,
                ],
            ], 201);
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            report($exception);

            return response()->json([
                'success' => false,
                'message' => 'We could not place your order. Please try again.',
                'data' => null,
            ], 500);
        } finally {
            $connectionManager->disconnect();
        }
    }
}