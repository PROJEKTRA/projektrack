<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Licensing\Domain;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Modules\Licensing\Contracts\MerchantOfRecord;
use Modules\Licensing\Contracts\PaymentMessage;

/**
 * Polar as merchant of record: it pays out to companies in Bosnia and
 * Herzegovina and has a payment page of its own, so no script of another party
 * runs here. Prices are those of the plan, sent with every checkout; the
 * product there only gives the name and the term.
 */
final class Polar implements MerchantOfRecord
{
    private const string VERSION = '2026-10';

    private const string MARK = 'license_checkout';

    /** A message older or newer than this is refused, so a kept one cannot be sent again. */
    private const int TOLERANCE_SECONDS = 300;

    public function configured(): bool
    {
        return $this->setting('access_token') !== '' && $this->setting('webhook_secret') !== '';
    }

    public function checkout(LicenseCheckout $checkout, string $product, string $return): string
    {
        try {
            $response = Http::withToken($this->setting('access_token'))
                ->withHeaders(['Polar-Version' => self::VERSION])
                ->connectTimeout(5)->timeout(15)->withoutRedirecting()
                ->post($this->host().'/v1/checkouts/', [
                    'products' => [$product],
                    'prices' => [$product => [['amount_type' => 'fixed', 'price_amount' => $checkout->net_minor, 'price_currency' => strtolower($checkout->currency), 'tax_behavior' => 'exclusive']]],
                    'currency' => strtolower($checkout->currency),
                    'metadata' => [self::MARK => $checkout->id],
                    'customer_email' => $checkout->email,
                    'customer_billing_name' => $checkout->customer_name,
                    'is_business_customer' => true,
                    // The amount that arrives must be the agreed one.
                    'allow_discount_codes' => false,
                    'allow_trial' => false,
                    'success_url' => $return,
                ]);
        } catch (ConnectionException $e) {
            throw new ProviderUnavailable('No connection to the merchant of record.', previous: $e);
        }
        $url = $response->json('url');
        $host = is_string($url) ? parse_url($url, PHP_URL_HOST) : null;
        if (! $response->successful() || ! is_string($url) || ! str_starts_with($url, 'https://') || ! is_string($host) || ($host !== 'polar.sh' && ! str_ends_with($host, '.polar.sh'))) {
            Log::error('The merchant of record opened no payment page', ['status' => $response->status(), 'error' => $response->json('error')]);

            throw new ProviderUnavailable('The merchant of record opened no payment page.');
        }

        return $url;
    }

    public function read(Request $request): ?PaymentMessage
    {
        $id = (string) $request->header('webhook-id');
        $time = (string) $request->header('webhook-timestamp');
        if (! $this->signed($id, $time, $request->getContent(), (string) $request->header('webhook-signature'))) {
            throw new InvalidMessage('The signature is not valid.');
        }
        $body = json_decode($request->getContent(), true);
        $data = is_array($body) && is_array($body['data'] ?? null) ? $body['data'] : [];
        // Orders and subscriptions carry what the checkout was given; others are not ours.
        $checkout = is_array($data['metadata'] ?? null) ? ($data['metadata'][self::MARK] ?? null) : null;
        if (! is_string($checkout) || preg_match('/^[0-9a-z]{26}$/D', $checkout) !== 1) {
            return null;
        }
        $event = $body['type'] ?? null;
        $type = match ($event) {
            'order.paid' => match ($data['billing_reason'] ?? null) {
                'purchase', 'subscription_create' => PaymentMessage::BOUGHT,
                'subscription_cycle' => PaymentMessage::RENEWED,
                default => PaymentMessage::CHANGED,
            },
            'order.refunded' => PaymentMessage::REFUNDED,
            'subscription.canceled', 'subscription.revoked' => PaymentMessage::STOPPED,
            'subscription.uncanceled' => PaymentMessage::RESUMED,
            default => null,
        };
        if ($type === null) {
            return null;
        }
        $order = str_starts_with($event, 'order.');
        $subscription = $data[$order ? 'subscription_id' : 'id'] ?? null;

        return new PaymentMessage(
            $id, $type, $checkout, is_string($subscription) ? $subscription : null,
            $order && is_int($data['net_amount'] ?? null) ? $data['net_amount'] : 0,
            $order && is_string($data['currency'] ?? null) ? strtoupper($data['currency']) : '',
        );
    }

    /** Standard Webhooks: HMAC-SHA256 over id, time and body, several signatures side by side. */
    private function signed(string $id, string $time, string $body, string $signatures): bool
    {
        $secret = $this->setting('webhook_secret');
        if ($secret === '' || $id === '' || strlen($id) > 120 || preg_match('/^\d{1,12}$/D', $time) !== 1 || abs(now()->getTimestamp() - (int) $time) > self::TOLERANCE_SECONDS) {
            return false;
        }
        // Secrets made before September 2026 are used as they are, later ones decoded.
        $keys = [$secret];
        $decoded = base64_decode((string) preg_replace('/^whsec_/', '', $secret), true);
        if (is_string($decoded) && strlen($decoded) >= 16) {
            $keys[] = $decoded;
        }
        $valid = false;
        foreach (array_slice(explode(' ', $signatures), 0, 5) as $signature) {
            foreach ($keys as $key) {
                $valid = hash_equals('v1,'.base64_encode(hash_hmac('sha256', "{$id}.{$time}.{$body}", $key, true)), $signature) || $valid;
            }
        }

        return $valid;
    }

    public function test(): bool
    {
        return config('licensing.polar.sandbox') === true;
    }

    private function host(): string
    {
        return $this->test() ? 'https://sandbox-api.polar.sh' : 'https://api.polar.sh';
    }

    private function setting(string $key): string
    {
        $value = config("licensing.polar.{$key}");

        return is_string($value) ? $value : '';
    }
}
