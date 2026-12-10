<?php

declare(strict_types=1);

namespace DevbigkellyBagisto\Stripe\Tests;

use DevbigkellyBagisto\Stripe\Http\Controllers\StripeController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\TestCase;
use Stripe\Checkout\Session as StripeCheckoutSession;
use Stripe\Exception\InvalidRequestException;
use TestRuntimeState;
use Webkul\Checkout\Facades\Cart;
use Webkul\Checkout\Repositories\CartRepository;
use Webkul\Sales\Repositories\InvoiceRepository;
use Webkul\Sales\Repositories\OrderRepository;
use Webkul\Sales\Repositories\OrderTransactionRepository;

class StripeControllerTest extends TestCase
{
    private TestableStripeController $controller;
    private OrderRepository $orderRepo;
    private InvoiceRepository $invoiceRepo;
    private CartRepository $cartRepo;
    private OrderTransactionRepository $transactionRepo;

    protected function setUp(): void
    {
        parent::setUp();

        TestRuntimeState::$config = [
            'sales.paymentmethods.stripe.stripe_api_key'        => 'sk_test_123',
            'sales.paymentmethods.stripe.stripe_webhook_secret' => 'whsec_test_secret_123',
        ];
        TestRuntimeState::$session = [];
        TestRuntimeState::$flashed = [];
        Cart::$currentCart = null;
        Cart::$deactivated = false;
        Cache::$locksAcquired = [];
        DB::$transactionCount = 0;
        Log::$entries = [];
        Route::$registeredRoutes = [
            'stripe.process'           => true,
            'stripe.success'           => true,
            'stripe.cancel'            => true,
            'stripe.webhook'           => true,
            'shop.checkout.cart.index' => true,
            'shop.checkout.success'    => true,
        ];

        $this->orderRepo = new OrderRepository();
        $this->invoiceRepo = new InvoiceRepository();
        $this->cartRepo = new CartRepository();
        $this->transactionRepo = new OrderTransactionRepository();

        $this->controller = new TestableStripeController(
            $this->orderRepo,
            $this->invoiceRepo,
            $this->cartRepo,
            $this->transactionRepo
        );
    }

    public function testDirectSuccessWithoutSessionIdIsBlocked(): void
    {
        Cart::setCart($this->makeCart(42, 49.99));

        $res = $this->controller->success(new Request([]));

        $this->assertSame('shop.checkout.cart.index', $res['route']);
        $this->assertCount(0, $this->orderRepo->created);
        $this->assertCount(0, $this->invoiceRepo->created);
        $this->assertCount(0, $this->transactionRepo->created);
    }

    public function testForgedSessionIdWithoutBrowserSessionBindingIsRejected(): void
    {
        Cart::setCart($this->makeCart(42, 49.99));
        $this->controller->mockCheckoutSessions['cs_test_valid_1'] = $this->makeStripeSession();

        $res = $this->controller->success(new Request(['session_id' => 'cs_test_valid_1']));

        $this->assertSame('shop.checkout.cart.index', $res['route']);
        $this->assertCount(0, $this->orderRepo->created);
    }

    public function testUnpaidCheckoutSessionIsRejected(): void
    {
        Cart::setCart($this->makeCart(42, 49.99));
        $this->controller->redirect();

        $sid = TestRuntimeState::$session['stripe_checkout_session']['session_id'];
        $this->controller->mockCheckoutSessions[$sid] = $this->makeStripeSession([
            'id'             => $sid,
            'status'         => 'open',
            'payment_status' => 'unpaid',
            'payment_intent' => null,
        ]);

        $res = $this->controller->success(new Request(['session_id' => $sid]));

        $this->assertSame('shop.checkout.cart.index', $res['route']);
        $this->assertCount(0, $this->orderRepo->created);
        $this->assertCount(0, $this->invoiceRepo->created);
        $this->assertStringContainsString('?session_id={CHECKOUT_SESSION_ID}', $this->controller->lastCreateParams['success_url']);
    }

    public function testUncapturedPaymentIntentIsRejected(): void
    {
        Cart::setCart($this->makeCart(42, 49.99));
        $this->controller->redirect();

        $sid = TestRuntimeState::$session['stripe_checkout_session']['session_id'];
        $this->controller->mockCheckoutSessions[$sid] = $this->makeStripeSession([
            'id'             => $sid,
            'payment_intent' => [
                'id'              => 'pi_test_1',
                'object'          => 'payment_intent',
                'status'          => 'requires_capture',
                'amount'          => 4999,
                'amount_received' => 0,
                'currency'        => 'usd',
            ],
        ]);

        $res = $this->controller->success(new Request(['session_id' => $sid]));

        $this->assertSame('shop.checkout.cart.index', $res['route']);
        $this->assertCount(0, $this->orderRepo->created);
    }

