<?php

declare(strict_types=1);

// ---------------------------------------------------------------------------
// Minimal Laravel & Bagisto stubs for standalone package unit testing
// ---------------------------------------------------------------------------

namespace Illuminate\Foundation\Bus {
    if (! trait_exists(DispatchesJobs::class)) {
        trait DispatchesJobs {}
    }
}

namespace Illuminate\Foundation\Validation {
    if (! trait_exists(ValidatesRequests::class)) {
        trait ValidatesRequests {}
    }
}

namespace Illuminate\Routing {
    if (! class_exists(Controller::class)) {
        class Controller {}
    }
}

namespace Illuminate\Http {
    if (! class_exists(Request::class)) {
        class Request
        {
            private array $queryParams;
            private string $content;
            private array $headers;

            public function __construct(array $queryParams = [], string $content = '', array $headers = [])
            {
                $this->queryParams = $queryParams;
                $this->content = $content;
                $this->headers = array_change_key_case($headers, CASE_LOWER);
            }

            public function query(?string $key = null, $default = null)
            {
                if ($key === null) {
                    return $this->queryParams;
                }

                return $this->queryParams[$key] ?? $default;
            }

            public function getContent(): string
            {
                return $this->content;
            }

            public function header(string $key, $default = null)
            {
                return $this->headers[strtolower($key)] ?? $default;
            }
        }
    }
}

namespace Illuminate\Support\Facades {
    if (! class_exists(Cache::class)) {
        class Cache
        {
            public static array $locksAcquired = [];

            public static function lock(string $name, int $seconds = 0)
            {
                return new class($name) {
                    private string $name;

                    public function __construct(string $name)
                    {
                        $this->name = $name;
                    }

                    public function block(int $seconds, callable $callback)
                    {
                        Cache::$locksAcquired[] = $this->name;

                        return $callback();
                    }
                };
            }
        }
    }

    if (! class_exists(DB::class)) {
        class DB
        {
            public static int $transactionCount = 0;

            public static function transaction(callable $callback)
            {
                self::$transactionCount++;

                return $callback();
            }
        }
    }

    if (! class_exists(Log::class)) {
        class Log
        {
            public static array $entries = [];

            public static function error(string $msg, array $ctx = []): void
            {
                self::$entries[] = ['level' => 'error', 'msg' => $msg, 'ctx' => $ctx];
            }

            public static function warning(string $msg, array $ctx = []): void
            {
                self::$entries[] = ['level' => 'warning', 'msg' => $msg, 'ctx' => $ctx];
            }

            public static function info(string $msg, array $ctx = []): void
            {
                self::$entries[] = ['level' => 'info', 'msg' => $msg, 'ctx' => $ctx];
            }
        }
    }

    if (! class_exists(Route::class)) {
        class Route
        {
            public static array $registeredRoutes = [
                'stripe.process'           => true,
                'stripe.success'           => true,
                'stripe.cancel'            => true,
                'stripe.webhook'           => true,
                'shop.checkout.cart.index' => true,
                'shop.checkout.success'    => true,
            ];

            public static function has(string $name): bool
            {
                return ! empty(self::$registeredRoutes[$name]);
            }
        }
    }
}

namespace Webkul\Payment\Payment {
    if (! class_exists(Payment::class)) {
        abstract class Payment
        {
            protected $code;
            public static array $config = [];

            public function getConfigData($field)
            {
                return self::$config['sales.paymentmethods.' . $this->code . '.' . $field] ?? null;
            }

            public function isAvailable()
            {
                return (bool) $this->getConfigData('active');
            }
        }
    }
}

namespace Webkul\Checkout\Facades {
    if (! class_exists(Cart::class)) {
        class Cart
        {
            public static $currentCart = null;
            public static bool $deactivated = false;

            public static function getCart()
            {
                return self::$currentCart;
            }

            public static function setCart($cart): void
            {
                self::$currentCart = $cart;
            }

            public static function deActivateCart(): void
            {
                self::$deactivated = true;
                if (self::$currentCart) {
                    self::$currentCart->is_active = false;
                }
                self::$currentCart = null;
            }

            public static function prepareDataForOrder(): array
            {
                $cart = self::$currentCart;

                return [
                    'cart_id'             => $cart->id,
                    'grand_total'         => $cart->grand_total ?? (($cart->sub_total + $cart->tax_total + ($cart->selected_shipping_rate->price ?? 0)) - ($cart->discount_amount ?? 0)),
                    'order_currency_code' => strtoupper($cart->cart_currency_code ?? $cart->global_currency_code ?? 'USD'),
                    'items'               => $cart->items ?? [],
                ];
            }
        }
    }
}

