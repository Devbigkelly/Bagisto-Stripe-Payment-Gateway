<?php

namespace DevbigkellyBagisto\Stripe\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Stripe\Checkout\Session as StripeCheckoutSession;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\SignatureVerificationException;
use Stripe\PaymentIntent;
use Stripe\Stripe;
use Stripe\Webhook;
use Webkul\Checkout\Facades\Cart;
use Webkul\Checkout\Repositories\CartRepository;
use Webkul\Sales\Repositories\InvoiceRepository;
use Webkul\Sales\Repositories\OrderRepository;

class StripeController extends Controller
{
    /**
     * Session key storing the active Stripe Checkout binding for the current browser session.
     *
     * @var string
     */
    protected const CHECKOUT_SESSION_KEY = 'stripe_checkout_session';

    /**
     * Session key storing the idempotency attempt nonce for the current checkout attempt.
     *
     * @var string
     */
    protected const CHECKOUT_ATTEMPT_KEY = 'stripe_checkout_attempt';

    /**
     * Stripe zero-decimal ISO 4217 currency codes.
     *
     * @var array
     */
    protected const ZERO_DECIMAL_CURRENCIES = [
        'bif', 'clp', 'djf', 'gnf', 'jpy', 'kmf', 'krw', 'mga',
        'pyg', 'rwf', 'ugx', 'vnd', 'vuv', 'xaf', 'xof', 'xpf',
    ];

    /**
     * Stripe three-decimal ISO 4217 currency codes.
     *
     * @var array
     */
    protected const THREE_DECIMAL_CURRENCIES = [
        'bhd', 'jod', 'kwd', 'omr', 'tnd',
    ];

    /**
     * OrderRepository $orderRepository
     *
     * @var \Webkul\Sales\Repositories\OrderRepository
     */
    protected $orderRepository;

    /**
     * InvoiceRepository $invoiceRepository
     *
     * @var \Webkul\Sales\Repositories\InvoiceRepository
     */
    protected $invoiceRepository;

    /**
     * CartRepository $cartRepository
     *
     * @var \Webkul\Checkout\Repositories\CartRepository
     */
    protected $cartRepository;

    /**
     * Optional OrderTransactionRepository for persisting Stripe payment references.
     *
     * @var object|null
     */
    protected $orderTransactionRepository;

    /**
     * Create a new controller instance.
     *
     * @param  \Webkul\Sales\Repositories\OrderRepository  $orderRepository
     * @param  \Webkul\Sales\Repositories\InvoiceRepository  $invoiceRepository
     * @param  \Webkul\Checkout\Repositories\CartRepository  $cartRepository
     * @param  object|null  $orderTransactionRepository
     * @return void
     */
    public function __construct(
        OrderRepository $orderRepository,
        InvoiceRepository $invoiceRepository,
        CartRepository $cartRepository,
        $orderTransactionRepository = null
    ) {
        $this->orderRepository = $orderRepository;
        $this->invoiceRepository = $invoiceRepository;
        $this->cartRepository = $cartRepository;
        $this->orderTransactionRepository = $orderTransactionRepository;
    }