    public function testTamperedCartAmountMismatchIsRejected(): void
    {
        $cart = $this->makeCart(42, 49.99);
        Cart::setCart($cart);
        $this->controller->redirect();

        $sid = TestRuntimeState::$session['stripe_checkout_session']['session_id'];
        $cart->grand_total = 549.99; // Buyer added expensive item after initiating checkout
        $this->controller->mockCheckoutSessions[$sid] = $this->makeStripeSession(['id' => $sid]);

        $res = $this->controller->success(new Request(['session_id' => $sid]));

        $this->assertSame('shop.checkout.cart.index', $res['route']);
        $this->assertCount(0, $this->orderRepo->created);
    }

    public function testCurrencyMismatchIsRejected(): void
    {
        Cart::setCart($this->makeCart(42, 49.99, 'USD'));
        $this->controller->redirect();

        $sid = TestRuntimeState::$session['stripe_checkout_session']['session_id'];
        $this->controller->mockCheckoutSessions[$sid] = $this->makeStripeSession([
            'id'             => $sid,
            'currency'       => 'eur',
            'payment_intent' => [
                'id'              => 'pi_test_1',
                'object'          => 'payment_intent',
                'status'          => 'succeeded',
                'amount'          => 4999,
                'amount_received' => 4999,
                'currency'        => 'eur',
            ],
        ]);

        $res = $this->controller->success(new Request(['session_id' => $sid]));

        $this->assertSame('shop.checkout.cart.index', $res['route']);
        $this->assertCount(0, $this->orderRepo->created);
    }

    public function testCartReferenceMismatchIsRejected(): void
    {
        Cart::setCart($this->makeCart(42, 49.99));
        $this->controller->redirect();

        $sid = TestRuntimeState::$session['stripe_checkout_session']['session_id'];
        $this->controller->mockCheckoutSessions[$sid] = $this->makeStripeSession([
            'id'                  => $sid,
            'client_reference_id' => '99',
            'metadata'            => ['cart_id' => '99'],
        ]);

        $res = $this->controller->success(new Request(['session_id' => $sid]));

        $this->assertSame('shop.checkout.cart.index', $res['route']);
        $this->assertCount(0, $this->orderRepo->created);
    }

    public function testVerifiedPaidRedirectCreatesOrderInvoiceTransactionAndBlocksReplay(): void
    {
        Cart::setCart($this->makeCart(42, 49.99));
        $this->controller->redirect();

        $sid = TestRuntimeState::$session['stripe_checkout_session']['session_id'];
        $this->controller->mockCheckoutSessions[$sid] = $this->makeStripeSession(['id' => $sid]);

        $res = $this->controller->success(new Request(['session_id' => $sid]));

        $this->assertSame('shop.checkout.success', $res['route']);
        $this->assertCount(1, $this->orderRepo->created);
        $this->assertSame('processing', $this->orderRepo->created[0]->status);
        $this->assertCount(1, $this->invoiceRepo->created);
        $this->assertCount(1, $this->transactionRepo->created);
        $this->assertSame('pi_test_1', $this->transactionRepo->created[0]['transaction_id']);
        $this->assertSame(1, DB::$transactionCount);
        $this->assertTrue(Cart::$deactivated);
        $this->assertArrayNotHasKey('stripe_checkout_session', TestRuntimeState::$session);
        $this->assertArrayNotHasKey('stripe_checkout_attempt', TestRuntimeState::$session);
        $this->assertSame($this->orderRepo->created[0]->id, TestRuntimeState::$flashed['order_id']);

        // Replay must fail and not duplicate order
        $replay = $this->controller->success(new Request(['session_id' => $sid]));
        $this->assertSame('shop.checkout.cart.index', $replay['route']);
        $this->assertCount(1, $this->orderRepo->created);
    }

    public function testBagistoV2OnepageSuccessRouteIsUsedWhenRegistered(): void
    {
        Route::$registeredRoutes['shop.checkout.onepage.success'] = true;

        Cart::setCart($this->makeCart(42, 49.99));
        $this->controller->redirect();

        $sid = TestRuntimeState::$session['stripe_checkout_session']['session_id'];
        $this->controller->mockCheckoutSessions[$sid] = $this->makeStripeSession(['id' => $sid]);

        $res = $this->controller->success(new Request(['session_id' => $sid]));

        $this->assertSame('shop.checkout.onepage.success', $res['route']);
    }