namespace Webkul\Checkout\Repositories {
    if (! class_exists(CartRepository::class)) {
        class CartRepository
        {
            public array $carts = [];
            public array $updates = [];

            public function find($id)
            {
                return $this->carts[(string) $id] ?? null;
            }

            public function update(array $data, $id)
            {
                $this->updates[] = ['id' => $id, 'data' => $data];
                if (isset($this->carts[(string) $id])) {
                    foreach ($data as $k => $v) {
                        $this->carts[(string) $id]->{$k} = $v;
                    }
                }

                return $this->carts[(string) $id] ?? null;
            }
        }
    }
}

namespace Webkul\Sales\Repositories {
    if (! class_exists(OrderRepository::class)) {
        class OrderRepository
        {
            public array $orders = [];
            public array $created = [];
            public array $updated = [];
            private int $nextId = 100;

            public function create(array $data)
            {
                $id = ++$this->nextId;
                $order = new class($id, $data) {
                    public int $id;
                    public $cart_id;
                    public float $grand_total;
                    public string $order_currency_code;
                    public string $status = 'pending';
                    public array $items;

                    public function __construct(int $id, array $data)
                    {
                        $this->id = $id;
                        $this->cart_id = $data['cart_id'];
                        $this->grand_total = (float) $data['grand_total'];
                        $this->order_currency_code = $data['order_currency_code'];
                        $this->items = $data['items'];
                    }

                    public function canInvoice(): bool
                    {
                        return true;
                    }
                };

                $this->orders[(string) $order->cart_id] = $order;
                $this->created[] = $order;

                return $order;
            }

            public function update(array $data, $id)
            {
                $this->updated[] = ['id' => $id, 'data' => $data];
                foreach ($this->orders as $order) {
                    if ($order->id === $id) {
                        foreach ($data as $k => $v) {
                            $order->{$k} = $v;
                        }

                        return $order;
                    }
                }

                return null;
            }

            public function findOneWhere(array $where)
            {
                if (isset($where['cart_id'])) {
                    return $this->orders[(string) $where['cart_id']] ?? null;
                }

                return null;
            }
        }
    }

    if (! class_exists(InvoiceRepository::class)) {
        class InvoiceRepository
        {
            public array $created = [];
            private int $nextId = 500;

            public function create(array $data)
            {
                $data['id'] = ++$this->nextId;
                $this->created[] = $data;

                return (object) $data;
            }
        }
    }

    if (! class_exists(OrderTransactionRepository::class)) {
        class OrderTransactionRepository
        {
            public array $created = [];

            public function create(array $data)
            {
                $this->created[] = $data;

                return (object) $data;
            }
        }
    }
}

namespace {
    require_once dirname(__DIR__) . '/vendor/autoload.php';

    class TestRuntimeState
    {
        public static array $config = [];
        public static array $session = [];
        public static array $flashed = [];
    }

    if (! function_exists('core')) {
        function core()
        {
            return new class {
                public function getConfigData(string $key)
                {
                    return TestRuntimeState::$config[$key] ?? null;
                }
            };
        }
    }

    if (! function_exists('session')) {
        function session()
        {
            return new class {
                public function get(string $key, $default = null)
                {
                    return TestRuntimeState::$session[$key] ?? $default;
                }

                public function put(string $key, $value): void
                {
                    TestRuntimeState::$session[$key] = $value;
                }

                public function forget(string $key): void
                {
                    unset(TestRuntimeState::$session[$key]);
                }

                public function flash(string $key, $value): void
                {
                    TestRuntimeState::$flashed[$key] = $value;
                }
            };
        }
    }

    if (! function_exists('route')) {
        function route(string $name): string
        {
            $map = [
                'stripe.process'              => 'https://shop.example.test/stripe-redirect',
                'stripe.success'              => 'https://shop.example.test/stripe-success',
                'stripe.cancel'               => 'https://shop.example.test/stripe-cancel',
                'shop.checkout.cart.index'    => 'https://shop.example.test/checkout/cart',
                'shop.checkout.success'       => 'https://shop.example.test/checkout/success',
                'shop.checkout.onepage.success' => 'https://shop.example.test/checkout/onepage/success',
            ];

            return $map[$name] ?? 'https://shop.example.test/' . $name;
        }
    }

    if (! function_exists('redirect')) {
        function redirect()
        {
            return new class {
                public function route(string $name): array
                {
                    return ['type' => 'redirect_route', 'route' => $name];
                }

                public function away(string $url): array
                {
                    return ['type' => 'redirect_away', 'url' => $url];
                }
            };
        }
    }

    if (! function_exists('response')) {
        function response()
        {
            return new class {
                public function json(array $body, int $status = 200): array
                {
                    return ['type' => 'json', 'status' => $status, 'body' => $body];
                }
            };
        }
    }
}
