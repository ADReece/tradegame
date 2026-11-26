<?php
/**
 * Stripe webhook endpoint. Point Stripe at /payments/webhook.php and subscribe to
 * checkout.session.completed. The signing secret goes in config stripe.webhook_secret.
 */
require dirname(__DIR__) . '/includes/bootstrap.php';
header('Content-Type: application/json');

$payload = file_get_contents('php://input') ?: '';
$sig = $_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '';
if (!stripe_enabled() || !stripe_verify_signature($payload, $sig, (string)config('stripe.webhook_secret'))) {
    http_response_code(400);
    echo json_encode(['error' => 'bad signature']);
    exit;
}
$event = json_decode($payload, true);
if (($event['type'] ?? '') === 'checkout.session.completed') {
    $session = $event['data']['object'] ?? [];
    $orderId = (int)($session['metadata']['order_id'] ?? $session['client_reference_id'] ?? 0);
    if ($orderId && ($session['payment_status'] ?? '') === 'paid') {
        gold_order_fulfil($orderId, (string)($session['id'] ?? ''));
    }
}
echo json_encode(['received' => true]);
