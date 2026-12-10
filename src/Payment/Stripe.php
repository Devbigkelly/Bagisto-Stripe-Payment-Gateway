<?php

namespace DevbigkellyBagisto\Stripe\Payment;

use Webkul\Payment\Payment\Payment;

class Stripe extends Payment
{
    /**
     * Payment method code.
     *
     * @var string
     */
    protected $code = 'stripe';

    /**
     * Returns whether Stripe is enabled and configured with an API key.
     *
     * @return bool
     */
    public function isAvailable()
    {
        if (! parent::isAvailable()) {
            return false;
        }

        $apiKey = $this->getConfigData('stripe_api_key');

        return is_string($apiKey) && trim($apiKey) !== '';
    }

    /**
     * Returns the redirect URL to initiate Stripe Checkout.
     *
     * @return string
     */
    public function getRedirectUrl()
    {
        return route('stripe.process');
    }
}