    /**
     * Redirects to the Stripe Checkout hosted payment page.
     *
     * @return \Illuminate\Http\RedirectResponse
     */
    public function redirect()
    {
        $cart = Cart::getCart();

        if (! $cart || ! $this->isCartEligibleForStripe($cart)) {
            session()->flash('error', 'Unable to initialize Stripe checkout for the current cart.');

            return redirect()->route('shop.checkout.cart.index');
        }

        $apiKey = $this->getStripeApiKey();

        if ($apiKey === null) {
            Log::error('Stripe payment gateway API key is not configured.');
            session()->flash('error', 'Stripe payment gateway is currently unavailable.');

            return redirect()->route('shop.checkout.cart.index');
        }

        $currency = $this->getCartCurrency($cart);
        $expectedAmount = $this->toStripeMinorUnits($this->calculateCartAmount($cart), $currency);

        if ($currency === '' || $expectedAmount <= 0) {
            session()->flash('error', 'Invalid cart total or currency for Stripe payment.');

            return redirect()->route('shop.checkout.cart.index');
        }

        Stripe::setApiKey($apiKey);

        $idempotencyKey = $this->buildCheckoutIdempotencyKey($cart, $expectedAmount, $currency);

        try {
            $checkoutSession = $this->createStripeCheckoutSession([
                'line_items' => [[
                    'price_data' => [
                        'currency'     => $currency,
                        'product_data' => [
                            'name' => 'Stripe Checkout Payment order id - ' . $cart->id,
                        ],
                        'unit_amount'  => $expectedAmount,
                    ],
                    'quantity' => 1,
                ]],
                'payment_method_types' => [
                    'card',
                ],
                'mode'                => 'payment',
                'client_reference_id' => (string) $cart->id,
                'metadata'            => [
                    'cart_id'         => (string) $cart->id,
                    'expected_amount' => (string) $expectedAmount,
                    'currency'        => $currency,
                ],
                'success_url'         => route('stripe.success') . '?session_id={CHECKOUT_SESSION_ID}',
                'cancel_url'          => route('stripe.cancel'),
            ], [
                'idempotency_key' => $idempotencyKey,
            ]);
        } catch (ApiErrorException $e) {
            Log::error('Stripe Checkout Session creation failed.', [
                'cart_id' => $cart->id,
                'error'   => $e->getMessage(),
            ]);

            session()->flash('error', 'Unable to connect to Stripe. Please try again.');

            return redirect()->route('shop.checkout.cart.index');
        }

        session()->put(self::CHECKOUT_SESSION_KEY, [
            'session_id' => (string) $checkoutSession->id,
            'cart_id'    => (string) $cart->id,
            'amount'     => $expectedAmount,
            'currency'   => $currency,
        ]);

        return redirect()->away($checkoutSession->url);
    }

    /**
     * Verifies the Stripe Checkout Session server-side before completing the order.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\RedirectResponse
     */
    public function success(Request $request)
    {
        $sessionId = $request->query('session_id');

        if (! is_string($sessionId) || $sessionId === '' || strpos($sessionId, 'cs_') !== 0) {
            return $this->failCheckout('Missing or invalid Stripe checkout session.');
        }

        $storedSession = session()->get(self::CHECKOUT_SESSION_KEY);

        if (
            ! is_array($storedSession)
            || ! is_string($storedSession['session_id'] ?? null)
            || ! hash_equals($storedSession['session_id'], $sessionId)
            || empty($storedSession['cart_id'])
        ) {
            return $this->failCheckout('Stripe checkout session could not be verified for your session.');
        }

        $apiKey = $this->getStripeApiKey();

        if ($apiKey === null) {
            Log::error('Stripe API key is not configured during success callback.');

            return $this->failCheckout('Stripe payment verification is currently unavailable.');
        }

        $cartId = (string) $storedSession['cart_id'];

        Stripe::setApiKey($apiKey);

        try {
            $checkoutSession = $this->retrieveStripeCheckoutSession($sessionId);
            $verifiedPayment = $this->verifyPaidCheckoutSession($checkoutSession, $cartId);

            if (
                (int) ($storedSession['amount'] ?? 0) !== $verifiedPayment['amount']
                || strtolower((string) ($storedSession['currency'] ?? '')) !== $verifiedPayment['currency']
            ) {
                throw new \RuntimeException('Stripe payment amount or currency does not match initiated checkout session.');
            }

            $order = $this->withCartLock($cartId, function () use ($cartId, $verifiedPayment) {
                $existingOrder = $this->orderRepository->findOneWhere(['cart_id' => $cartId]);

                if ($existingOrder) {
                    $this->assertPaymentMatchesOrder($verifiedPayment, $existingOrder);

                    $activeCart = Cart::getCart();

                    if ($activeCart && (string) $activeCart->id === $cartId) {
                        Cart::deActivateCart();
                    }

                    return $existingOrder;
                }

                $cart = Cart::getCart();

                if (! $cart || (string) $cart->id !== $cartId) {
                    throw new \RuntimeException('Active cart does not match the verified Stripe session.');
                }

                if (! $this->isCartEligibleForStripe($cart)) {
                    throw new \RuntimeException('Cart is no longer eligible for Stripe order fulfillment.');
                }

                $this->assertPaymentMatchesCart($verifiedPayment, $cart);

                $order = $this->createPaidOrder($cart, $verifiedPayment);

                Cart::deActivateCart();

                return $order;
            });
        } catch (ApiErrorException $e) {
            Log::error('Stripe API error during checkout verification.', [
                'session_id' => $sessionId,
                'cart_id'    => $cartId,
                'error'      => $e->getMessage(),
            ]);

            return $this->failCheckout('Unable to verify Stripe payment. Please contact support if you were charged.');
        } catch (\RuntimeException $e) {
            Log::warning('Stripe payment verification failed on success redirect.', [
                'session_id' => $sessionId,
                'cart_id'    => $cartId,
                'reason'     => $e->getMessage(),
            ]);

            return $this->failCheckout('Stripe payment has not been verified.');
        }

        session()->forget(self::CHECKOUT_SESSION_KEY);
        session()->forget(self::CHECKOUT_ATTEMPT_KEY);
        session()->flash('order', $order);
        session()->flash('order_id', $order->id);

        return redirect()->route($this->resolveCheckoutSuccessRoute());
    }

