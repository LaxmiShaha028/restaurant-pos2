<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\CancelOrderRequest;
use App\Http\Requests\Api\OrderIndexRequest;
use App\Http\Requests\Api\StoreOrderRequest;
use App\Http\Requests\Api\UpdateOrderStatusRequest;
use App\Http\Resources\OrderResource;
use App\Mail\WebsiteOrderDecisionMail;
use App\Models\Order;
use App\Models\Central\PaymentMethod as CentralPaymentMethod;
use App\Services\OrderService;
use App\Services\OfferService;
use App\Models\Customer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Throwable;
use App\Traits\HasAuditLog;
use App\Models\RestaurantTable;
use App\Models\MenuItem;
use App\Models\AddOn;
use App\Models\MenuCategory;
use App\Http\Requests\Api\UpdateOrderRequest;

class OrderController extends Controller
{

    use HasAuditLog;
    public function __construct(
        private readonly OrderService $orderService
    ) {
    }

    public function createOptions(): JsonResponse
{
    /*
    |--------------------------------------------------------------------------
    | Available Tables
    |--------------------------------------------------------------------------
    */

    $floorTables = RestaurantTable::query()
        ->with('mergedTables')
        ->orderBy('table_name')
        ->get();

    $tables = collect();
    $mergeTables = collect();
    $mergeGroupAvailability = [];

    foreach ($floorTables as $table) {
        if ($table->merged_with_id !== null) {
            continue;
        }

        $children = $table->mergedTables;
        if ($children->isEmpty()) {
            if ($table->status === RestaurantTable::STATUS_AVAILABLE) {
                $tables->push($table);
                $mergeTables->push($table);
            }
            continue;
        }

        $group = collect([$table])->concat($children)->values();
        $groupIsFree = $group->every(function (RestaurantTable $member): bool {
            return in_array($member->status, [
                    RestaurantTable::STATUS_AVAILABLE,
                    RestaurantTable::STATUS_OCCUPIED,
                ], true)
                && !$member->activeOrders()->exists();
        });
        $mergeGroupAvailability[(int) $table->id] = $groupIsFree;

        if (!$groupIsFree) {
            continue;
        }

        $memberIds = $children->pluck('id')->map(fn ($id) => (int) $id)->values();
        $memberNames = $children->pluck('table_name')->values();
        $totalCapacity = (int) $group->sum('capacity');

        $table->setAttribute('is_merged', true);
        $table->setAttribute('is_merge_master', true);
        $table->setAttribute('merged_table_ids', $memberIds);
        $table->setAttribute('merged_table_names', $memberNames);
        $table->setAttribute('merged_table_members', $children->map(fn (RestaurantTable $child) => [
            'id' => (int) $child->id,
            'table_name' => $child->table_name,
            'capacity' => (int) $child->capacity,
            'section' => $child->section,
        ])->values());
        $table->setAttribute('merged_total_capacity', $totalCapacity);
        $tables->push($table);
    }

    $posTables = $floorTables->filter(function (RestaurantTable $table): bool {
        return $table->merged_with_id !== null
            || $table->mergedTables->isNotEmpty()
            || $table->status === RestaurantTable::STATUS_AVAILABLE;
    })->values();

    foreach ($posTables as $table) {
        if ($table->merged_with_id !== null) {
            $master = $floorTables->firstWhere('id', (int) $table->merged_with_id);
            $table->setAttribute('is_merged', true);
            $table->setAttribute('is_merge_child', true);
            $table->setAttribute('merge_master_id', (int) $table->merged_with_id);
            $table->setAttribute('merged_with_table_name', $master?->table_name ?? 'the master table');
            $table->setAttribute('can_order', false);
            continue;
        }

        $children = $table->mergedTables;
        if ($children->isNotEmpty()) {
            $group = collect([$table])->concat($children)->values();
            $table->setAttribute('is_merged', true);
            $table->setAttribute('is_merge_master', true);
            $table->setAttribute('merged_table_ids', $children->pluck('id')->map(fn ($id) => (int) $id)->values());
            $table->setAttribute('merged_table_names', $children->pluck('table_name')->values());
            $table->setAttribute('merged_total_capacity', (int) $group->sum('capacity'));
            $table->setAttribute('can_order', (bool) ($mergeGroupAvailability[(int) $table->id] ?? false));
            continue;
        }

        $table->setAttribute('can_order', true);
    }


    /*
    |--------------------------------------------------------------------------
    | Available Menu Categories
    |--------------------------------------------------------------------------
    */

    $categories = MenuCategory::query()
        ->available()
        ->ordered()
        ->get([
            'id',
            'category_name',
            'description',
            'display_order',
            'is_available',
        ]);


    /*
    |--------------------------------------------------------------------------
    | Menu Items With Variants
    |--------------------------------------------------------------------------
    */

    $menuItems = MenuItem::query()
        ->available()
        ->with([
            'category',
            'variants',
            'addOns',
        ])
        ->orderBy(
            'menu_name'
        )
        ->get();


    /*
    |--------------------------------------------------------------------------
    | All Addons
    |--------------------------------------------------------------------------
    */

    $addons = AddOn::query()
        ->available()
        ->orderBy(
            'add_on_name'
        )
        ->get([
            'id',
            'add_on_name',
            'price',
        ]);


    /*
    |--------------------------------------------------------------------------
    | Logged In User
    |--------------------------------------------------------------------------
    */

    $user = auth()->user();


    /*
    |--------------------------------------------------------------------------
    | Response
    |--------------------------------------------------------------------------
    */

    return response()->json([

        'success' => true,

        'data' => [

            /*
            |--------------------------------------------------------------------------
            | Tables
            |--------------------------------------------------------------------------
            */

            'tables' => $tables,

            'merge_tables' => $mergeTables->unique('id')->values(),

            'pos_tables' => $posTables,


            /*
            |--------------------------------------------------------------------------
            | Categories
            |--------------------------------------------------------------------------
            */

            'categories' => $categories,


            /*
            |--------------------------------------------------------------------------
            | Menu Items
            |--------------------------------------------------------------------------
            */

            'menu_items' => $menuItems,


            /*
            |--------------------------------------------------------------------------
            | Addons
            |--------------------------------------------------------------------------
            */

            'addons' => $addons,


            /*
            |--------------------------------------------------------------------------
            | Waiter
            |--------------------------------------------------------------------------
            */

            'waiter' => [

                'id' => $user?->id,

                'name' => $user?->name,

            ],

        ],

    ]);
}

