<?php
/**
 * Prøver QuickPay-opsætningen af — uden at røre databasen.
 *
 *   php tools/quickpay/proev-quickpay.php                    alle trin
 *   php tools/quickpay/proev-quickpay.php --uden-abonnement  spring trin 4 over
 *
 * Trin:
 *   1. Nøglerne i public_html/includes/config.local.php er sat (og et
 *      færdigt kontingent_cron_token at kopiere, hvis det mangler).
 *   2. Foreningens oplysninger til betingelserne (CVR m.m.).
 *   3. GET /subscriptions — API-nøglen virker og må se abonnementer.
 *   4. Opretter et engangsabonnement, laver et betalingslink, slår det op og
 *      LUKKER det igen med det samme. Der indtastes intet kort, så der
 *      trækkes intet. Abonnementet står bagefter som annulleret i QuickPay
 *      Manager (QuickPay sletter aldrig noget).
 *   5. Selvtest af tjekket af callbacks (HMAC-SHA256 med den private nøgle).
 *
 * Nøglerne skrives ALDRIG ud — kun deres længde.
 *
 * Får du en certifikatfejl på Windows, så hent cacert.pem fra
 * https://curl.se/docs/caextract.html og kør med
 *   php -d curl.cainfo=C:\sti\til\cacert.pem tools/quickpay/proev-quickpay.php
 */

const ROD = __DIR__ . '/../..';

require_once ROD . '/public_html/includes/quickpay.php';
require_once ROD . '/public_html/includes/forening.php';

$udenAbonnement = in_array('--uden-abonnement', $argv, true);
$fejl = 0;

function linje(string $navn, string $vaerdi): void
{
    // mb_strlen: printf tæller bytes, og så skrider kolonnen ved æ, ø, å og "…".
    echo '  ', $navn, str_repeat(' ', max(1, 25 - mb_strlen($navn))), $vaerdi, "\n";
}

function sat(string $v): string
{
    return $v !== '' ? 'sat (' . strlen($v) . ' tegn)' : 'MANGLER';
}

/** Hint, hvis fejlen ligner maskinens certifikatliste og ikke QuickPay. */
function certifikat_hint(string $fejl): void
{
    if (stripos($fejl, 'certificate') !== false || stripos($fejl, 'SSL') !== false) {
        echo "\n   Det ligner maskinens certifikatliste, ikke nøglen. Kør med\n";
        echo "   php -d curl.cainfo=C:\\sti\\til\\cacert.pem tools/quickpay/proev-quickpay.php\n";
        echo "   (cacert.pem fra https://curl.se/docs/caextract.html).\n";
    }
}

/* --- 1. Nøgler --- */
$c = qp_config();

echo "QuickPay-opsætning\n", str_repeat('-', 60), "\n";
echo "1. Nøgler i public_html/includes/config.local.php\n";
linje('quickpay_api_key', sat($c['api_key']));
linje('quickpay_private_key', sat($c['private_key']));
linje('kontingent_cron_token', sat($c['cron_token']));

if ($c['cron_token'] === '') {
    $nyt = bin2hex(random_bytes(24));
    echo "\n   Et færdigt token (samme værdi to steder):\n";
    echo "     config.local.php:  'kontingent_cron_token' => '", $nyt, "',\n";
    echo "     GitHub-secret:     KONTINGENT_TOKEN = ", $nyt, "\n";
    $fejl++;
} elseif (strlen($c['cron_token']) < 32) {
    echo "\n   kontingent_cron_token er kort. Brug mindst 32 tegn.\n";
}

if ($c['api_key'] === '' || $c['private_key'] === '') {
    echo "\n   Find nøglerne i https://manage.quickpay.net → Settings → Integration:\n";
    echo "     API-nøgle:     under \"API users\" (den API-bruger, siden bruger)\n";
    echo "     Private nøgle: \"Private key\" på kontoen — IKKE API-nøglen\n";
    echo "   Skriv dem i config.local.php og kør igen.\n";
    exit(1);
}

if ($c['api_key'] === $c['private_key']) {
    echo "\n   ADVARSEL: API-nøglen og den private nøgle er ens. Callbacks signeres\n";
    echo "   med kontoens PRIVATE nøgle — tjek, at den rigtige står i config.\n";
    $fejl++;
}

/* --- 2. Foreningens oplysninger --- */
echo "\n2. Foreningens oplysninger (betingelserne)\n";
$k = forening_kontakt();
linje('Navn', $k['navn']);
linje('CVR', $k['cvr'] !== '' ? $k['cvr'] : 'MANGLER — sæt FORENING_CVR i includes/forening.php');
linje('Adresse', $k['adresse']);
linje('Mail', $k['mail']);
linje('Telefon', $k['telefon'] !== '' ? $k['telefon'] : 'MANGLER');

if ($k['cvr'] === '' || $k['telefon'] === '') {
    echo "   Clearhaus kræver CVR og telefon på siden, før kortbetaling godkendes.\n";
    $fejl++;
}

/* --- 3. Forbindelse og nøgle --- */
// Ikke /ping: en API-bruger med begrænsede rettigheder får 401 på /ping og
// /account, selv om nøglen virker. /subscriptions er det, siden bruger.
echo "\n3. GET /subscriptions\n";
$ping = qp_kald('GET', '/subscriptions?page_size=1');

if (!$ping['ok']) {
    echo '   FEJLEDE: ', $ping['fejl'], "\n";

    if (in_array($ping['status'], [401, 403], true)) {
        echo "   ", $ping['status'], ": API-nøglen er forkert, eller API-brugeren må ikke se abonnementer.\n";
    }

    certifikat_hint($ping['fejl']);
    exit(1);
}