    public function testWebhookFailsClosedWhenSecretMissingOrSignatureInvalid(): void
    {
        TestRuntimeState::$config['sales.paymentmethods.stripe.stripe_webhook_secret'] = '';
        $resNoSecret = $this->controller->webhook(new Request([], '{}', []));
        $this->assertSame(500, $resNoSecret['status']);

        TestRuntimeState::$config['sales.paymentmethods.stripe.stripe_webhook_secret'] = 'whsec_test_secret_123';
        $payload = json_encode(['id' => 'evt_1', 'type' => 'checkout.session.completed', 'data' => ['object' => ['id' => 'cs_test_1']]]);

        $resNoSig = $this->controller->webhook(new Request([], $payload, []));
        $this->assertSame(400, $resNoSig['status']);

        $badSig = $this->signWebhook($payload, 'whsec_wrong_secret');
        $resBadSig = $this->controller->webhook(new Request([], $payload, ['Stripe-Signature' => $badSig]));
        $this->assertSame(400, $resBadSig['status']);
        $this->assertCount(0, $this->orderRepo->created);
    }

    public function testSignedWebhookCreatesOrderIdempotentlyAndSuccessReusesIt(): void
    {
        $cart = $this->makeCart(42, 49.99);
        $this->cartRepo->carts['42'] = $cart;
        Cart::setCart($cart);

        $this->controller->redirect();
        $sid = TestRuntimeState::$session['stripe_checkout_session']['session_id'];
        $this->controller->mockCheckoutSessions[$sid] = $this->makeStripeSession(['id' => $sid]);

        $payload = json_encode([
            'id'   => 'evt_valid_1',
            'type' => 'checkout.session.completed',
            'data' => ['object' => ['id' => $sid, 'object' => 'checkout.session']],
        ]);
        $goodSig = $this->signWebhook($payload, 'whsec_test_secret_123');

        $wh1 = $this->controller->webhook(new Request([], $payload, ['Stripe-Signature' => $goodSig]));
        $this->assertSame(200, $wh1['status']);
        $this->assertCount(1, $this->orderRepo->created);
        $this->assertCount(1, $this->invoiceRepo->created);
        $this->assertCount(1, $this->transactionRepo->created);
        $this->assertFalse($cart->is_active);

        // Duplicate delivery is idempotent
        $wh2 = $this->controller->webhook(new Request([], $payload, ['Stripe-Signature' => $goodSig]));
        $this->assertSame(200, $wh2['status']);
        $this->assertCount(1, $this->orderRepo->created);

        // Browser redirect arriving after webhook reuses existing order
        Cart::$currentCart = null;
        $successRes = $this->controller->success(new Request(['session_id' => $sid]));
        $this->assertSame('shop.checkout.success', $successRes['route']);
        $this->assertCount(1, $this->orderRepo->created);
        $this->assertSame($this->orderRepo->created[0]->id, TestRuntimeState::$flashed['order']->id);
    }

    public function testSignedWebhookRejectsTamperedCartTotal(): void
    {
        $this->cartRepo->carts['42'] = $this->makeCart(42, 99.99);
        $this->controller->mockCheckoutSessions['cs_test_tampered'] = $this->makeStripeSession(['id' => 'cs_test_tampered']);

        $payload = json_encode([
            'id'   => 'evt_tampered_1',
            'type' => 'checkout.session.completed',
            'data' => ['object' => ['id' => 'cs_test_tampered', 'object' => 'checkout.session']],
        ]);
        $goodSig = $this->signWebhook($payload, 'whsec_test_secret_123');

        $res = $this->controller->webhook(new Request([], $payload, ['Stripe-Signature' => $goodSig]));

        $this->assertSame(422, $res['status']);
        $this->assertCount(0, $this->orderRepo->created);
    }

    public function testWebhookHandlesExpiredAsyncFailedAndRefundedEventsSafely(): void
    {
        foreach (['checkout.session.expired', 'checkout.session.async_payment_failed', 'charge.refunded'] as $eventType) {
            $payload = json_encode([
                'id'   => 'evt_' . md5($eventType),
                'type' => $eventType,
                'data' => ['object' => ['id' => 'obj_123', 'client_reference_id' => '42', 'payment_intent' => 'pi_1', 'amount_refunded' => 1000]],
            ]);
            $sig = $this->signWebhook($payload, 'whsec_test_secret_123');

            $res = $this->controller->webhook(new Request([], $payload, ['Stripe-Signature' => $sig]));
            $this->assertSame(200, $res['status']);
        }

        $this->assertCount(0, $this->orderRepo->created);
        $this->assertCount(3, Log::$entries);
    }

