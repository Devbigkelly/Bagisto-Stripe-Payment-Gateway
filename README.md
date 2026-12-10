# Bagisto Stripe Payment Gateway

Stripe Checkout payment gateway package for Bagisto Laravel e-commerce applications with server-side Stripe Checkout Session & PaymentIntent verification and signed Stripe webhook fulfillment.

## Automatic Installation
1. Run `composer require devbigkelly-bagisto/stripe` in your Bagisto project root.
2. (Optional for Laravel < 5.5 or disabled package discovery) Open `config/app.php` and register the Stripe provider:
```php
'providers' => [
    // Stripe provider
    DevbigkellyBagisto\Stripe\Providers\StripeServiceProvider::class,
],
```
3. Clear and rebuild the config cache: `php artisan config:clear && php artisan config:cache`.
4. Open your Bagisto admin panel at `admin/configuration/sales/paymentmethods`, configure **Stripe** (Secret API Key, Webhook Secret, Status), and save.

## Manual Installation
1. Download the repository archive and extract the `src` folder into `packages/DevbigkellyBagisto/Stripe/src` inside your Bagisto installation.
2. Register the provider in `config/app.php`:
```php
'providers' => [
    // Stripe provider
    DevbigkellyBagisto\Stripe\Providers\StripeServiceProvider::class,
],
```
3. Add PSR-4 autoloading in `composer.json`:
```json
"autoload": {
    "psr-4": {
        "DevbigkellyBagisto\\Stripe\\": "packages/DevbigkellyBagisto/Stripe/src"
    }
}
```
4. Run `composer dump-autoload`.
5. Run `php artisan config:clear && php artisan config:cache`.
6. Open your Bagisto admin panel at `admin/configuration/sales/paymentmethods`, configure **Stripe**, and save.

## Webhook Configuration (Recommended)
1. In your Stripe Dashboard, go to **Developers -> Webhooks** and add an endpoint pointing to:
   `https://your-domain.com/stripe-webhook`
2. Subscribe the endpoint to the following events:
   - `checkout.session.completed`
   - `checkout.session.async_payment_succeeded`
   - `checkout.session.expired` (optional, logged)
   - `checkout.session.async_payment_failed` (optional, logged)
   - `charge.refunded` (optional, logged)
3. Copy the signing secret (`whsec_...`) and paste it into **Stripe Webhook Secret** under `admin/configuration/sales/paymentmethods` -> **Stripe**.

## Running Tests
```bash
composer install
composer test
```

## Troubleshooting
1. If you encounter a route error after placing an order, clear route/config caches via `php artisan optimize:clear` (or remove cached files under `bootstrap/cache`).

For any help email us <africanbenchmarktech@gmail.com>
