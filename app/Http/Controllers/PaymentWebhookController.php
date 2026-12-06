<?php

namespace App\Http\Controllers;

use App\Payments\InvalidWebhookException;
use App\Payments\PaymentGatewayService;
use Illuminate\Http\Request;
use Nexus\Database\RuntimeMigrations;

class PaymentWebhookController extends Controller
{
    public function stripe(Request $request, PaymentGatewayService $payments)
    {
        return $this->handle('stripe', $request, $payments);
    }

    public function paypal(Request $request, PaymentGatewayService $payments)
    {
        return $this->handle('paypal', $request, $payments);
    }

    private function handle(string $provider, Request $request, PaymentGatewayService $payments)
    {
        RuntimeMigrations::ensurePaymentTables();
        try {
            $result = $payments->handleWebhook($provider, $request);
        } catch (InvalidWebhookException $exception) {
            return response()->json(['error' => $exception->getMessage()], 400);
        }

        return response()->json(['status' => $result]);
    }
}