    /**
     * Handles signed Stripe webhook events (checkout.session.completed / async_payment_succeeded / etc.).
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function webhook(Request $request)
    {
        $webhookSecret = $this->getStripeWebhookSecret();

        if ($webhookSecret === null) {
            Log::error('Stripe webhook received, but stripe_webhook_secret is not configured.');

            return response()->json(['error' => 'Stripe webhook secret is not configured.'], 500);
        }

        $apiKey = $this->getStripeApiKey();

        if ($apiKey === null) {
            Log::error('Stripe webhook received, but stripe_api_key is not configured.');

            return response()->json(['error' => 'Stripe API key is not configured.'], 500);
        }

        $payload = $request->getContent();
        $sigHeader = (string) $request->header('Stripe-Signature', '');

        if ($sigHeader === '') {
            return response()->json(['error' => 'Missing Stripe signature header.'], 400);
        }

        try {
            $event = $this->constructWebhookEvent($payload, $sigHeader, $webhookSecret);
        } catch (\UnexpectedValueException $e) {
            Log::warning('Invalid Stripe webhook payload.', ['error' => $e->getMessage()]);

            return response()->json(['error' => 'Invalid payload.'], 400);
        } catch (SignatureVerificationException $e) {
            Log::warning('Invalid Stripe webhook signature.', ['error' => $e->getMessage()]);

            return response()->json(['error' => 'Invalid signature.'], 400);
        }

        if (in_array($event->type, ['checkout.session.expired', 'checkout.session.async_payment_failed'], true)) {
            $failedSession = $event->data->object ?? null;

            Log::warning('Stripe checkout session did not complete.', [
                'event_type' => $event->type,
                'session_id' => is_object($failedSession) ? ($failedSession->id ?? null) : null,
                'cart_id'    => is_object($failedSession) ? ($failedSession->client_reference_id ?? null) : null,
            ]);

            return response()->json(['received' => true], 200);
        }

        if ($event->type === 'charge.refunded') {
            $charge = $event->data->object ?? null;

            Log::info('Stripe charge refund webhook received.', [
                'charge_id'         => is_object($charge) ? ($charge->id ?? null) : null,
                'payment_intent_id' => is_object($charge) ? ($charge->payment_intent ?? null) : null,
                'amount_refunded'   => is_object($charge) ? ($charge->amount_refunded ?? null) : null,
            ]);

            return response()->json(['received' => true], 200);
        }

        if (! in_array($event->type, ['checkout.session.completed', 'checkout.session.async_payment_succeeded'], true)) {
            return response()->json(['received' => true], 200);
        }

        $eventSession = $event->data->object ?? null;
        $sessionId = is_object($eventSession) ? ($eventSession->id ?? null) : null;

        if (! is_string($sessionId) || $sessionId === '' || strpos($sessionId, 'cs_') !== 0) {
            return response()->json(['error' => 'Invalid checkout session in webhook event.'], 400);
        }

        Stripe::setApiKey($apiKey);

        try {
            $checkoutSession = $this->retrieveStripeCheckoutSession($sessionId);

            if (
                ($checkoutSession->mode ?? null) !== 'payment'
                || ($checkoutSession->status ?? null) !== 'complete'
                || ($checkoutSession->payment_status ?? null) !== 'paid'
            ) {
                return response()->json(['received' => true, 'status' => 'payment_not_completed'], 200);
            }

            $clientRef = trim((string) ($checkoutSession->client_reference_id ?? ''));
            $metaCartId = trim((string) ($this->extractMetadataValue($checkoutSession, 'cart_id') ?? ''));

            if ($clientRef === '' || $metaCartId === '' || ! hash_equals($clientRef, $metaCartId)) {
                Log::warning('Stripe webhook checkout session missing valid cart binding.', [
                    'session_id' => $sessionId,
                ]);

                return response()->json(['error' => 'Checkout session is not bound to a valid cart.'], 400);
            }

            $cartId = $clientRef;
            $verifiedPayment = $this->verifyPaidCheckoutSession($checkoutSession, $cartId);

            $result = $this->withCartLock($cartId, function () use ($cartId, $verifiedPayment) {
                $existingOrder = $this->orderRepository->findOneWhere(['cart_id' => $cartId]);

                if ($existingOrder) {
                    return [
                        'status' => 200,
                        'body'   => ['received' => true, 'order_id' => $existingOrder->id],
                    ];
                }

                $cart = $this->cartRepository->find($cartId);

                if (! $cart) {
                    Log::warning('Cart not found for paid Stripe webhook session.', [
                        'cart_id' => $cartId,
                    ]);

                    return [
                        'status' => 404,
                        'body'   => ['error' => 'Cart not found.'],
                    ];
                }

                if (! $this->isCartEligibleForStripe($cart)) {
                    Log::warning('Cart is not eligible for Stripe fulfillment during webhook.', [
                        'cart_id' => $cartId,
                    ]);

                    return [
                        'status' => 409,
                        'body'   => ['error' => 'Cart is no longer active or eligible.'],
                    ];
                }

                $this->assertPaymentMatchesCart($verifiedPayment, $cart);

                Cart::setCart($cart);

                $order = $this->createPaidOrder($cart, $verifiedPayment);

                $this->cartRepository->update(['is_active' => false], $cart->id);

                return [
                    'status' => 200,
                    'body'   => ['received' => true, 'order_id' => $order->id],
                ];
            });

            return response()->json($result['body'], $result['status']);
        } catch (ApiErrorException $e) {
            Log::error('Stripe API error during webhook verification.', [
                'session_id' => $sessionId,
                'error'      => $e->getMessage(),
            ]);

            return response()->json(['error' => 'Stripe API error.'], 500);
        } catch (\RuntimeException $e) {
            Log::warning('Stripe webhook payment verification failed.', [
                'session_id' => $sessionId,
                'reason'     => $e->getMessage(),
            ]);

            return response()->json(['error' => 'Payment verification failed.'], 422);
        }
    }

    /**
     * Handles cancelled or failed Stripe Checkout redirects.
     *
     * @return \Illuminate\Http\RedirectResponse
     */
    public function failure()
    {
        session()->forget(self::CHECKOUT_SESSION_KEY);
        session()->forget(self::CHECKOUT_ATTEMPT_KEY);
        session()->flash('error', 'Stripe payment was either cancelled or failed.');

        return redirect()->route('shop.checkout.cart.index');
    }

