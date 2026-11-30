<?php

namespace App\Http\Controllers\Api\V1;

use App\Services\Game\ShopService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StripeWebhookController
{
    public function __invoke(Request $request, ShopService $shop): JsonResponse
    {
        $secret = (string) config('game.stripe.webhook_secret');
        if ($secret === '' || ! ShopService::verifyStripeSignature($request->getContent(), (string) $request->header('Stripe-Signature'), $secret)) {
            return response()->json(['message' => 'Bad signature.'], 400);
        }
        $event = $request->json()->all();
        if (($event['type'] ?? '') === 'checkout.session.completed') {
            $session = $event['data']['object'] ?? [];
            if (($session['payment_status'] ?? '') === 'paid' && ($orderId = (int) ($session['metadata']['order_id'] ?? 0))) {
                $shop->fulfil($orderId, (string) ($session['id'] ?? ''));
            }
        }

        return response()->json(['received' => true]);
    }
}
