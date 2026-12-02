<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Central\Restaurant;
use App\Models\MenuItem;
use App\Models\RestaurantTable;
use App\Models\Central\PaymentMethod;
use App\Services\OrderService;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;
use Stripe\StripeClient;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class PublicLandingOrderController extends Controller
{
    public function startStripeCheckout(
        Request $request,
        string $tenantKey,
        TenantConnectionManager $connectionManager,
        OrderService $orderService,
    ): JsonResponse {
        if (! config('services.stripe.secret') || ! config('services.stripe.key')) {
            return response()->json(['success' => false, 'message' => 'Online card payment is temporarily unavailable. Please choose pay at restaurant.'], 503);
        }
        if (! PaymentMethod::on('central')->where('code', 'stripe')->where('status', true)->exists()) {
            return response()->json(['success' => false, 'message' => 'Online card payment is not enabled for this restaurant. Please choose pay at restaurant.'], 422);
        }
        $restaurant = Restaurant::on('central')->with('tenantDatabase')
            ->where('tenant_key', strtolower(trim($tenantKey)))->first();
        if (! $restaurant || $restaurant->status !== 'active' || ! $restaurant->tenantDatabase || $restaurant->tenantDatabase->status !== 'active') {
            return response()->json(['success' => false, 'message' => 'Restaurant is not available for online orders.'], 404);
        }

        try {
            $connectionManager->connect($restaurant);
            if (! Schema::connection('tenant')->hasTable('order_stripe_checkouts')) {
                return response()->json(['success' => false, 'message' => 'Online checkout is not ready on the server. Please run the latest tenant migrations, then try again.'], 503);
            }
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
            if (MenuItem::query()->whereIn('id', $itemIds)->where('is_available', true)->whereHas('category', fn ($query) => $query->where('is_available', true))->count() !== $itemIds->count()) {
                throw ValidationException::withMessages(['items' => ['One or more selected menu items are no longer available.']]);
            }
            $tableId = $data['restaurant_table_id'] ?? null;
            $order = DB::transaction(function () use ($data, $tableId, $orderService) {
                if ($tableId && ! RestaurantTable::availableNow()->lockForUpdate()->whereKey($tableId)->exists()) {
                    throw ValidationException::withMessages(['restaurant_table_id' => ['That table is no longer available. Please choose another table or continue as a walk-in.']]);
                }
                return $orderService->createOrder([
                    ...$data,
                    'restaurant_table_id' => $tableId,
                    'fulfillment_type' => $tableId ? 'dine_in' : 'takeaway',
                    'reservation_id' => null, 'merged_table_ids' => [], 'discount_amount' => 0, 'paid_amount' => 0,
                    'items' => array_map(static fn (array $item): array => [
                        'menu_item_id' => (int) $item['menu_item_id'],
                        'menu_item_variant_id' => isset($item['menu_item_variant_id']) ? (int) $item['menu_item_variant_id'] : null,
                        'quantity' => (int) $item['quantity'], 'addon_ids' => [],
                    ], $data['items']),
                ], null);
            });
            $amount = round((float) $order->due_amount, 2);
            if ($amount <= 0) throw ValidationException::withMessages(['order' => ['The order total must be greater than zero.']]);
            $currency = strtolower((string) config('app.currency', 'bdt'));
            $origin = rtrim((string) config('app.frontend_url'), '/');
            $return = $origin.'/site/'.rawurlencode($tenantKey);
            $session = (new StripeClient(config('services.stripe.secret')))->checkout->sessions->create([
                'mode' => 'payment', 'customer_email' => $data['customer_email'] ?? null,
                'line_items' => [[ 'quantity' => 1, 'price_data' => [
                    'currency' => $currency,
                    'unit_amount' => (int) round($amount * 100), 'product_data' => ['name' => 'Restaurant order '.$order->order_number],
                ]]],
                'metadata' => ['tenant_order_checkout' => '1', 'tenant_key' => strtolower($tenantKey), 'order_id' => (string) $order->id],
                'success_url' => $return.'?stripe_guest_session={CHECKOUT_SESSION_ID}#guest-order',
                'cancel_url' => $return.'?stripe_guest_cancelled=1#guest-order',
            ]);
            DB::table('order_stripe_checkouts')->insert([
                'checkout_session_id' => $session->id, 'amount' => $amount,
                'currency' => $currency, 'status' => 'pending',
                    'created_by' => null, 'order_id' => $order->id,
                'order_payload' => json_encode(['tenant_key' => strtolower($tenantKey)], JSON_THROW_ON_ERROR),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            return response()->json(['success' => true, 'data' => ['checkout_url' => $session->url]]);
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            report($exception);
            Log::error('Public website Stripe checkout failed.', [
                'tenant_key' => strtolower($tenantKey),
                'exception' => $exception::class,
                'error' => $exception->getMessage(),
            ]);
            $message = app()->isLocal()
                ? 'Unable to start online payment: '.$exception->getMessage()
                : 'Unable to start online payment. Check the API server log for the checkout error.';
            return response()->json(['success' => false, 'message' => $message.' The order may have been saved unpaid; verify Order Management before retrying.'], 502);
        } finally {
            $connectionManager->disconnect();
        }
    }

    public function confirmStripeCheckout(Request $request, string $tenantKey, TenantConnectionManager $connectionManager): JsonResponse
    {
        $data = $request->validate(['session_id' => ['required', 'string', 'max:255']]);
        if (! config('services.stripe.secret')) return response()->json(['success' => false, 'message' => 'Online payment confirmation is unavailable.'], 503);
        $restaurant = Restaurant::on('central')->with('tenantDatabase')->where('tenant_key', strtolower(trim($tenantKey)))->firstOrFail();
        try {
            $connectionManager->connect($restaurant);
            $checkout = DB::table('order_stripe_checkouts')->where('checkout_session_id', $data['session_id'])->whereNull('created_by')->first();
            abort_unless($checkout && $checkout->order_id, 404, 'Payment checkout was not found.');
            abort_unless(strtolower((string) (json_decode((string) $checkout->order_payload, true)['tenant_key'] ?? '')) === strtolower($tenantKey), 404, 'Payment checkout was not found.');
            $session = (new StripeClient(config('services.stripe.secret')))->checkout->sessions->retrieve($checkout->checkout_session_id);
            abort_unless(($session->payment_status ?? null) === 'paid', 422, 'Payment has not been confirmed yet.');
            abort_unless((int) $session->amount_total === (int) round((float) $checkout->amount * 100) && strtolower((string) $session->currency) === strtolower((string) $checkout->currency), 422, 'Payment amount did not match.');
            abort_unless((int) ($session->metadata->order_id ?? 0) === (int) $checkout->order_id && strtolower((string) ($session->metadata->tenant_key ?? '')) === strtolower($tenantKey), 404);
            $order = DB::transaction(function () use ($checkout, $session) {
                $locked = DB::table('order_stripe_checkouts')->where('id', $checkout->id)->lockForUpdate()->first();
                $order = \App\Models\Order::query()->lockForUpdate()->findOrFail($locked->order_id);
                if ($locked->status !== 'paid') {
                    abort_unless($locked->status === 'pending', 422, 'This Stripe checkout cannot be confirmed.');
                    $payment = $order->payments()->create([
                        'amount' => $locked->amount, 'payment_method' => 'stripe',
                        'reference' => (string) ($session->payment_intent ?? $session->id),
                        'note' => 'Website Stripe Checkout payment.', 'received_by' => null,
                    ]);
                    $paid = round((float) $order->paid_amount + (float) $payment->amount, 2);
                    $order->forceFill(['paid_amount' => $paid, 'due_amount' => max(0, round((float) $order->total_amount - $paid, 2)), 'payment_status' => $paid >= (float) $order->total_amount ? 'paid' : 'partially_paid', 'payment_method' => 'stripe', 'payment_reference' => (string) ($payment->reference ?? '')])->save();
                    DB::table('order_stripe_checkouts')->where('id', $locked->id)->update(['status' => 'paid', 'payment_intent_id' => (string) ($session->payment_intent ?? ''), 'updated_at' => now()]);
                }
                return $order->fresh();
            });
            return response()->json(['success' => true, 'data' => ['id' => $order->id, 'order_number' => $order->order_number, 'total_amount' => (float) $order->total_amount, 'payment_status' => $order->payment_status, 'status' => $order->status]]);
        } catch (Throwable $exception) {
            report($exception);
            Log::error('Public website Stripe payment confirmation failed.', [
                'tenant_key' => strtolower($tenantKey),
                'session_id' => $data['session_id'],
                'exception' => $exception::class,
                'error' => $exception->getMessage(),
            ]);
            if ($exception instanceof ValidationException) {
                return response()->json(['success' => false, 'message' => $exception->getMessage()], 422);
            }
            if ($exception instanceof HttpExceptionInterface) {
                return response()->json(['success' => false, 'message' => $exception->getMessage()], $exception->getStatusCode());
            }
            return response()->json(['success' => false, 'message' => 'Payment could not be confirmed. Check the API server log for the error; do not pay again before checking the order.'], 500);
        } finally {
            $connectionManager->disconnect();
        }
    }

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
                    'order_source' => 'website',
                    'customer_date_of_birth' => $data['date_of_birth'] ?? null,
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
                'message' => 'Your order has been sent to the restaurant for confirmation.',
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
