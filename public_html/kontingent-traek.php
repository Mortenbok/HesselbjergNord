<?php
/**
 * Det årlige kontingenttræk. Startes hver morgen af GitHub Actions
 * (.github/workflows/kontingent.yml), men gør kun noget, når trækdatoen er
 * nået — og trækker aldrig samme husstand to gange for samme år. Se
 * kontingent_koersel() i includes/kontingent.php.
 *
 * Kræver headeren X-Kontingent-Token med værdien 'kontingent_cron_token'
 * fra config.local.php (samme værdi som GitHub-secret KONTINGENT_TOKEN).
 * Svarer med JSON til loggen.
 */

require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/kontingent.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$token = qp_config()['cron_token'];
$sendt = (string)($_SERVER['HTTP_X_KONTINGENT_TOKEN'] ?? '');

if ($token === '' || !hash_equals($token, $sendt)) {
    http_response_code(403);
    echo json_encode(['fejl' => 'Adgang nægtet.']);
    exit;
}

// Kørslen må ikke stoppe halvvejs, fordi forbindelsen lukkes.
ignore_user_abort(true);
set_time_limit(300);

// Kun én kørsel ad gangen — ellers kunne to samtidige kørsler begge nå
// at trække samme husstand.
$laas = (string)$pdo->query("SELECT GET_LOCK('hbn_kontingent', 0)")->fetchColumn();

if ($laas !== '1') {
    echo json_encode(['besked' => 'En anden kørsel er i gang.']);
    exit;
}

try {
    echo json_encode(kontingent_koersel($pdo, admin_base_url()), JSON_UNESCAPED_UNICODE);
} finally {
    $pdo->query("SELECT RELEASE_LOCK('hbn_kontingent')");
}