    /**
     * Prepares order's invoice data for creation.
     *
     * @param  mixed  $order
     * @return array
     */
    protected function prepareInvoiceData($order)
    {
        $invoiceData = ['order_id' => $order->id];

        foreach ($order->items as $item) {
            $invoiceData['invoice']['items'][$item->id] = $item->qty_to_invoice;
        }

        return $invoiceData;
    }

    /**
     * Verifies server-side that a Stripe Checkout Session and its PaymentIntent are paid and bound to the cart.
     *
     * @param  object  $checkoutSession
     * @param  string  $expectedCartId
     * @return array{amount: int, currency: string, payment_intent_id: string}
     *
     * @throws \RuntimeException
     */
    protected function verifyPaidCheckoutSession($checkoutSession, string $expectedCartId): array
    {
        if (! is_object($checkoutSession) || empty($checkoutSession->id)) {
            throw new \RuntimeException('Invalid Stripe Checkout Session object.');
        }

        if (($checkoutSession->mode ?? null) !== 'payment') {
            throw new \RuntimeException('Stripe Checkout Session mode is not payment.');
        }

        if (($checkoutSession->status ?? null) !== 'complete') {
            throw new \RuntimeException('Stripe Checkout Session is not complete.');
        }

        if (($checkoutSession->payment_status ?? null) !== 'paid') {
            throw new \RuntimeException('Stripe Checkout Session payment status is not paid.');
        }

        $clientReferenceId = trim((string) ($checkoutSession->client_reference_id ?? ''));
        $metadataCartId = trim((string) ($this->extractMetadataValue($checkoutSession, 'cart_id') ?? ''));

        if (
            $clientReferenceId === ''
            || $metadataCartId === ''
            || ! hash_equals($expectedCartId, $clientReferenceId)
            || ! hash_equals($expectedCartId, $metadataCartId)
        ) {
            throw new \RuntimeException('Stripe Checkout Session cart reference mismatch.');
        }

        $sessionCurrency = strtolower(trim((string) ($checkoutSession->currency ?? '')));
        $sessionAmount = isset($checkoutSession->amount_total) ? (int) $checkoutSession->amount_total : 0;

        if ($sessionCurrency === '' || $sessionAmount <= 0) {
            throw new \RuntimeException('Stripe Checkout Session has an invalid amount or currency.');
        }

        $paymentIntent = $this->resolvePaymentIntent($checkoutSession);

        if (($paymentIntent->status ?? null) !== 'succeeded') {
            throw new \RuntimeException('Stripe PaymentIntent has not succeeded.');
        }

        $capturedAmount = isset($paymentIntent->amount_received) ? (int) $paymentIntent->amount_received : 0;
        $paymentCurrency = strtolower(trim((string) ($paymentIntent->currency ?? '')));

        if ($capturedAmount !== $sessionAmount || $paymentCurrency !== $sessionCurrency) {
            throw new \RuntimeException('Captured PaymentIntent amount or currency does not match Checkout Session.');
        }

        return [
            'session_id'        => (string) $checkoutSession->id,
            'amount'            => $capturedAmount,
            'currency'          => $paymentCurrency,
            'payment_intent_id' => (string) ($paymentIntent->id ?? ''),
        ];
    }