    public function index(
        OrderIndexRequest $request
    ): JsonResponse {
        $filters = $request->validated();

        $baseQuery = Order::query()
            ->with([
    'customer',
    'reservation',
    'primaryTable',
    'tables',
    'items.addons',
]);

        if (($filters['order_source'] ?? null) === 'website') {
            $baseQuery->where('is_website_review_pending', true);
        } elseif (($filters['order_source'] ?? null) === 'pos') {
            $baseQuery->where(function (Builder $query): void {
                $query->whereNull('order_source')->orWhere('order_source', '!=', 'website');
            });
        }

        $this->applyFilters(
            query: $baseQuery,
            filters: $filters
        );

        $orders = $baseQuery
            ->orderBy(
                'created_at',
                $filters['sort_direction'] ?? 'desc'
            )
            ->paginate(
                (int) ($filters['per_page'] ?? 10)
            )
            ->withQueryString();

        $summaryQuery = Order::query();

        /*
         * Summary cards-এ status filter apply করছি না,
         * যাতে সব status-এর count একসঙ্গে দেখা যায়।
         */
        $summaryFilters = $filters;
        unset($summaryFilters['order_source']);

        unset(
            $summaryFilters['status'],
            $summaryFilters['payment_status'],
            $summaryFilters['payment_method'],
            $summaryFilters['per_page'],
            $summaryFilters['page'],
            $summaryFilters['sort_direction']
        );

        $this->applyFilters(
            query: $summaryQuery,
            filters: $summaryFilters
        );

        $summary = [
            'total_orders' =>
                (clone $summaryQuery)->count(),

            'pending_orders' =>
                (clone $summaryQuery)
                    ->where(
                        'status',
                        Order::STATUS_PENDING
                    )
                    ->count(),

            'kitchen_active' =>
                (clone $summaryQuery)
                    ->whereIn(
                        'status',
                        [
                            Order::STATUS_PREPARING,
                            Order::STATUS_READY,
                        ]
                    )
                    ->count(),

            'served_orders' =>
                (clone $summaryQuery)
                    ->where(
                        'status',
                        Order::STATUS_SERVED
                    )
                    ->count(),

            'completed_orders' =>
                (clone $summaryQuery)
                    ->where(
                        'status',
                        Order::STATUS_COMPLETED
                    )
                    ->count(),

            'canceled_orders' =>
                (clone $summaryQuery)
                    ->where(
                        'status',
                        Order::STATUS_CANCELED
                    )
                    ->count(),

            'total_sales' =>
                (float) (clone $summaryQuery)
                    ->where(
                        'status',
                        Order::STATUS_COMPLETED
                    )
                    ->sum('total_amount'),

            'paid_amount' =>
                (float) (clone $summaryQuery)
                    ->sum('paid_amount'),

            'due_amount' =>
                (float) (clone $summaryQuery)
                    ->whereNotIn(
                        'status',
                        [
                            Order::STATUS_CANCELED,
                        ]
                    )
                    ->sum('due_amount'),
        ];

        return response()->json([
            'success' => true,
            'message' => 'Orders loaded successfully.',

            'data' => OrderResource::collection(
                $orders->getCollection()
            ),

            'summary' => [
                ...$summary,

                'total_sales_formatted' =>
                    '৳ '.number_format(
                        $summary['total_sales'],
                        2
                    ),

                'paid_amount_formatted' =>
                    '৳ '.number_format(
                        $summary['paid_amount'],
                        2
                    ),

                'due_amount_formatted' =>
                    '৳ '.number_format(
                        $summary['due_amount'],
                        2
                    ),
            ],

            'meta' => [
                'current_page' =>
                    $orders->currentPage(),

                'last_page' =>
                    $orders->lastPage(),

                'per_page' =>
                    $orders->perPage(),

                'total' =>
                    $orders->total(),

                'from' =>
                    $orders->firstItem(),

                'to' =>
                    $orders->lastItem(),
            ],

            'filters' => [
                'statuses' => [
                    [
                        'value' => Order::STATUS_PENDING,
                        'label' => 'Pending',
                    ],
                    [
                        'value' => Order::STATUS_PREPARING,
                        'label' => 'Preparing',
                    ],
                    [
                        'value' => Order::STATUS_READY,
                        'label' => 'Ready',
                    ],
                    [
                        'value' => Order::STATUS_SERVED,
                        'label' => 'Served',
                    ],
                    [
                        'value' => Order::STATUS_COMPLETED,
                        'label' => 'Completed',
                    ],
                    [
                        'value' => Order::STATUS_CANCELED,
                        'label' => 'Canceled',
                    ],
                ],

                'payment_statuses' => [
                    [
                        'value' => Order::PAYMENT_DUE,
                        'label' => 'Due',
                    ],
                    [
                        'value' =>
                            Order::PAYMENT_PARTIALLY_PAID,

                        'label' => 'Partially Paid',
                    ],
                    [
                        'value' => Order::PAYMENT_PAID,
                        'label' => 'Paid',
                    ],
                ],

                'payment_methods' => array_merge([
                    [
                        'value' => Order::METHOD_CASH,
                        'label' => 'Cash',
                    ],
                    [
                        'value' => Order::METHOD_CARD,
                        'label' => 'Card',
                    ],
                    [
                        'value' => Order::METHOD_BKASH,
                        'label' => 'bKash',
                    ],
                    [
                        'value' => Order::METHOD_NAGAD,
                        'label' => 'Nagad',
                    ],
                    [
                        'value' =>
                            Order::METHOD_BANK_TRANSFER,

                        'label' => 'Bank Transfer',
                    ],
                    [
                        'value' => Order::METHOD_MIXED,
                        'label' => 'Mixed Payment',
                    ],
                ], CentralPaymentMethod::on('central')->where('code', 'stripe')->where('status', true)->exists()
                    ? [[
                        'value' => Order::METHOD_STRIPE,
                        'label' => 'Stripe',
                    ]]
                    : []),
            ],
        ]);
    }
    public function show(
    Order $order
): JsonResponse {

    $order->load([
        'customer',
        'primaryTable',
        'tables',
        'items',
        'payments',
        'creator',
    ]);

    return response()->json([
        'success' => true,

        'message' =>
            'Order loaded successfully.',

        'data' =>
            new OrderResource($order),

        'errors' => null,
    ]);
}
public function editOptions(
    Order $order
): JsonResponse {
    try {

        /*
        |--------------------------------------------------------------------------
        | Load edit options
        |--------------------------------------------------------------------------
        */

        $data = $this->orderService
            ->getEditOptions(
                order: $order,
                userId: request()->user()?->id
            );


        /*
        |--------------------------------------------------------------------------
        | Response
        |--------------------------------------------------------------------------
        */

        return response()->json([
            'success' => true,

            'message' =>
                'Order edit information loaded successfully.',

            'data' => [

                /*
                |--------------------------------------------------------------------------
                | Existing Order
                |--------------------------------------------------------------------------
                */

                'order' =>
                    new OrderResource(
                        $data['order']
                    ),


                /*
                |--------------------------------------------------------------------------
                | Tables
                |--------------------------------------------------------------------------
                */

                'tables' =>
                    $data['tables'],

                'merge_tables' =>
                    $data['merge_tables'],


                /*
                |--------------------------------------------------------------------------
                | Categories
                |--------------------------------------------------------------------------
                */

                'categories' =>
                    $data['categories'],


                /*
                |--------------------------------------------------------------------------
                | Menu Items
                |--------------------------------------------------------------------------
                */

                'menu_items' =>
                    $data['menu_items'],


                /*
                |--------------------------------------------------------------------------
                | Add-ons
                |--------------------------------------------------------------------------
                */

                'addons' =>
                    $data['addons'],


                /*
                |--------------------------------------------------------------------------
                | Statuses
                |--------------------------------------------------------------------------
                */

                'statuses' =>
                    $data['statuses'],


                /*
                |--------------------------------------------------------------------------
                | Waiter
                |--------------------------------------------------------------------------
                */

                'waiter' =>
                    $data['waiter'],
            ],
        ]);

    } catch (
        ValidationException $exception
    ) {

        throw $exception;

    } catch (
        Throwable $throwable
    ) {

        report(
            $throwable
        );

        return response()->json([
            'success' => false,

            'message' =>
                app()->isLocal()
                    ? $throwable->getMessage()
                    : 'Unable to load the order edit information.',
        ], 500);
    }
}

