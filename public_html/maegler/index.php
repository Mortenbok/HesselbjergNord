<?php
/**
 * Indgangen fra mæglerens link: /maegler/K7M2-P9QX-4HTW-8RNC
 *
 * Koden læses fra sidste del af adressen — det virker både, når
 * .htaccess herinde sender adressen hertil med mod_rewrite, og når den
 * kommer via ErrorDocument. Mægleren logges ind og sendes videre til
 * maegler.php, så koden ikke bliver stående i adresselinjen.
 */

require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/db.php';
require_once dirname(__DIR__) . '/includes/maegler.php';

header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store, private');

$sti = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
$kode = basename(rtrim($sti, '/'));

if ($kode === 'maegler' || $kode === 'index.php') {
    $kode = (string)($_GET['k'] ?? '');
}

$svar = maegler_log_ind($pdo, $kode);

header('Location: ' . ($svar === 'ok' ? '/maegler.php' : '/maegler.php?fejl=' . $svar), true, 303);
exit;