    public function testZeroAndThreeDecimalCurrenciesConvertAccurately(): void
    {
        Cart::setCart($this->makeCart(55, 1500.0, 'JPY'));
        $this->controller->redirect();
        $this->assertSame(1500, $this->controller->lastCreateParams['line_items'][0]['price_data']['unit_amount']);
        $this->assertSame('jpy', $this->controller->lastCreateParams['line_items'][0]['price_data']['currency']);

        Cart::setCart($this->makeCart(56, 12.34, 'KWD'));
        $this->controller->redirect();
        $this->assertSame(12340, $this->controller->lastCreateParams['line_items'][0]['price_data']['unit_amount']);
        $this->assertSame('kwd', $this->controller->lastCreateParams['line_items'][0]['price_data']['currency']);
    }

    public function testIdempotencyKeyIsStableOnDoubleClickAndRotatesAfterCancel(): void
    {
        Cart::setCart($this->makeCart(42, 49.99));

        $this->controller->redirect();
        $firstKey = $this->controller->lastCreateOptions['idempotency_key'] ?? '';

        $this->controller->redirect();
        $secondKey = $this->controller->lastCreateOptions['idempotency_key'] ?? '';

        $this->assertNotEmpty($firstKey);
        $this->assertSame($firstKey, $secondKey);

        // Cancelling rotates the attempt nonce so retrying creates a new Checkout Session
        $failRes = $this->controller->failure();
        $this->assertSame('shop.checkout.cart.index', $failRes['route']);
        $this->assertArrayNotHasKey('stripe_checkout_session', TestRuntimeState::$session);
        $this->assertArrayNotHasKey('stripe_checkout_attempt', TestRuntimeState::$session);

        $this->controller->redirect();
        $thirdKey = $this->controller->lastCreateOptions['idempotency_key'] ?? '';
        $this->assertNotSame($firstKey, $thirdKey);
    }

    private function makeCart(int $id, float $total, string $currency = 'USD', bool $active = true, string $paymentMethod = 'stripe'): object
    {
        return (object) [
            'id'                     => $id,
            'is_active'              => $active,
            'grand_total'            => $total,
            'sub_total'              => $total,
            'tax_total'              => 0.0,
            'discount_amount'        => 0.0,
            'selected_shipping_rate' => null,
            'cart_currency_code'     => $currency,
            'global_currency_code'   => $currency,
            'updated_at'             => '2026-12-10 12:00:00',
            'payment'                => (object) ['method' => $paymentMethod],
            'items'                  => [(object) ['id' => 1, 'qty_to_invoice' => 1]],
        ];
    }

    private function makeStripeSession(array $overrides = []): StripeCheckoutSession
    {
        $base = [
            'id'                  => 'cs_test_valid_1',
            'object'              => 'checkout.session',
            'mode'                => 'payment',
            'status'              => 'complete',
            'payment_status'      => 'paid',
            'client_reference_id' => '42',
            'metadata'            => ['cart_id' => '42'],
            'amount_total'        => 4999,
            'currency'            => 'usd',
            'payment_intent'      => [
                'id'              => 'pi_test_1',
                'object'          => 'payment_intent',
                'status'          => 'succeeded',
                'amount'          => 4999,
                'amount_received' => 4999,
                'currency'        => 'usd',
            ],
        ];

        return StripeCheckoutSession::constructFrom(array_replace_recursive($base, $overrides));
    }

    private function signWebhook(string $payload, string $secret, ?int $timestamp = null): string
    {
        $ts = $timestamp ?? time();
        $sig = hash_hmac('sha256', $ts . '.' . $payload, $secret);

        return "t={$ts},v1={$sig}";
    }
}

class TestableStripeController extends StripeController
{
    public array $createdSessions = [];
    public array $mockCheckoutSessions = [];
    public array $mockPaymentIntents = [];
    public ?array $lastCreateParams = null;
    public ?array $lastCreateOptions = null;

    protected function createStripeCheckoutSession(array $params, array $options = [])
    {
        $this->lastCreateParams = $params;
        $this->lastCreateOptions = $options;

        $session = StripeCheckoutSession::constructFrom([
            'id'  => 'cs_test_created_' . count($this->createdSessions),
            'url' => 'https://checkout.stripe.com/c/pay/cs_test_created_' . count($this->createdSessions),
        ]);

        $this->createdSessions[] = $session;

        return $session;
    }

    protected function retrieveStripeCheckoutSession(string $sessionId)
    {
        if (! isset($this->mockCheckoutSessions[$sessionId])) {
            throw new InvalidRequestException('No such checkout.session: ' . $sessionId);
        }

        return $this->mockCheckoutSessions[$sessionId];
    }

    protected function retrieveStripePaymentIntent(string $paymentIntentId)
    {
        if (! isset($this->mockPaymentIntents[$paymentIntentId])) {
            throw new InvalidRequestException('No such payment_intent: ' . $paymentIntentId);
        }

        return $this->mockPaymentIntents[$paymentIntentId];
    }
}
