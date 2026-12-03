<?php
/**
 * Callback fra QuickPay — kaldes, når et kort er godkendt (abonnement),
 * eller når et årligt træk er afgjort (betaling).
 *
 * Svaret tjekkes mod kontoens private nøgle (QuickPay-Checksum-Sha256);
 * uden gyldig signatur sker der intet. Selve rettelserne ligger i
 * includes/kontingent.php og er sikre at køre flere gange — QuickPay
 * prøver igen, hvis vi ikke svarer 200.
 */

require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/kontingent.php';

header('Content-Type: text/plain; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('POST');
}

$body = (string)file_get_contents('php://input');

if (!qp_callback_ok($body, (string)($_SERVER['HTTP_QUICKPAY_CHECKSUM_SHA256'] ?? ''))) {
    error_log('kontingent-callback: ugyldig signatur');
    http_response_code(403);
    exit('Ugyldig signatur');
}

$data = json_decode($body, true);

if (!is_array($data)) {
    http_response_code(400);
    exit('Ugyldig JSON');
}

$type = (string)($data['type'] ?? ($_SERVER['HTTP_QUICKPAY_RESOURCE_TYPE'] ?? ''));

try {
    if (strcasecmp($type, 'Subscription') === 0) {
        kontingent_opdater_aftale($pdo, $data);
    } elseif (strcasecmp($type, 'Payment') === 0) {
        kontingent_opdater_betaling($pdo, $data);
    }
} catch (Throwable $t) {
    // 500 får QuickPay til at prøve igen senere.
    error_log('kontingent-callback: ' . $t->getMessage());
    http_response_code(500);
    exit('Fejl');
}

echo 'OK';
