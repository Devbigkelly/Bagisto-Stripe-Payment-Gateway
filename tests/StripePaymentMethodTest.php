<?php

declare(strict_types=1);

namespace DevbigkellyBagisto\Stripe\Tests;

use DevbigkellyBagisto\Stripe\Payment\Stripe;
use PHPUnit\Framework\TestCase;
use Webkul\Payment\Payment\Payment;

class StripePaymentMethodTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Payment::$config = [];
    }

    public function testIsAvailableReturnsFalseWhenInactiveOrMissingApiKey(): void
    {
        $payment = new Stripe();

        $this->assertFalse($payment->isAvailable());

        Payment::$config['sales.paymentmethods.stripe.active'] = true;
        $this->assertFalse($payment->isAvailable());

        Payment::$config['sales.paymentmethods.stripe.stripe_api_key'] = '   ';
        $this->assertFalse($payment->isAvailable());
    }

    public function testIsAvailableReturnsTrueWhenActiveAndApiKeyConfigured(): void
    {
        Payment::$config = [
            'sales.paymentmethods.stripe.active'         => true,
            'sales.paymentmethods.stripe.stripe_api_key' => 'sk_test_123',
        ];

        $payment = new Stripe();

        $this->assertTrue($payment->isAvailable());
        $this->assertSame('https://shop.example.test/stripe-redirect', $payment->getRedirectUrl());
    }

    public function testDefaultConfigAndTranslationsAreValid(): void
    {
        $methods = require dirname(__DIR__) . '/src/Config/paymentmethods.php';
        $this->assertFalse($methods['stripe']['active']);

        $system = require dirname(__DIR__) . '/src/Config/system.php';
        $fields = [];
        foreach ($system[0]['fields'] as $field) {
            $fields[$field['name']] = $field;
        }

        $this->assertSame('password', $fields['stripe_api_key']['type']);
        $this->assertSame('password', $fields['stripe_webhook_secret']['type']);
        $this->assertFalse($fields['stripe_api_key']['locale_based']);
        $this->assertFalse($fields['stripe_webhook_secret']['locale_based']);

        $translations = require dirname(__DIR__) . '/src/Resources/lang/en/app.php';
        $this->assertArrayHasKey('stripe-apikey', $translations['admin']['system']);
        $this->assertArrayHasKey('stripe-webhook-secret', $translations['admin']['system']);
    }
}