    /**
     * Ensures the verified Stripe payment matches the current cart total, currency, and payment method.
     *
     * @param  array  $verifiedPayment
     * @param  object  $cart
     * @return void
     *
     * @throws \RuntimeException
     */
    protected function assertPaymentMatchesCart(array $verifiedPayment, $cart): void
    {
        $expectedCurrency = $this->getCartCurrency($cart);
        $expectedAmount = $this->toStripeMinorUnits($this->calculateCartAmount($cart), $expectedCurrency);

        if ($expectedCurrency === '' || $expectedAmount <= 0) {
            throw new \RuntimeException('Cart has an invalid amount or currency.');
        }

        if ($verifiedPayment['currency'] !== $expectedCurrency || $verifiedPayment['amount'] !== $expectedAmount) {
            throw new \RuntimeException('Captured Stripe payment amount or currency does not match the cart total.');
        }
    }

    /**
     * Ensures the verified Stripe payment matches an already-created order when totals are present.
     *
     * @param  array  $verifiedPayment
     * @param  object  $order
     * @return void
     *
     * @throws \RuntimeException
     */
    protected function assertPaymentMatchesOrder(array $verifiedPayment, $order): void
    {
        if (
            isset($order->grand_total)
            && is_numeric($order->grand_total)
            && ! empty($order->order_currency_code)
        ) {
            $orderCurrency = strtolower(trim((string) $order->order_currency_code));
            $orderAmount = $this->toStripeMinorUnits((float) $order->grand_total, $orderCurrency);

            if ($orderCurrency !== $verifiedPayment['currency'] || $orderAmount !== $verifiedPayment['amount']) {
                throw new \RuntimeException('Verified Stripe payment does not match existing order.');
            }
        }
    }