    public function store(
        StoreOrderRequest $request
    ): JsonResponse {
        if (strtolower((string) $request->validated('payment_method')) === 'stripe') {
            throw ValidationException::withMessages([
                'payment_method' => ['Stripe payments must be confirmed through Stripe Checkout.'],
            ]);
        }
        try {
            $order = $this->orderService->createOrder(
                data: $request->validated(),
                userId: $request->user()?->id
            );
            $this->audit(

    'orders',

    'created',

    $order,

    null,

    $order->toArray(),

    'Created order #'.$order->id

);

            return response()->json([
                'success' => true,
                'message' => 'Order created successfully.',
                'data' => new OrderResource($order),
            ], 201);
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable $throwable) {
            report($throwable);

            return response()->json([
                'success' => false,

                'message' => app()->isLocal()
                    ? $throwable->getMessage()
                    : 'Unable to create the order.',
            ], 500);
        }
    }

    public function discountPreview(Request $request, OfferService $offerService): JsonResponse
    {
        $data = $request->validate([
            'subtotal' => ['required', 'numeric', 'min:0'],
            'manual_discount' => ['nullable', 'numeric', 'min:0'],
            'customer_id' => ['nullable', 'integer', 'exists:customers,id'],
            'date_of_birth' => ['nullable', 'date', 'before_or_equal:today'],
            'exclude_order_id' => ['nullable', 'integer', 'exists:orders,id'],
        ]);

        $subtotal = round((float) $data['subtotal'], 2);
        $manualDiscount = min($subtotal, round((float) ($data['manual_discount'] ?? 0), 2));
        $customer = isset($data['customer_id'])
            ? Customer::query()->find((int) $data['customer_id'])
            : (!empty($data['date_of_birth'])
                ? new Customer(['date_of_birth' => $data['date_of_birth']])
                : null);
        if ($customer && !empty($data['date_of_birth'])) {
            $customer->date_of_birth = $data['date_of_birth'];
        }
        $promotion = $offerService->bestForOrder(
            $subtotal,
            $customer,
            isset($data['exclude_order_id']) ? (int) $data['exclude_order_id'] : null,
        );

        if ($promotion && $promotion['discount_amount'] >= $manualDiscount && $promotion['discount_amount'] > 0) {
            $offer = $promotion['offer'];

            return response()->json([
                'success' => true,
                'data' => [
                    'offer_id' => (int) $offer->id,
                    'offer_name' => $offer->name,
                    'discount_type' => $offer->discount_type,
                    'discount_value' => (float) $offer->discount_value,
                    'offer_discount_amount' => (float) $promotion['discount_amount'],
                    'discount_amount' => (float) $promotion['discount_amount'],
                    'manual_discount_amount' => $manualDiscount,
                ],
            ]);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'offer_id' => null,
                'offer_name' => null,
                'discount_type' => null,
                'discount_value' => null,
                'offer_discount_amount' => 0,
                'discount_amount' => $manualDiscount,
                'manual_discount_amount' => $manualDiscount,
                'eligibility_message' => $offerService->customerEligibilityHint($subtotal, $customer),
            ],
        ]);
    }

    public function update(
    UpdateOrderRequest $request,
    Order $order
): JsonResponse {
    $oldData = $order->toArray();
    try {
        $updatedOrder =
            $this->orderService->updateOrder(
                order: $order,
                data: $request->validated(),
                userId: $request->user()?->id
            );
        $this->audit(

    'orders',

    'updated',

    $updatedOrder,

    $oldData,

    $updatedOrder->toArray(),

    'Updated order #'.$updatedOrder->id

);

        return response()->json([
            'success' => true,

            'message' => 'Order updated successfully.',

            'data' => new OrderResource(
                $updatedOrder
            ),
        ]);
    } catch (ValidationException $exception) {
        throw $exception;
    } catch (Throwable $throwable) {

        report($throwable);

        return response()->json([
            'success' => false,

            'message' => app()->isLocal()
                ? $throwable->getMessage()
                : 'Unable to update the order.',
        ], 500);
    }
}

    public function updateStatus(
        UpdateOrderStatusRequest $request,
        Order $order
    ): JsonResponse {
        $oldStatus = $order->status;
        $updatedOrder =
            $this->orderService->updateStatus(
                order: $order,
                newStatus: $request->validated('status')
            );
        $this->audit(

    'orders',

    'status_changed',

    $updatedOrder,

    [
        'status'=>$oldStatus
    ],

    [
        'status'=>$updatedOrder->status
    ],

    'Changed order status #'.$updatedOrder->id

);
        return response()->json([
            'success' => true,
            'message' => 'Order status updated successfully.',
            'data' => new OrderResource($updatedOrder),
        ]);
    }

    public function cancel(
        CancelOrderRequest $request,
        Order $order
    ): JsonResponse {
        $oldData = $order->toArray();
        $canceledOrder =
            $this->orderService->cancelOrder(
                order: $order,

                reason: $request->validated(
                    'cancellation_reason'
                )
            );
        $this->audit(

    'orders',

    'cancelled',

    $canceledOrder,

    $oldData,

    $canceledOrder->toArray(),

    'Cancelled order #'.$canceledOrder->id

);

        return response()->json([
            'success' => true,
            'message' => 'Order canceled successfully.',
            'data' => new OrderResource($canceledOrder),
        ]);
    }

    public function reviewWebsiteOrder(Request $request, Order $order): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', 'in:accept,reject'],
            'reason' => ['required_if:decision,reject', 'nullable', 'string', 'min:3', 'max:1000'],
        ]);
        $updatedOrder = $this->orderService->reviewWebsiteOrder(
            $order,
            $data['decision'],
            $data['reason'] ?? null,
            (int) $request->user()->id,
        );
        $this->audit('orders', $data['decision'] === 'accept' ? 'website_order_accepted' : 'website_order_rejected', $updatedOrder, null, ['status' => $updatedOrder->status], 'Website order '.$data['decision'].' #'.$updatedOrder->id);
        $updatedOrder->loadMissing(['customer', 'items.addons']);
        $customerEmail = $updatedOrder->customer_email ?: $updatedOrder->customer?->email;
        $emailSent = false;
        if ($customerEmail) {
            try {
                $mailable = new WebsiteOrderDecisionMail(
                    $updatedOrder,
                    $data['decision'],
                    $data['reason'] ?? null,
                    $request->attributes->get('tenant')?->name,
                );

                $sendGridApiKey = config('services.sendgrid.api_key');
                if ($sendGridApiKey) {
                    $fromAddress = config('mail.from.address');
                    if (!$fromAddress) {
                        throw new \RuntimeException('MAIL_FROM_ADDRESS is required when using the SendGrid Web API.');
                    }

                    $response = Http::acceptJson()
                        ->withToken($sendGridApiKey)
                        ->post('https://api.sendgrid.com/v3/mail/send', [
                            'personalizations' => [[
                                'to' => [['email' => $customerEmail]],
                            ]],
                            'from' => [
                                'email' => $fromAddress,
                                'name' => config('mail.from.name'),
                            ],
                            'subject' => $mailable->subjectLine(),
                            'content' => [[
                                'type' => 'text/html',
                                'value' => $mailable->render(),
                            ]],
                        ]);

                    if ($response->status() !== 202) {
                        \Illuminate\Support\Facades\Log::error('SendGrid Web API rejected website order email.', [
                            'status' => $response->status(),
                            'response' => $response->json() ?? $response->body(),
                            'order_id' => $updatedOrder->id,
                        ]);
                        throw new \RuntimeException('SendGrid rejected the email request with HTTP '.$response->status().'.');
                    }
                    $emailSent = true;
                } elseif (config('mail.default') === 'smtp') {
                    Mail::to($customerEmail)->send($mailable);
                    $emailSent = true;
                } else {
                    throw new \RuntimeException('Configure SENDGRID_API_KEY for Render or MAIL_MAILER=smtp for local Gmail SMTP.');
                }
            } catch (Throwable $exception) {
                report($exception);
                $emailFailure = config('services.sendgrid.api_key')
                    ? 'SendGrid API request failed; check Render logs and SendGrid Email Activity.'
                    : (config('mail.default') === 'smtp'
                        ? 'Gmail SMTP request failed; check the backend log and Gmail security settings.'
                        : 'Configure SENDGRID_API_KEY on Render or Gmail SMTP locally.');
                return response()->json([
                    'success' => true,
                    'message' => 'Order '.($data['decision'] === 'accept' ? 'accepted' : 'rejected').', but the customer email could not be sent. '.$emailFailure,
                    'data' => new OrderResource($updatedOrder),
                    'email_sent' => false,
                ]);
            }
        }
        $message = 'Website order '.($data['decision'] === 'accept' ? 'accepted and sent to kitchen.' : 'rejected.');
        if (!$customerEmail) {
            $message .= ' No customer email address was provided.';
        } else {
            $message .= ' Customer email sent.';
        }
        return response()->json(['success' => true, 'message' => $message, 'data' => new OrderResource($updatedOrder), 'email_sent' => $emailSent]);
    }

    public function complete(
        Order $order
    ): JsonResponse {
        
        $completedOrder =
            $this->orderService->completeOrder(
                $order
            );
        $this->audit(

    'orders',

    'completed',

    $completedOrder,

    null,

    $completedOrder->toArray(),

    'Completed order #'.$completedOrder->id

);

        return response()->json([
            'success' => true,

            'message' =>
                'Order completed successfully. Customer spending and table availability were updated.',

            'data' =>
                new OrderResource($completedOrder),
        ]);
    }

    private function applyFilters(
        Builder $query,
        array $filters
    ): void {
        $query
            ->when(
                $filters['search'] ?? null,
                function (
                    Builder $builder,
                    string $search
                ): void {
                    $builder->search($search);
                }
            )
            ->when(
                $filters['status'] ?? null,
                function (
                    Builder $builder,
                    string $status
                ): void {
                    $builder->where(
                        'status',
                        $status
                    );
                }
            )
            ->when(
                $filters['payment_status'] ?? null,
                function (
                    Builder $builder,
                    string $paymentStatus
                ): void {
                    $builder->where(
                        'payment_status',
                        $paymentStatus
                    );
                }
            )
            ->when(
                $filters['payment_method'] ?? null,
                function (
                    Builder $builder,
                    string $paymentMethod
                ): void {
                    $builder->where(
                        'payment_method',
                        $paymentMethod
                    );
                }
            )
            ->when(
                $filters['date_from'] ?? null,
                function (
                    Builder $builder,
                    string $dateFrom
                ): void {
                    $builder->whereDate(
                        'created_at',
                        '>=',
                        $dateFrom
                    );
                }
            )
            ->when(
                $filters['date_to'] ?? null,
                function (
                    Builder $builder,
                    string $dateTo
                ): void {
                    $builder->whereDate(
                        'created_at',
                        '<=',
                        $dateTo
                    );
                }
            );
    }
}
