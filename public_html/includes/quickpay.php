<?php
/**
 * QuickPay — forbindelsen til betalingsgatewayen (API v10).
 *
 * Nøglerne står i includes/config.local.php, som kun ligger på serveren:
 *   'quickpay_api_key'     API-nøglen til en API-bruger (Manager → Indstillinger → Integration)
 *   'quickpay_private_key' kontoens private nøgle — bruges til at tjekke callbacks
 *
 * Mangler nøglerne, er kortbetaling slået fra, og siderne siger det.
 *
 * Beløb er i øre (mindste enhed), som QuickPay forventer.
 *
 * Testkort (virker, når testtilstand er slået til i QuickPay Manager):
 *   1000 0000 0000 0008  Visa, godkendt
 *   1000 0000 0000 0065  Visa, godkendt — men det årlige træk afvises
 *   1000 0200 0000 0006  Dankort, godkendt
 */

const QP_API = 'https://api.quickpay.net';

/** Nøglerne fra config.local.php. */
function qp_config(): array
{
    static $config = null;

    // Kun til afprøvning: et script kan lægge falske nøgler her. Kan ikke
    // sættes udefra — $GLOBALS fyldes aldrig fra forespørgslen.
    if (isset($GLOBALS['qp_afproevning']['config'])) {
        return $GLOBALS['qp_afproevning']['config'];
    }

    if ($config === null) {
        $fil = __DIR__ . '/config.local.php';
        $alt = is_readable($fil) ? (array)require $fil : [];
        $config = [
            'api_key' => trim((string)($alt['quickpay_api_key'] ?? '')),
            'private_key' => trim((string)($alt['quickpay_private_key'] ?? '')),
            'cron_token' => trim((string)($alt['kontingent_cron_token'] ?? '')),
        ];
    }

    return $config;
}

/** Er QuickPay sat op? */
function qp_klar(): bool
{
    $c = qp_config();

    return $c['api_key'] !== '' && $c['private_key'] !== '';
}

/**
 * Ét kald til QuickPay. Returnerer ['ok' => bool, 'status' => int,
 * 'data' => array, 'fejl' => string].
 */
function qp_kald(string $metode, string $sti, array $data = [], array $headers = []): array
{
    $c = qp_config();

    if ($c['api_key'] === '') {
        return ['ok' => false, 'status' => 0, 'data' => [], 'fejl' => 'QuickPay er ikke sat op.'];
    }

    // Kun til afprøvning: falske svar i stedet for et rigtigt kald.
    if (isset($GLOBALS['qp_afproevning']['kald'])) {
        return ($GLOBALS['qp_afproevning']['kald'])($metode, $sti, $data, $headers);
    }

    $ch = curl_init(QP_API . $sti);
    $hoveder = array_merge([
        'Accept-Version: v10',
        'Accept: application/json',
        'Content-Type: application/json',
    ], $headers);

    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $metode,
        CURLOPT_USERPWD => ':' . $c['api_key'],
        CURLOPT_HTTPHEADER => $hoveder,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_CONNECTTIMEOUT => 10,
    ]);

    if ($metode !== 'GET') {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data, JSON_UNESCAPED_UNICODE));
    }

    $svar = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $curlFejl = curl_error($ch);
    curl_close($ch);

    if ($svar === false) {
        return ['ok' => false, 'status' => 0, 'data' => [], 'fejl' => 'Ingen forbindelse til QuickPay: ' . $curlFejl];
    }

    $json = json_decode((string)$svar, true);
    $json = is_array($json) ? $json : [];
    $ok = $status >= 200 && $status < 300;

    return [
        'ok' => $ok,
        'status' => $status,
        'data' => $json,
        'fejl' => $ok ? '' : 'QuickPay svarede ' . $status . ': ' . (string)($json['message'] ?? substr((string)$svar, 0, 200)),
    ];
}

/**
 * Er callbacken ægte? QuickPay signerer hele den rå body med kontoens
 * private nøgle (HMAC-SHA256) i headeren QuickPay-Checksum-Sha256.
 */
function qp_callback_ok(string $body, string $checksum): bool
{
    $noegle = qp_config()['private_key'];

    if ($noegle === '' || $checksum === '') {
        return false;
    }

    return hash_equals(hash_hmac('sha256', $body, $noegle), strtolower(trim($checksum)));
}

/** Den seneste operation på en betaling eller et abonnement fra QuickPay. */
function qp_sidste_operation(array $ressource): array
{
    $ops = (array)($ressource['operations'] ?? []);

    return $ops !== [] ? (array)end($ops) : [];
}

/** "Visa •••• 0008" ud fra kortoplysningerne på et abonnement. */
function qp_kort_tekst(array $ressource): string
{
    $m = (array)($ressource['metadata'] ?? []);
    $maerke = trim((string)($m['brand'] ?? ''));
    $sidste = trim((string)($m['last4'] ?? ''));

    if ($maerke === '' && $sidste === '') {
        return '';
    }

    $navne = ['visa' => 'Visa', 'mastercard' => 'Mastercard', 'dankort' => 'Dankort',
              'visa-dk' => 'Visa/Dankort', 'maestro' => 'Maestro', 'amex' => 'American Express'];
    $maerke = $navne[strtolower($maerke)] ?? ucfirst($maerke);

    return trim($maerke . ($sidste !== '' ? ' •••• ' . $sidste : ''));
}