    /**
     * Checks whether a cart is active, non-empty, and configured for Stripe payment.
     *
     * @param  object  $cart
     * @return bool
     */
    protected function isCartEligibleForStripe($cart): bool
    {
        if (isset($cart->is_active) && ! $cart->is_active) {
            return false;
        }

        if (isset($cart->items) && (is_array($cart->items) || $cart->items instanceof \Countable) && count($cart->items) === 0) {
            return false;
        }

        if (isset($cart->payment) && isset($cart->payment->method) && $cart->payment->method !== 'stripe') {
            return false;
        }

        return true;
    }

    /**
     * Creates the paid order, updates its status to processing, creates its invoice, and records the Stripe transaction atomically.
     *
     * @param  object  $cart
     * @param  array  $verifiedPayment
     * @return mixed
     */
    protected function createPaidOrder($cart, array $verifiedPayment = [])
    {
        return $this->runInTransaction(function () use ($cart, $verifiedPayment) {
            $order = $this->orderRepository->create($this->prepareOrderData($cart));

            $updatedOrder = $this->orderRepository->update(['status' => 'processing'], $order->id);
            $order = $updatedOrder ?: $order;

            $invoice = null;

            if ($order->canInvoice()) {
                $invoice = $this->invoiceRepository->create($this->prepareInvoiceData($order));
            }

            if (! empty($verifiedPayment)) {
                $this->recordOrderTransaction($order, $invoice, $cart, $verifiedPayment);
            }

            return $order;
        });
    }

    /**
     * Persists the Stripe payment transaction metadata via OrderTransactionRepository when available.
     *
     * @param  object  $order
     * @param  object|null  $invoice
     * @param  object  $cart
     * @param  array  $verifiedPayment
     * @return void
     */
    protected function recordOrderTransaction($order, $invoice, $cart, array $verifiedPayment): void
    {
        $transactionRepo = $this->resolveOrderTransactionRepository();

        if (! $transactionRepo || ! method_exists($transactionRepo, 'create')) {
            return;
        }

        $transactionId = ! empty($verifiedPayment['payment_intent_id'])
            ? (string) $verifiedPayment['payment_intent_id']
            : (string) ($verifiedPayment['session_id'] ?? '');

        if ($transactionId === '') {
            return;
        }

        $transactionRepo->create([
            'transaction_id' => $transactionId,
            'status'         => 'paid',
            'type'           => 'card',
            'amount'         => isset($order->grand_total) && is_numeric($order->grand_total)
                ? (float) $order->grand_total
                : $this->calculateCartAmount($cart),
            'payment_method' => 'stripe',
            'order_id'       => $order->id,
            'invoice_id'     => is_object($invoice) ? ($invoice->id ?? null) : null,
            'data'           => json_encode([
                'checkout_session_id' => $verifiedPayment['session_id'] ?? null,
                'payment_intent_id'   => $verifiedPayment['payment_intent_id'] ?? null,
                'amount_captured'     => $verifiedPayment['amount'] ?? null,
                'currency'            => $verifiedPayment['currency'] ?? null,
            ]),
        ]);
    }

