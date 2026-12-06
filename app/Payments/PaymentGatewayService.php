<?php

namespace App\Payments;

use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

class PaymentGatewayService
{
    private const PLAN_AMOUNTS = [
        '30days' => 3000,
        'lifetime' => 25000,
    ];

    public function isAvailable(string $provider): bool
    {
        if (!in_array($provider, ['paypal', 'stripe'], true)) {
            return false;
        }

        $enabledSetting = $provider === 'paypal' ? 'misc.vip_paypal_enabled' : 'misc.vip_card_enabled';
        if (Setting::getByName($enabledSetting) !== 'yes') {
            return false;
        }

        if ($provider === 'paypal') {
            return $this->configured('payments.paypal.client_id')
                && $this->configured('payments.paypal.client_secret')
                && $this->configured('payments.paypal.webhook_id');
        }

        return $this->configured('payments.stripe.secret_key')
            && $this->configured('payments.stripe.webhook_secret');
    }

    public function createCheckout(int $accountRequestId, string $provider, string $siteUrl): string
    {
        if (!$this->isAvailable($provider)) {
            throw new RuntimeException('This payment method is not enabled or is missing gateway credentials.');
        }

        $paymentId = (string) Str::uuid();
        $amountCents = DB::transaction(function () use ($accountRequestId, $provider, $paymentId): int {
            $request = DB::table('account_requests')
                ->where('id', $accountRequestId)
                ->where('type', 'donation')
                ->where('status', 'pending')
                ->lockForUpdate()
                ->first(['id', 'plan']);
            if (!$request || !isset(self::PLAN_AMOUNTS[$request->plan])) {
                throw new RuntimeException('The VIP order is unavailable for payment.');
            }
            if (DB::table('payment_transactions')
                ->where('account_request_id', $accountRequestId)
                ->where('status', 'pending')
                ->exists()) {
                throw new RuntimeException('A checkout is already in progress for this VIP order. Finish or cancel it before starting another.');
            }

            $amount = self::PLAN_AMOUNTS[$request->plan];
            DB::table('payment_transactions')->insert([
                'id' => $paymentId,
                'account_request_id' => $accountRequestId,
                'provider' => $provider,
                'provider_reference' => null,
                'amount_cents' => $amount,
                'currency' => 'USD',
                'status' => 'pending',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return $amount;
        });

        $siteUrl = rtrim($siteUrl, '/');
        try {
            $checkout = $provider === 'paypal'
                ? $this->createPayPalOrder($paymentId, $amountCents, $siteUrl)
                : $this->createStripeSession($paymentId, $accountRequestId, $amountCents, $siteUrl);
        } catch (RuntimeException $exception) {
            DB::table('payment_transactions')->where('id', $paymentId)->update([
                'status' => 'failed',
                'updated_at' => now(),
            ]);
            throw $exception;
        }

        DB::table('payment_transactions')->where('id', $paymentId)->update([
            'provider_reference' => $checkout['reference'],
            'updated_at' => now(),
        ]);

        return $checkout['url'];
    }

    public function completeReturn(string $provider, string $paymentId, ?string $providerReference): string
    {
        if (!in_array($provider, ['paypal', 'stripe'], true) || !Str::isUuid($paymentId)) {
            throw new RuntimeException('Invalid payment return details.');
        }

        $payment = DB::table('payment_transactions')->where('id', $paymentId)->first();
        if (!$payment || $payment->provider !== $provider) {
            throw new RuntimeException('Payment transaction was not found.');
        }
        if ($payment->status === 'paid') {
            return 'paid';
        }

        if (!is_string($providerReference) || $providerReference === ''
            || !hash_equals((string) $payment->provider_reference, $providerReference)) {
            throw new RuntimeException('Payment reference does not match this order.');
        }

        if ($provider === 'stripe') {
            $session = $this->stripeGet('/v1/checkout/sessions/' . rawurlencode($providerReference));
            if (($session['metadata']['payment_id'] ?? null) !== $paymentId) {
                throw new RuntimeException('Stripe session does not match this order.');
            }
            if (($session['payment_status'] ?? null) !== 'paid') {
                return 'pending';
            }
            $this->assertAmount($payment, (int) ($session['amount_total'] ?? -1), strtoupper((string) ($session['currency'] ?? '')));
        } else {
            $capture = $this->paypalRequest('POST', '/v2/checkout/orders/' . rawurlencode($providerReference) . '/capture', []);
            if (($capture['status'] ?? null) !== 'COMPLETED') {
                return 'pending';
            }
            $captureDetails = $capture['purchase_units'][0]['payments']['captures'][0] ?? [];
            $this->assertAmount(
                $payment,
                (int) round(((float) ($captureDetails['amount']['value'] ?? 0)) * 100),
                strtoupper((string) ($captureDetails['amount']['currency_code'] ?? ''))
            );
        }

        $this->markPaid($paymentId, $provider);
        return 'paid';
    }

    public function cancelReturn(string $provider, string $paymentId): string
    {
        if (!in_array($provider, ['paypal', 'stripe'], true) || !Str::isUuid($paymentId)) {
            throw new RuntimeException('Invalid payment cancellation details.');
        }
        $payment = DB::table('payment_transactions')
            ->where('id', $paymentId)
            ->where('provider', $provider)
            ->first(['status']);
        if (!$payment) {
            throw new RuntimeException('Payment transaction was not found.');
        }
        if ($payment->status === 'pending') {
            DB::table('payment_transactions')
                ->where('id', $paymentId)
                ->where('status', 'pending')
                ->update(['status' => 'cancelled', 'updated_at' => now()]);
            return 'cancelled';
        }
        return (string) $payment->status;
    }

    public function handleWebhook(string $provider, Request $request): string
    {
        if ($provider === 'stripe') {
            $event = $this->verifyStripeWebhook($request);
        } elseif ($provider === 'paypal') {
            $event = $this->verifyPayPalWebhook($request);
        } else {
            throw new RuntimeException('Unsupported payment provider.');
        }

        $eventId = $event['id'] ?? null;
        if (!is_string($eventId) || $eventId === '') {
            throw new RuntimeException('Payment webhook has no event ID.');
        }

        return DB::transaction(function () use ($provider, $event, $eventId): string {
            $inserted = DB::table('payment_webhook_events')->insertOrIgnore([
                'provider' => $provider,
                'event_id' => $eventId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            if ($inserted === 0) {
                return 'duplicate';
            }

            if ($provider === 'stripe') {
                $this->processStripeEvent($event);
            } else {
                $this->processPayPalEvent($event);
            }
            return 'processed';
        });
    }

    private function createPayPalOrder(string $paymentId, int $amountCents, string $siteUrl): array
    {
        $response = $this->paypalRequest('POST', '/v2/checkout/orders', [
            'intent' => 'CAPTURE',
            'purchase_units' => [[
                'custom_id' => $paymentId,
                'invoice_id' => $paymentId,
                'amount' => [
                    'currency_code' => 'USD',
                    'value' => number_format($amountCents / 100, 2, '.', ''),
                ],
            ]],
            'application_context' => [
                'return_url' => $siteUrl . '/donations.php?payment_return=paypal&payment=' . rawurlencode($paymentId),
                'cancel_url' => $siteUrl . '/donations.php?payment_cancelled=1&provider=paypal&payment=' . rawurlencode($paymentId),
                'user_action' => 'PAY_NOW',
            ],
        ], $paymentId);

        $approvalUrl = null;
        foreach (($response['links'] ?? []) as $link) {
            if (($link['rel'] ?? null) === 'approve' && is_string($link['href'] ?? null)) {
                $approvalUrl = $link['href'];
                break;
            }
        }
        if (!is_string($response['id'] ?? null) || !is_string($approvalUrl)) {
            throw new RuntimeException('PayPal did not return an approval link for this order.');
        }
        $this->assertCheckoutUrl($approvalUrl, 'paypal');

        return ['reference' => $response['id'], 'url' => $approvalUrl];
    }

    private function createStripeSession(string $paymentId, int $requestId, int $amountCents, string $siteUrl): array
    {
        $response = Http::asForm()
            ->withToken((string) config('payments.stripe.secret_key'))
            ->withHeader('Idempotency-Key', $paymentId)
            ->timeout(20)
            ->post('https://api.stripe.com/v1/checkout/sessions', [
                'mode' => 'payment',
                'payment_method_types' => ['card'],
                'success_url' => $siteUrl . '/donations.php?payment_return=stripe&payment=' . rawurlencode($paymentId) . '&session_id={CHECKOUT_SESSION_ID}',
                'cancel_url' => $siteUrl . '/donations.php?payment_cancelled=1&provider=stripe&payment=' . rawurlencode($paymentId),
                'client_reference_id' => $paymentId,
                'metadata' => [
                    'payment_id' => $paymentId,
                    'account_request_id' => (string) $requestId,
                ],
                'line_items' => [[
                    'quantity' => 1,
                    'price_data' => [
                        'currency' => 'usd',
                        'unit_amount' => $amountCents,
                        'product_data' => ['name' => 'NexusPHP VIP account'],
                    ],
                ]],
            ]);
        if (!$response->successful()) {
            DB::table('payment_transactions')->where('id', $paymentId)->update(['status' => 'failed', 'updated_at' => now()]);
            throw new RuntimeException('Stripe could not create the checkout session (HTTP ' . $response->status() . ').');
        }

        $session = $response->json();
        if (!is_string($session['id'] ?? null) || !is_string($session['url'] ?? null)) {
            throw new RuntimeException('Stripe did not return a checkout session URL.');
        }
        $this->assertCheckoutUrl($session['url'], 'stripe');
        return ['reference' => $session['id'], 'url' => $session['url']];
    }

    private function paypalRequest(string $method, string $path, array $payload, ?string $requestId = null): array
    {
        $response = Http::acceptJson()
            ->withToken($this->paypalAccessToken())
            ->when($requestId !== null, fn($request) => $request->withHeader('PayPal-Request-Id', $requestId))
            ->timeout(20)
            ->send($method, $this->paypalBaseUrl() . $path, ['json' => $payload]);
        if (!$response->successful()) {
            throw new RuntimeException('PayPal request failed (HTTP ' . $response->status() . ').');
        }
        return $response->json() ?? [];
    }

    private function paypalAccessToken(): string
    {
        $response = Http::asForm()
            ->withBasicAuth((string) config('payments.paypal.client_id'), (string) config('payments.paypal.client_secret'))
            ->timeout(20)
            ->post($this->paypalBaseUrl() . '/v1/oauth2/token', ['grant_type' => 'client_credentials']);
        $token = $response->json('access_token');
        if (!$response->successful() || !is_string($token) || $token === '') {
            throw new RuntimeException('PayPal authentication failed (HTTP ' . $response->status() . ').');
        }
        return $token;
    }

    private function paypalBaseUrl(): string
    {
        return config('payments.paypal.mode') === 'live'
            ? 'https://api-m.paypal.com'
            : 'https://api-m.sandbox.paypal.com';
    }

    private function stripeGet(string $path): array
    {
        $response = Http::withToken((string) config('payments.stripe.secret_key'))
            ->timeout(20)
            ->get('https://api.stripe.com' . $path);
        if (!$response->successful()) {
            throw new RuntimeException('Stripe could not retrieve the checkout session (HTTP ' . $response->status() . ').');
        }
        return $response->json() ?? [];
    }

    private function verifyStripeWebhook(Request $request): array
    {
        $secret = (string) config('payments.stripe.webhook_secret');
        $header = $request->header('Stripe-Signature', '');
        $parts = [];
        foreach (explode(',', $header) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            $parts[$key][] = $value;
        }
        $timestamp = (int) ($parts['t'][0] ?? 0);
        if ($secret === '' || $timestamp < time() - 300 || $timestamp > time() + 300) {
            throw new InvalidWebhookException('Stripe webhook signature is invalid or expired.');
        }
        $expected = hash_hmac('sha256', $timestamp . '.' . $request->getContent(), $secret);
        $valid = false;
        foreach ($parts['v1'] ?? [] as $signature) {
            $valid = $valid || hash_equals($expected, $signature);
        }
        if (!$valid) {
            throw new InvalidWebhookException('Stripe webhook signature verification failed.');
        }
        $event = json_decode($request->getContent(), true);
        if (!is_array($event)) {
            throw new InvalidWebhookException('Stripe webhook payload is invalid.');
        }
        return $event;
    }

    private function verifyPayPalWebhook(Request $request): array
    {
        $payload = $request->json()->all();
        if (!is_array($payload) || $payload === []) {
            throw new InvalidWebhookException('PayPal webhook payload is invalid.');
        }
        $headers = [
            'auth_algo' => $request->header('PAYPAL-AUTH-ALGO'),
            'cert_url' => $request->header('PAYPAL-CERT-URL'),
            'transmission_id' => $request->header('PAYPAL-TRANSMISSION-ID'),
            'transmission_sig' => $request->header('PAYPAL-TRANSMISSION-SIG'),
            'transmission_time' => $request->header('PAYPAL-TRANSMISSION-TIME'),
            'webhook_id' => config('payments.paypal.webhook_id'),
            'webhook_event' => $payload,
        ];
        foreach (['auth_algo', 'cert_url', 'transmission_id', 'transmission_sig', 'transmission_time', 'webhook_id'] as $required) {
            if (!is_string($headers[$required]) || $headers[$required] === '') {
                throw new InvalidWebhookException('PayPal webhook is missing signature headers or webhook configuration.');
            }
        }
        $verification = $this->paypalRequest('POST', '/v1/notifications/verify-webhook-signature', $headers);
        if (($verification['verification_status'] ?? null) !== 'SUCCESS') {
            throw new InvalidWebhookException('PayPal webhook signature verification failed.');
        }
        return $payload;
    }

    private function processStripeEvent(array $event): void
    {
        if (!in_array($event['type'] ?? null, ['checkout.session.completed', 'checkout.session.async_payment_succeeded'], true)) {
            return;
        }
        $session = $event['data']['object'] ?? [];
        $paymentId = $session['metadata']['payment_id'] ?? null;
        if (!is_string($paymentId) || !Str::isUuid($paymentId)) {
            return;
        }
        $payment = DB::table('payment_transactions')->where('id', $paymentId)->where('provider', 'stripe')->first();
        if (!$payment) {
            return;
        }
        if (!is_string($session['id'] ?? null)
            || ($payment->provider_reference !== null && !hash_equals($payment->provider_reference, $session['id']))) {
            throw new RuntimeException('Stripe session reference does not match the payment.');
        }
        if (($session['payment_status'] ?? null) !== 'paid') {
            return;
        }
        $this->assertAmount($payment, (int) ($session['amount_total'] ?? -1), strtoupper((string) ($session['currency'] ?? '')));
        $this->markPaid($paymentId, 'stripe');
    }

    private function processPayPalEvent(array $event): void
    {
        if (($event['event_type'] ?? null) !== 'PAYMENT.CAPTURE.COMPLETED') {
            return;
        }
        $resource = $event['resource'] ?? [];
        $orderId = $resource['supplementary_data']['related_ids']['order_id'] ?? null;
        if (!is_string($orderId) || $orderId === '' || ($resource['status'] ?? null) !== 'COMPLETED') {
            return;
        }
        $payment = DB::table('payment_transactions')
            ->where('provider', 'paypal')
            ->where('provider_reference', $orderId)
            ->first();
        if (!$payment) {
            return;
        }
        $this->assertAmount(
            $payment,
            (int) round(((float) ($resource['amount']['value'] ?? 0)) * 100),
            strtoupper((string) ($resource['amount']['currency_code'] ?? ''))
        );
        $this->markPaid($payment->id, 'paypal');
    }

    private function assertAmount(object $payment, int $amountCents, string $currency): void
    {
        if ($amountCents !== (int) $payment->amount_cents || $currency !== strtoupper((string) $payment->currency)) {
            throw new RuntimeException('Payment amount or currency does not match the VIP order.');
        }
    }

    private function markPaid(string $paymentId, string $provider): void
    {
        DB::transaction(function () use ($paymentId, $provider): void {
            $payment = DB::table('payment_transactions')->where('id', $paymentId)->lockForUpdate()->first();
            if (!$payment) {
                throw new RuntimeException('Payment transaction was not found.');
            }
            if ($payment->status === 'paid') {
                return;
            }
            $requestExists = DB::table('account_requests')
                ->where('id', $payment->account_request_id)
                ->where('type', 'donation')
                ->exists();
            if (!$requestExists) {
                throw new RuntimeException('VIP account request for this payment was not found.');
            }
            DB::table('payment_transactions')->where('id', $paymentId)->update([
                'status' => 'paid',
                'paid_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('account_requests')->where('id', $payment->account_request_id)->update([
                'payment_status' => 'paid',
                'payment_method' => $provider,
                'updated_at' => now(),
            ]);
        });
    }

    private function configured(string $key): bool
    {
        $value = config($key);
        return is_string($value) && trim($value) !== '';
    }

    private function assertCheckoutUrl(string $url, string $provider): void
    {
        $parts = parse_url($url);
        $host = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';
        $validHost = $provider === 'stripe'
            ? $host === 'checkout.stripe.com'
            : ($host === 'paypal.com' || str_ends_with($host, '.paypal.com'));
        if (($parts['scheme'] ?? null) !== 'https' || !$validHost) {
            throw new RuntimeException('The payment provider returned an invalid checkout URL.');
        }
    }
}
