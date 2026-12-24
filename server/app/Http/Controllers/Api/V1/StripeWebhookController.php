<?php

namespace App\Http\Controllers\Api\V1;

use App\Services\Game\ShopService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Group('Webhooks', description: 'Inbound signed webhooks from third-party payment providers.', weight: 125)]
class StripeWebhookController
{
    /**
     * Handle Stripe Checkout webhooks.
     *
     * Verifies the `Stripe-Signature` HMAC header and fulfils paid gold package orders on `checkout.session.completed` events.
     */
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