    /**
     * Resolves Bagisto's OrderTransactionRepository when installed in the host application.
     *
     * @return object|null
     */
    protected function resolveOrderTransactionRepository()
    {
        if ($this->orderTransactionRepository !== null) {
            return $this->orderTransactionRepository;
        }

        $repoClass = \Webkul\Sales\Repositories\OrderTransactionRepository::class;

        if (class_exists($repoClass) && function_exists('app')) {
            try {
                return app($repoClass);
            } catch (\Throwable $e) {
                return null;
            }
        }

        return null;
    }

    /**
     * Prepares order payload data from the cart across Bagisto versions.
     *
     * @param  object  $cart
     * @return array
     */
    protected function prepareOrderData($cart): array
    {
        if (class_exists(\Webkul\Sales\Transformers\OrderResource::class)) {
            return (new \Webkul\Sales\Transformers\OrderResource($cart))->jsonSerialize();
        }

        return Cart::prepareDataForOrder();
    }

    /**
     * Resolves the checkout success route name across Bagisto v1.x and v2.x.
     *
     * @return string
     */
    protected function resolveCheckoutSuccessRoute(): string
    {
        if (Route::has('shop.checkout.onepage.success')) {
            return 'shop.checkout.onepage.success';
        }

        return 'shop.checkout.success';
    }

    /**
     * Builds a deterministic Stripe idempotency key for the active checkout attempt.
     *
     * @param  object  $cart
     * @param  int  $expectedAmount
     * @param  string  $currency
     * @return string
     */
    protected function buildCheckoutIdempotencyKey($cart, int $expectedAmount, string $currency): string
    {
        $attemptNonce = session()->get(self::CHECKOUT_ATTEMPT_KEY);

        if (! is_string($attemptNonce) || $attemptNonce === '') {
            $attemptNonce = bin2hex(random_bytes(16));
            session()->put(self::CHECKOUT_ATTEMPT_KEY, $attemptNonce);
        }

        $fingerprint = implode('|', [
            (string) $cart->id,
            (string) $expectedAmount,
            strtolower($currency),
            (string) ($cart->updated_at ?? ''),
            $attemptNonce,
        ]);

        return 'bagisto_stripe_cs_' . hash('sha256', $fingerprint);
    }

    /**
     * Extracts the cart's currency code in lowercase ISO 4217 format.
     *
     * @param  object  $cart
     * @return string
     */
    protected function getCartCurrency($cart): string
    {
        $currency = ! empty($cart->cart_currency_code)
            ? $cart->cart_currency_code
            : ($cart->global_currency_code ?? '');

        return strtolower(trim((string) $currency));
    }

    /**
     * Calculates the cart total amount in major currency units.
     *
     * @param  object  $cart
     * @return float
     */
    protected function calculateCartAmount($cart): float
    {
        if (isset($cart->grand_total) && is_numeric($cart->grand_total)) {
            return (float) $cart->grand_total;
        }

        $shippingRate = $cart->selected_shipping_rate ? (float) $cart->selected_shipping_rate->price : 0.0;
        $discountAmount = (float) ($cart->discount_amount ?? 0);

        return ((float) $cart->sub_total + (float) $cart->tax_total + $shippingRate) - $discountAmount;
    }

    /**
     * Converts a major-unit currency amount into Stripe minor units.
     *
     * @param  float  $amount
     * @param  string  $currency
     * @return int
     */
    protected function toStripeMinorUnits(float $amount, string $currency): int
    {
        $normalized = strtolower($currency);

        if (in_array($normalized, self::ZERO_DECIMAL_CURRENCIES, true)) {
            return (int) round($amount);
        }

        if (in_array($normalized, self::THREE_DECIMAL_CURRENCIES, true)) {
            // Stripe requires 3-decimal currency amounts to be divisible by 10 (last digit 0).
            return (int) (round($amount, 2) * 1000);
        }

        return (int) round($amount * 100);
    }

    /**
     * Extracts a metadata key from a Stripe object safely.
     *
     * @param  object  $stripeObject
     * @param  string  $key
     * @return mixed
     */
    protected function extractMetadataValue($stripeObject, string $key)
    {
        $metadata = $stripeObject->metadata ?? null;

        if (is_array($metadata) || $metadata instanceof \ArrayAccess) {
            return $metadata[$key] ?? null;
        }

        if (is_object($metadata)) {
            return $metadata->{$key} ?? null;
        }

        return null;
    }