echo "   OK — API-nøglen virker og må se abonnementer\n";

/* --- 4. Engangsabonnement --- */
if ($udenAbonnement) {
    echo "\n4. Engangsabonnement — sprunget over (--uden-abonnement)\n";
} else {
    echo "\n4. Engangsabonnement (oprettes og lukkes igen)\n";
    $ordre = 'hbnT' . date('ymdHis');
    $base = 'https://' . FORENING_WEB;

    $sub = qp_kald('POST', '/subscriptions', [
        'order_id' => $ordre,
        'currency' => 'DKK',
        'description' => 'Prøve fra proev-quickpay.php — lukkes straks',
    ]);

    if (!$sub['ok'] || empty($sub['data']['id'])) {
        echo '   POST /subscriptions FEJLEDE: ', $sub['fejl'], "\n";

        if ($sub['status'] === 403) {
            echo "   403: API-brugeren må ikke oprette abonnementer. Bruger du nøglen fra\n";
            echo "   den indbyggede bruger \"Payment Window\"? Den er begrænset. Lav en ny\n";
            echo "   API-bruger under Settings → Integration → API users, og giv den adgang\n";
            echo "   til abonnementer og betalinger.\n";
        }

        exit(1);
    }

    $id = (int)$sub['data']['id'];
    $d = $sub['data'];
    linje('POST /subscriptions', 'id ' . $id . ', ordre ' . $ordre);

    $forventet = ['type' => 'Subscription', 'currency' => 'DKK', 'order_id' => $ordre, 'accepted' => false];

    foreach ($forventet as $felt => $vaerdi) {
        $faaet = $d[$felt] ?? null;
        $ok = is_string($vaerdi) ? strcasecmp((string)$faaet, $vaerdi) === 0 : $faaet === $vaerdi;
        linje('  ' . $felt, var_export($faaet, true) . ($ok ? '' : '   ← forventede ' . var_export($vaerdi, true)));
        $fejl += $ok ? 0 : 1;
    }

    linje('  state', (string)($d['state'] ?? '?'));
    linje('  test_mode', var_export($d['test_mode'] ?? null, true));

    $link = qp_kald('PUT', '/subscriptions/' . $id . '/link', [
        'amount' => 100,
        'language' => 'da',
        'continue_url' => $base . '/kontingent.php?retur=ok',
        'cancel_url' => $base . '/kontingent.php?retur=annulleret',
        'callback_url' => $base . '/kontingent-callback.php',
    ]);

    if ($link['ok'] && !empty($link['data']['url'])) {
        linje('PUT …/link', 'OK — ' . preg_replace('#^(https://[^/]+/).*#', '$1…', (string)$link['data']['url']));
    } else {
        echo '   PUT /subscriptions/', $id, '/link FEJLEDE: ', $link['fejl'] ?: 'intet "url" i svaret', "\n";
        $fejl++;
    }

    $opslag = qp_kald('GET', '/subscriptions/' . $id);

    if ($opslag['ok']) {
        linje('GET /subscriptions/{id}', 'OK — metadata: '
            . (array_key_exists('metadata', $opslag['data']) ? 'findes' : 'MANGLER (kortteksten bliver tom)'));
    } else {
        echo '   GET /subscriptions/', $id, ' FEJLEDE: ', $opslag['fejl'], "\n";
        $fejl++;
    }

    $luk = qp_kald('POST', '/subscriptions/' . $id . '/cancel');

    if ($luk['ok']) {
        linje('POST …/cancel', 'OK — state ' . (string)($luk['data']['state'] ?? '?'));
    } elseif ($luk['status'] === 400 && stripos($luk['fejl'], 'wrong state') !== false) {
        // Et abonnement uden kort (state "initial") kan QuickPay ikke lukke.
        // Det kan heller aldrig trækkes, så det er ufarligt at lade stå.
        linje('POST …/cancel', 'OK — intet kort på, kan ikke trækkes (QuickPay lukker kun godkendte)');
    } else {
        echo '   POST /subscriptions/', $id, '/cancel FEJLEDE: ', $luk['fejl'], "\n";
        echo "   Luk abonnement ", $id, " i hånden i QuickPay Manager.\n";
        $fejl++;
    }
}

/* --- 5. Callback-signatur --- */
echo "\n5. Selvtest af callback-signaturen\n";
$krop = '{"id":1,"type":"Subscription","accepted":true,"order_id":"hbnA000000"}';
$rigtig = hash_hmac('sha256', $krop, $c['private_key']);
$tests = [
    'rigtig signatur godtages' => qp_callback_ok($krop, $rigtig) === true,
    'store bogstaver godtages' => qp_callback_ok($krop, strtoupper($rigtig)) === true,
    'ændret indhold afvises' => qp_callback_ok($krop . ' ', $rigtig) === false,
    'forkert nøgle afvises' => qp_callback_ok($krop, hash_hmac('sha256', $krop, $c['api_key'])) === false,
    'tom signatur afvises' => qp_callback_ok($krop, '') === false,
];

foreach ($tests as $navn => $ok) {
    linje($navn, $ok ? 'OK' : 'FEJL');
    $fejl += $ok ? 0 : 1;
}

echo "\n", str_repeat('-', 60), "\n";

if ($fejl > 0) {
    echo $fejl, " ting skal ordnes — se ovenfor.\n";
    exit(1);
}

echo "Alt i orden. Næste skridt: tilmeld et testkort på kontingent.php\n";
echo "(se \"QuickPay — fra test til drift\" i README.md).\n";