    /**
     * Resolves the PaymentIntent object for a Checkout Session.
     *
     * @param  object  $checkoutSession
     * @return object
     *
     * @throws \RuntimeException
     */
    protected function resolvePaymentIntent($checkoutSession)
    {
        $paymentIntent = $checkoutSession->payment_intent ?? null;

        if (is_object($paymentIntent)) {
            return $paymentIntent;
        }

        if (is_string($paymentIntent) && $paymentIntent !== '') {
            return $this->retrieveStripePaymentIntent($paymentIntent);
        }

        throw new \RuntimeException('Missing Stripe PaymentIntent on Checkout Session.');
    }

    /**
     * Executes a callback inside a database transaction.
     *
     * @param  callable  $callback
     * @return mixed
     */
    protected function runInTransaction(callable $callback)
    {
        return DB::transaction($callback);
    }

    /**
     * Executes a callback under a per-cart lock to prevent duplicate order creation.
     *
     * @param  string  $cartId
     * @param  callable  $callback
     * @return mixed
     */
    protected function withCartLock(string $cartId, callable $callback)
    {
        try {
            $lock = Cache::lock('stripe_checkout_cart_' . $cartId, 30);
        } catch (\BadMethodCallException $e) {
            return $callback();
        }

        return $lock->block(10, $callback);
    }

    /**
     * Flashes an error message and redirects back to the cart page.
     *
     * @param  string  $message
     * @return \Illuminate\Http\RedirectResponse
     */
    protected function failCheckout(string $message)
    {
        session()->flash('error', $message);

        return redirect()->route('shop.checkout.cart.index');
    }

    /**
     * Retrieves the configured Stripe secret API key.
     *
     * @return string|null
     */
    protected function getStripeApiKey(): ?string
    {
        $apiKey = core()->getConfigData('sales.paymentmethods.stripe.stripe_api_key');

        return is_string($apiKey) && trim($apiKey) !== '' ? trim($apiKey) : null;
    }

    /**
     * Retrieves the configured Stripe webhook signing secret.
     *
     * @return string|null
     */
    protected function getStripeWebhookSecret(): ?string
    {
        $secret = core()->getConfigData('sales.paymentmethods.stripe.stripe_webhook_secret');

        return is_string($secret) && trim($secret) !== '' ? trim($secret) : null;
    }

    /**
     * Creates a Stripe Checkout Session via the Stripe SDK.
     *
     * @param  array  $params
     * @param  array  $options
     * @return \Stripe\Checkout\Session
     */
    protected function createStripeCheckoutSession(array $params, array $options = [])
    {
        return StripeCheckoutSession::create($params, $options);
    }

    /**
     * Retrieves a Stripe Checkout Session with expanded PaymentIntent via the Stripe SDK.
     *
     * @param  string  $sessionId
     * @return \Stripe\Checkout\Session
     */
    protected function retrieveStripeCheckoutSession(string $sessionId)
    {
        return StripeCheckoutSession::retrieve([
            'id'     => $sessionId,
            'expand' => ['payment_intent'],
        ]);
    }

    /**
     * Retrieves a Stripe PaymentIntent via the Stripe SDK.
     *
     * @param  string  $paymentIntentId
     * @return \Stripe\PaymentIntent
     */
    protected function retrieveStripePaymentIntent(string $paymentIntentId)
    {
        return PaymentIntent::retrieve($paymentIntentId);
    }

    /**
     * Verifies and constructs a Stripe Webhook event from raw payload and signature header.
     *
     * @param  string  $payload
     * @param  string  $sigHeader
     * @param  string  $webhookSecret
     * @return \Stripe\Event
     */
    protected function constructWebhookEvent(string $payload, string $sigHeader, string $webhookSecret)
    {
        return Webhook::constructEvent($payload, $sigHeader, $webhookSecret);
    }
}