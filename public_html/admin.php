<?php
/**
 * Admin — bestyrelsens overblik over husstandene.
 *
 * Én række pr. sommerhus og én linje pr. person: hvem der bor der
 * (beboerkartoteket), og om hver person har et login. Hver person får sin
 * egen kode på sin egen mail — se admin_send_kode() i includes/admin.php.
 *
 * Erstatter beboerkartotek.php og adgangskort.php, der nu sender hertil.
 *
 * INDEHOLDER PERSONOPLYSNINGER. Kræver login som bestyrelsesmedlem og er
 * noindex.
 */

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/mail.php';
require_once __DIR__ . '/includes/admin.php';
require_once __DIR__ . '/includes/ejertjek.php';
require_once __DIR__ . '/includes/maegler.php';
require_once __DIR__ . '/includes/kontingent.php';

auth_require('index.html');

$user = auth_user();

if (!beboer_can_manage($user)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Kun bestyrelsen har adgang til denne side.');
}

$e = 'beboer_e';
$soeg = trim((string)($_GET['s'] ?? $_POST['s'] ?? ''));
$vis = (string)($_GET['vis'] ?? $_POST['vis'] ?? '');

/** Tilbage til listen med samme filter og en besked. Så kan et genindlæs ikke sende igen. */
$tilbage = static function (string $besked, string $fejl = '', string $runde = '', string $anker = '') use ($soeg, $vis): void {
    $q = array_filter(['s' => $soeg, 'vis' => $vis, 'runde' => $runde, 'besked' => $besked, 'fejl' => $fejl], 'strlen');
    header('Location: admin.php' . ($q ? '?' . http_build_query($q) : '') . ($anker !== '' ? '#' . $anker : ''), true, 303);
    exit;
};

$huse = admin_husstande($pdo);

// Ejertjekket fra OIS: farven regnes her, mod kartoteket som det ser ud
// lige nu, så en rettelse under Ret slår igennem med det samme.
$ejertjek = ejertjek_alle($pdo);

foreach ($huse as $noegle => &$h) {
    $h['bfe'] = ejertjek_bfe($h);
    $h['ejertjek'] = ejertjek_status($h, $ejertjek[$noegle] ?? null, $h['bfe']);
}
unset($h);

// Kontingent: hvilke husstande har betalt i år — med kort eller via bank.
$kAar = (int)date('Y');
// $kBetaltHuse: husstand => betalingen ('metode', 'afgjort_at'). $kKortHuse:
// husstande med et aktivt kort — de trækkes på trækdatoen.
$kStmt = $pdo->prepare(
    "SELECT husstand, metode, afgjort_at FROM kontingent_betaling WHERE aar = :aar AND status = 'betalt'"
);
$kStmt->execute([':aar' => $kAar]);
$kBetaltHuse = [];

foreach ($kStmt->fetchAll() as $r) {
    $kBetaltHuse[$r['husstand']] = $r;
}

$kKortHuse = array_fill_keys(
    $pdo->query("SELECT husstand FROM kontingent_aftale WHERE status = 'aktiv'")->fetchAll(PDO::FETCH_COLUMN),
    true
);

// Betalingsfristen er årets trækdato. Så mange dage er der gået siden.
$kFrist = kontingent_traekdag($pdo, $kAar);
$kDageOver = (int)floor((strtotime(date('Y-m-d')) - strtotime($kFrist)) / 86400);

/**
 * Husstandens kontingentstatus for i år, til boksen ved siden af Ejer:
 *   ok    grøn   betalt (i overgangsåret: alle)
 *   kort  blå    kort tilmeldt, ikke trukket endnu, under 14 dage over fristen
 *   nej   grå    ikke betalt, under 14 dage over fristen
 *   gul          ikke betalt, 14–20 dage over fristen
 *   roed         ikke betalt, 21 dage eller mere over fristen
 */
$kStatus = static function (array $h) use ($kBetaltHuse, $kKortHuse, $kAar, $kFrist, $kDageOver): array {
    $b = $kBetaltHuse[$h['noegle']] ?? null;
    $kort = isset($kKortHuse[$h['noegle']]);

    if ($b !== null) {
        return ['ok', 'Betalt', 'Kontingent ' . $kAar . ' betalt ' . ($b['metode'] === 'bank' ? 'via bank' : 'med kort')
            . ($b['afgjort_at'] ? ' ' . date('d-m-Y', strtotime((string)$b['afgjort_at'])) : '')];
    }

    // Overgangsåret: alle regnes som betalt — kontingentet er opkrævet på
    // den gamle måde. Gul og rød bruges først fra KONTINGENT_FOERSTE_KORTAAR.
    if ($kAar < KONTINGENT_FOERSTE_KORTAAR) {
        return ['ok', 'Betalt', $kAar . ' er overgangsår og regnes som betalt'
            . ($kort ? '. Kort tilmeldt — første træk ' . KONTINGENT_FOERSTE_KORTAAR . '.' : '.')];
    }

    $frist = 'Betalingsfrist ' . date('d-m-Y', strtotime($kFrist));

    if ($kDageOver >= KONTINGENT_ROED_DAGE) {
        return ['roed', 'Ikke betalt', $frist . ' — ' . $kDageOver . ' dage over'];
    }

    if ($kDageOver >= KONTINGENT_GUL_DAGE) {
        return ['gul', 'Ikke betalt', $frist . ' — ' . $kDageOver . ' dage over'];
    }

    return $kort
        ? ['kort', 'Kort tilmeldt', 'Kortet trækkes ' . date('d-m-Y', strtotime($kFrist)) . ($kDageOver >= 0 ? ' (trækkes nu)' : '')]
        : ['nej', 'Ikke betalt', $frist . ($kDageOver >= 0 ? ' — ' . $kDageOver . ' dage over' : '')];
};

/** Personer, der får koden ved en samlet udsendelse: har mail, intet login, aldrig fået en kode. */
$tilUdsendelse = [];

foreach ($huse as $h) {
    foreach (admin_mangler_login($h) as $p) {
        if ($p['sendt'] === null) {
            $tilUdsendelse[] = ['hus' => $h, 'person' => $p];
        }
    }
}

// Tallene på knapperne regnes på alle husstande, ikke kun dem der vises.
$filtre = [
    ''              => 'husstande',
    'ikke-oprettet' => 'nogen mangler login',
    'ingen-mail'    => 'ejer uden mail',
    'mangler'       => 'mangler hjemmeadresse',
    'problemer'     => 'mail/tlf kan ikke bruges',
    'bestyrelse'    => 'bestyrelse',
    'noter'         => 'med note',
    'uden-beboer'   => 'uden beboer',
    'ejer-forkert'  => 'ejer passer ikke med OIS',
    'kontingent'    => 'mangler kontingent ' . $kAar,
];

// Filteret på ejertjekket ligger her og ikke i admin_filter(), fordi det
// bruger farven, der er regnet ovenfor.
$passer = static fn(array $h, string $f): bool => match ($f) {
    'ejer-forkert' => $h['ejertjek']['farve'] === 'nej',
    // Husstande med beboere, der ikke har betalt årets kontingent.
    'kontingent' => $h['personer'] !== [] && $kStatus($h)[0] !== 'ok',
    default => admin_filter($h, $f),
};

$antal = [];

foreach (array_keys($filtre) as $f) {
    $antal[$f] = count(array_filter($huse, static fn($h) => $passer($h, $f)));
}

$viste = array_filter($huse, static fn($h) => $passer($h, $vis) && admin_soeg($h, $soeg));

/** Personerne i en husstand, som de vises: under "Bestyrelse" kun bestyrelsesmedlemmerne selv. */
$visPersoner = static fn(array $h): array => $vis === 'bestyrelse'
    ? array_values(array_filter($h['personer'], static fn($p) => (int)$p['bestyrelse'] === 1))
    : $h['personer'];

/**
 * Personer, der får koden ved "Send login til de udsøgte": dem i søgningen
 * eller filteret, der har en mail og intet login. Også dem, der har fået en
 * kode før uden at bruge den — de får en ny, og den gamle dør. Dem med et
 * login springes over, så ingen bliver lukket ude ved et uheld.
 *
 * Der sendes ADMIN_SEND_AD_GANGEN ad gangen. $runde er tidspunktet for
 * første tryk; den, der har fået en kode siden da, får ikke en til.
 */
$runde = (string)($_GET['runde'] ?? $_POST['runde'] ?? '');

if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $runde)) {
    $runde = '';
}

$tilUdsoegte = [];

foreach ($viste as $h) {
    foreach (admin_mangler_login(['personer' => $visPersoner($h)]) as $p) {
        $fikIDenneRunde = $runde !== '' && $p['kode_sendt_at'] !== null && $p['kode_sendt_at'] >= $runde;

        if (!$fikIDenneRunde) {
            $tilUdsoegte[] = ['hus' => $h, 'person' => $p];
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!auth_csrf_valid($_POST['csrf_token'] ?? null)) {
        $tilbage('', 'Sessionen er udløbet. Genindlæs siden, og prøv igen.');
    }

    // Den enkelte husstand får sin kode fra beboer-ret.php (Ret). Her er
    // kun den samlede udsendelse.
    $base = admin_base_url();
    $handling = (string)($_POST['handling'] ?? '');

    if ($handling === 'send-alle' || $handling === 'send-udsoegte') {
        $udsoegte = $handling === 'send-udsoegte';

        // Første tryk i en runde: husk tidspunktet (databasens ur, samme
        // som kode_sendt_at), så næste tryk ikke sender til de samme igen.
        if ($udsoegte && $runde === '') {
            $runde = (string)$pdo->query('SELECT NOW()')->fetchColumn();
        }

        $liste = $udsoegte ? $tilUdsoegte : $tilUdsendelse;
        $sendt = 0;
        $fejlede = [];

        foreach (array_slice($liste, 0, ADMIN_SEND_AD_GANGEN) as $t) {
            $svar = admin_send_kode($pdo, $t['hus'], $t['person'], $base, (int)$user['id']);

            if ($svar['ok']) {
                $sendt++;
            } else {
                $fejlede[] = $t['person']['kontaktperson'] . ' (' . $t['hus']['adresse'] . ')';
            }
        }

        $tilbage(
            'Koden er sendt til ' . $sendt . ' person' . ($sendt === 1 ? '' : 'er') . '.',
            $fejlede !== []
                ? 'Mailen kunne ikke sendes til: ' . implode(', ', array_slice($fejlede, 0, 8))
                    . (count($fejlede) > 8 ? ' m.fl.' : '')
                : '',
            // Runden følger med tilbage, så de, der lige har fået en kode,
            // ikke tælles med igen. Ny søgning eller nyt filter = ny runde.
            $udsoegte ? $runde : ''
        );
    }

    // Ejendomsmæglere: et personligt link, der virker i MAEGLER_TIMER timer.
    // Kontingent: beløb og trækdato.
    if ($handling === 'kontingent-indstil') {
        $raa = str_replace(['.', ' ', 'kr'], '', trim((string)($_POST['k_beloeb'] ?? '')));
        $raa = str_replace(',', '.', $raa);
        $dag = (int)($_POST['k_dag'] ?? 0);
        $maaned = (int)($_POST['k_maaned'] ?? 0);

        if (!is_numeric($raa) || (float)$raa <= 0 || (float)$raa > 100000) {
            $tilbage('', 'Skriv kontingentet som et beløb i kroner, fx 1.250,00.', '', 'kontingent');
        }

        if ($maaned < 1 || $maaned > 12 || $dag < 1 || $dag > (int)date('t', mktime(0, 0, 0, $maaned, 1, 2028))) {
            $tilbage('', 'Trækdatoen findes ikke.', '', 'kontingent');
        }

        $oere = (int)round((float)$raa * 100);
        kontingent_gem_indstilling($pdo, 'kontingent_beloeb', (string)$oere, (string)$user['display_name']);
        kontingent_gem_indstilling($pdo, 'kontingent_traekdato', sprintf('%02d-%02d', $maaned, $dag), (string)$user['display_name']);
        $tilbage('Kontingentet er sat til ' . kontingent_kr($oere) . ', og trækdatoen til '
            . $dag . '. ' . ['', 'januar', 'februar', 'marts', 'april', 'maj', 'juni', 'juli', 'august',
                'september', 'oktober', 'november', 'december'][$maaned] . '.', '', '', 'kontingent');
    }

    // Kassereren registrerer en betaling via bank.
    if ($handling === 'kontingent-bank') {
        $hus = admin_hus($pdo, (string)($_POST['k_adresse'] ?? ''));
        $aar = (int)($_POST['k_aar'] ?? 0);
        $raa = str_replace(',', '.', str_replace(['.', ' ', 'kr'], '', trim((string)($_POST['k_bank_beloeb'] ?? ''))));

        if ($hus === null || $hus['personer'] === []) {
            $tilbage('', 'Adressen blev ikke fundet blandt husstandene. Vælg den fra listen.', '', 'kontingent');
        }

        if ($aar < 2020 || $aar > (int)date('Y') + 1) {
            $tilbage('', 'Året ser forkert ud.', '', 'kontingent');
        }

        if (!is_numeric($raa) || (float)$raa <= 0) {
            $tilbage('', 'Skriv det beløb, der er betalt, fx 1.250,00.', '', 'kontingent');
        }

        $svar = kontingent_registrer_bank($pdo, $hus, $aar, (int)round((float)$raa * 100), (string)$user['display_name']);
        $svar['ok']
            ? $tilbage($hus['adresse'] . ' er registreret som betalt for ' . $aar . ' via bank.', '', '', 'kontingent')
            : $tilbage('', $svar['fejl'], '', 'kontingent');
    }

    if ($handling === 'kontingent-bank-slet') {
        $b = kontingent_slet_bank($pdo, (int)($_POST['betaling_id'] ?? 0));
        $b
            ? $tilbage('Bankbetalingen for ' . $b['adresse'] . ' (' . $b['aar'] . ') er fjernet.', '', '', 'kontingent')
            : $tilbage('', 'Betalingen blev ikke fundet.', '', 'kontingent');
    }

    if ($handling === 'kontingent-afmeld') {
        $stmt = $pdo->prepare("SELECT * FROM kontingent_aftale WHERE id = :id AND status = 'aktiv'");
        $stmt->execute([':id' => (int)($_POST['aftale_id'] ?? 0)]);
        $aftale = $stmt->fetch();

        if ($aftale && kontingent_luk_aftale($pdo, $aftale, 'afmeldt', (string)$user['display_name'] . ' (bestyrelsen)')) {
            $tilbage('Kortet for ' . $aftale['adresse'] . ' er afmeldt.', '', '', 'kontingent');
        }

        $tilbage('', 'Kortet kunne ikke afmeldes. Prøv igen om lidt.', '', 'kontingent');
    }

    if ($handling === 'maegler-send') {
        $svar = maegler_send($pdo, [
            'mail' => $_POST['maegler_mail'] ?? '',
            'navn' => $_POST['maegler_navn'] ?? '',
            'firma' => $_POST['maegler_firma'] ?? '',
            'ejendom' => $_POST['maegler_ejendom'] ?? '',
        ], $base, $user);

        if ($svar['ok']) {
            $tilbage('Mæglerlinket er sendt til ' . $svar['mail'] . '. Det virker til '
                . maegler_tid($svar['udloeber']) . '.', '', '', 'maegler');
        }

        $tilbage('', $svar['fejl'], '', 'maegler');
    }

    if ($handling === 'maegler-luk') {
        maegler_luk($pdo, (int)($_POST['maegler_id'] ?? 0));
        $tilbage('Mæglerlinket er lukket.', '', '', 'maegler');
    }

    $tilbage('', 'Ukendt handling.');
}


// Hvornår OIS sidst blev spurgt — står under tabellen.
$sidstTjekket = $ejertjek ? max(array_column($ejertjek, 'tjekket_at')) : null;
$csrf = auth_csrf_token();
$besked = (string)($_GET['besked'] ?? '');
$fejl = (string)($_GET['fejl'] ?? '');
$naesteBunke = min(count($tilUdsendelse), ADMIN_SEND_AD_GANGEN);
$naesteUdsoegte = min(count($tilUdsoegte), ADMIN_SEND_AD_GANGEN);
$erUdsoegt = $soeg !== '' || $vis !== '';
$maeglere = maegler_liste($pdo);

// Kontingent: tal og lister til panelet. ($kAar og $kBetaltHuse er sat øverst.)
$kBeloeb = kontingent_beloeb($pdo);
$kDato = kontingent_traekdato($pdo);
$kStmt = $pdo->prepare(
    "SELECT a.*, (SELECT b.status FROM kontingent_betaling b
                   WHERE b.husstand = a.husstand AND b.aar = :aar
                   ORDER BY FIELD(b.status, 'betalt', 'afventer', 'afvist'), b.id DESC LIMIT 1) AS aarets_status
       FROM kontingent_aftale a WHERE a.status = 'aktiv' ORDER BY a.adresse"
);
$kStmt->execute([':aar' => $kAar]);
$kAftaler = $kStmt->fetchAll();
usort($kAftaler, static fn($a, $b) => strnatcasecmp($a['adresse'], $b['adresse']));
$kStmt = $pdo->prepare(
    "SELECT COUNT(*) AS antal, COALESCE(SUM(beloeb), 0) AS sum, COALESCE(SUM(metode = 'bank'), 0) AS bank
       FROM kontingent_betaling WHERE aar = :aar AND status = 'betalt'"
);
$kStmt->execute([':aar' => $kAar]);
$kBetalt = $kStmt->fetch();
$kOversigt = [
    'aftaler' => count($kAftaler), 'betalt' => (int)$kBetalt['antal'],
    'sum' => (int)$kBetalt['sum'], 'bank' => (int)$kBetalt['bank'],
    'mangler' => $antal['kontingent'],
];
$kStmt = $pdo->prepare(
    "SELECT * FROM kontingent_betaling WHERE metode = 'bank' AND aar >= :aar - 1 ORDER BY aar DESC, adresse"
);
$kStmt->execute([':aar' => $kAar]);
$kBank = $kStmt->fetchAll();
usort($kBank, static fn($a, $b) => [$b['aar'], 0] <=> [$a['aar'], 0] ?: strnatcasecmp($a['adresse'], $b['adresse']));
$kStmt = $pdo->prepare(
    "SELECT a.adresse, a.navn, a.mail, a.kort, COUNT(*) AS forsoeg,
            SUBSTRING_INDEX(GROUP_CONCAT(b.fejl ORDER BY b.id DESC SEPARATOR '\n'), '\n', 1) AS fejl
       FROM kontingent_betaling b JOIN kontingent_aftale a ON a.id = b.aftale_id
      WHERE b.aar = :aar AND b.status = 'afvist' AND a.status = 'aktiv'
        AND NOT EXISTS (SELECT 1 FROM kontingent_betaling x
                         WHERE x.husstand = b.husstand AND x.aar = b.aar AND x.status IN ('betalt', 'afventer'))
      GROUP BY a.id ORDER BY a.adresse"
);
$kStmt->execute([':aar' => $kAar]);
$kAfviste = $kStmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="da">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<title>Admin — Hesselbjerg Nord</title>
<link rel="icon" type="image/jpeg" href="favicon.jpg">
<style>
  * { margin: 0; padding: 0; box-sizing: border-box; }
  html, body { min-height: 100%; font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; }
  body {
    background: url('beach-bg.jpg') no-repeat center center fixed;
    background-size: cover; color: #fff; position: relative;
  }
  body::before { content: ""; position: fixed; inset: 0; background: rgba(0,0,0,0.55); z-index: 0; }
  nav {
    position: relative; z-index: 2; width: 100%; display: flex; align-items: center;
    justify-content: space-between; gap: 10px; padding: 20px 15px;
    background: linear-gradient(to bottom, rgba(0,0,0,0.45), transparent);
  }
  .nav-links { display: flex; justify-content: center; flex-wrap: wrap; gap: 10px; flex: 1; }
  nav a, .login-btn {
    color: #fff; text-decoration: none; font-size: 0.95rem; letter-spacing: 1px;
    padding: 8px 16px; border-radius: 20px;
  }
  nav a:hover, .login-btn:hover, nav a.active { background: rgba(255,255,255,0.18); }
  .nav-account { display: flex; align-items: center; gap: 10px; margin-right: 10px; white-space: nowrap; }
  .nav-user { font-size: 0.9rem; color: rgba(255,255,255,0.85); }
  .login-btn { background: rgba(255,255,255,0.08); border: 1px solid rgba(255,255,255,0.4); }

  .container { position: relative; z-index: 1; max-width: 1240px; margin: 0 auto; padding: 24px 20px 80px; }
  .panel {
    background: rgba(10, 20, 25, 0.55); border: 1px solid rgba(255,255,255,0.18);
    border-radius: 18px; padding: 24px; margin-bottom: 20px; backdrop-filter: blur(4px);
  }
  h1 { font-size: clamp(1.9rem, 4vw, 2.5rem); margin-bottom: 10px; }
  .lead { font-weight: 300; color: rgba(255,255,255,0.9); max-width: 72ch; line-height: 1.55; }
  .lead a, .smaat a { color: #cfe9ff; }
  .advarsel {
    margin-top: 14px; background: rgba(170, 120, 20, 0.25);
    border: 1px solid rgba(255, 200, 100, 0.4); border-radius: 12px;
    padding: 11px 14px; font-size: 0.9rem; line-height: 1.5;
  }
  .tal { display: flex; gap: 10px; flex-wrap: wrap; margin: 18px 0; }
  .tal a {
    padding: 10px 16px; background: rgba(255,255,255,0.06); text-decoration: none; color: #fff;
    border: 1px solid rgba(255,255,255,0.16); border-radius: 12px; display: block;
  }
  .tal a:hover, .tal a.valgt { background: rgba(150, 210, 255, 0.22); border-color: rgba(150,210,255,0.5); }
  .tal a.nul { opacity: 0.55; }
  .tal b { display: block; font-size: 1.3rem; }
  .tal span { font-size: 0.8rem; color: rgba(255,255,255,0.6); }
  .linje { display: flex; gap: 10px; flex-wrap: wrap; align-items: center; }
  form.soeg { display: flex; gap: 10px; flex: 1 1 420px; }
  input[type="search"] {
    flex: 1 1 260px; padding: 11px 14px; border-radius: 10px;
    border: 1px solid rgba(255,255,255,0.28); background: rgba(255,255,255,0.08);
    color: #fff; font: inherit;
  }
  button {
    background: rgba(255,255,255,0.12); color: #fff; padding: 11px 20px; font: inherit;
    border: 1px solid rgba(255,255,255,0.4); border-radius: 10px; cursor: pointer;
  }
  button:hover:not(:disabled) { background: rgba(255,255,255,0.2); }
  button:disabled { opacity: 0.5; cursor: default; }
  a.tilfoej, button.blaa {
    display: inline-block; text-decoration: none; color: #fff;
    background: rgba(70, 150, 225, 0.5); border: 1px solid rgba(150, 200, 255, 0.7);
    border-radius: 10px; padding: 10px 20px;
  }
  a.tilfoej:hover, button.blaa:hover:not(:disabled) { background: rgba(80, 165, 240, 0.65); }
  .besked { padding: 11px 14px; border-radius: 10px; margin-top: 14px; font-size: 0.93rem; line-height: 1.5; }
  .besked.ok { background: rgba(40,140,70,0.32); color: #dcffe4; }
  .besked.fejl { background: rgba(180,40,40,0.35); color: #ffdede; }

  .tabel-rum { overflow-x: auto; }
  table { width: 100%; border-collapse: collapse; min-width: 860px; font-size: 0.9rem; }
  th, td { text-align: left; padding: 11px; border-bottom: 1px solid rgba(255,255,255,0.12); vertical-align: top; }
  th { font-size: 0.74rem; letter-spacing: 1px; text-transform: uppercase; color: rgba(255,255,255,0.6); }
  td.hus { white-space: nowrap; font-weight: 600; width: 1%; }
  td.login { width: 1%; white-space: nowrap; }
  td.knap-celle { width: 1%; white-space: nowrap; padding-left: 4px; }
  /* Personer i samme husstand skilles med en stiplet linje, husstande med en hel. */
  tbody.husstand tr:not(:last-child) td:not([rowspan]) { border-bottom-style: dashed; }
  tbody.tom-hus td { color: rgba(255,255,255,0.6); }
  .person.medejer { color: rgba(255,255,255,0.78); }
  .navn { font-weight: 600; }
  .detalje { font-size: 0.84rem; color: rgba(255,255,255,0.78); margin-top: 2px; }
  .detalje a { color: #cfe9ff; text-decoration: none; }
  .detalje a:hover { text-decoration: underline; }
  .note { font-size: 0.8rem; color: rgba(255,210,150,0.85); margin-top: 2px; }
  .maerke {
    display: inline-block; padding: 1px 9px; border-radius: 20px; font-size: 0.76rem;
    border: 1px solid rgba(255,255,255,0.3); white-space: nowrap; vertical-align: 1px;
  }
  .maerke.best { background: rgba(80,160,230,0.3); border-color: rgba(150,200,255,0.6); }
  .maerke.vent { background: rgba(220,170,60,0.3); border-color: rgba(255,210,120,0.6); }
  .maerke.ja { background: rgba(80,190,120,0.3); border-color: rgba(140,230,170,0.6); }
  .maerke.nej { background: rgba(255,255,255,0.08); color: rgba(255,255,255,0.65); }
  .maerke.stop { background: rgba(200,60,60,0.32); border-color: rgba(255,150,150,0.65); }
  .smaat { font-size: 0.8rem; color: rgba(255,255,255,0.6); margin-top: 4px; }
  a.lille, button.lille, .ejer {
    display: inline-block; white-space: nowrap; font: inherit; font-size: 0.84rem;
    color: #cfe9ff; text-decoration: none; cursor: pointer; background: transparent;
    border: 1px solid rgba(255,255,255,0.28); border-radius: 8px; padding: 4px 12px;
  }
  a.lille:hover, button.lille:hover:not(:disabled), .ejer:hover { background: rgba(150,210,255,0.2); }
  button.ejer { color: rgba(255,255,255,0.7); border-style: dashed; }
  /* Ejertjekket mod OIS: grøn = en fra kartoteket står som ejer, rød = ingen. */
  a.ejer.ok { color: #dcffe4; background: rgba(60,170,95,0.4); border-color: rgba(140,230,170,0.75); }
  a.ejer.ok:hover { background: rgba(60,170,95,0.6); }
  a.ejer.nej { color: #ffe0e0; background: rgba(200,60,60,0.45); border-color: rgba(255,150,150,0.75); }
  a.ejer.nej:hover { background: rgba(200,60,60,0.65); }


  /* Ejendomsmæglere — knappen i toppen glider ned til panellet. */
  html { scroll-behavior: smooth; }
  #maegler, #kontingent { scroll-margin-top: 16px; }
  /* Kontingentboksen ved siden af Ejer (se $kStatus): grøn = betalt, blå =
     kort tilmeldt, grå = ikke betalt endnu, gul = 14 dage over fristen,
     rød = 21 dage over. */
  .betalt {
    display: inline-block; white-space: nowrap; font-size: 0.84rem; border-radius: 8px;
    padding: 4px 12px; border: 1px solid rgba(255,255,255,0.28); cursor: default;
  }
  .betalt.ok { color: #dcffe4; background: rgba(60,170,95,0.4); border-color: rgba(140,230,170,0.75); }
  .betalt.kort { color: #dcefff; background: rgba(70,150,225,0.35); border-color: rgba(150,200,255,0.7); }
  .betalt.nej { color: rgba(255,255,255,0.75); background: rgba(255,255,255,0.08); }
  .betalt.gul { color: #fff4d6; background: rgba(215,160,30,0.5); border-color: rgba(255,210,110,0.8); }
  .betalt.roed { color: #ffe0e0; background: rgba(200,60,60,0.5); border-color: rgba(255,150,150,0.8); }
  .tal .tal-boks {
    padding: 10px 16px; background: rgba(255,255,255,0.06); color: #fff;
    border: 1px solid rgba(255,255,255,0.16); border-radius: 12px;
  }
  .tal .tal-boks b { display: block; font-size: 1.3rem; }
  .tal .tal-boks span { font-size: 0.8rem; color: rgba(255,255,255,0.6); }
  .advarsel code { background: rgba(0,0,0,0.25); padding: 0 4px; border-radius: 4px; }
  /* Overskriften med knappen ude i højre hjørne af feltet. */
  .overskrift { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; flex-wrap: wrap; }
  .overskrift .lille { margin-top: 4px; }
  form.maegler { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 10px; margin-top: 16px; }
  form.maegler label { display: block; font-size: 0.8rem; color: rgba(255,255,255,0.7); margin-bottom: 4px; }
  form.maegler input {
    width: 100%; padding: 10px 12px; border-radius: 10px; font: inherit;
    border: 1px solid rgba(255,255,255,0.28); background: rgba(255,255,255,0.08); color: #fff;
  }
  form.maegler .send { grid-column: 1 / -1; display: flex; gap: 10px; align-items: center; flex-wrap: wrap; }
  table.maeglere { min-width: 640px; margin-top: 18px; }
  tr.udloebet td { color: rgba(255,255,255,0.5); }

  footer {
    position: relative; z-index: 1; text-align: center; padding: 10px 10px 30px;
    font-size: 0.85rem; color: rgba(255,255,255,0.8);
  }
</style>
<link rel="stylesheet" href="mobile-nav.css">
<script src="mobile-nav.js" defer></script>
</head>
<body>
  <nav>
    <div class="nav-links">
      <a href="index.html">Forside</a>
      <a href="bestyrelsen.php">Bestyrelsen</a>
      <a href="hjertestarter.html">Hjertestarter</a>
      <a href="omraade.html">Området</a>
      <a href="aarshjul.php">Årshjul</a>
      <a href="vedtaegter.php">Vedtægter</a>
      <a href="medlemsfotos.php">Medlemsfotos</a>
      <a href="generalforsamling.php">Generalforsamling</a>
      <a href="kontingent.php">Kontingent</a>
      <a href="besked.php">Beskeder</a>
      <a href="admin.php" class="active">Admin</a>
    </div>
    <div class="nav-account">
      <span class="nav-user">Logget ind som <?php echo $e($user['display_name']); ?></span>
      <a href="logout.php" class="login-btn">Log ud</a>
    </div>
  </nav>

  <div class="container">
    <div class="panel">
      <div class="overskrift">
        <h1>Admin</h1>
        <span style="display:flex;gap:8px;flex-wrap:wrap;">
          <a class="lille" href="#kontingent" title="Hop ned til Kontingent">Kontingent ↓</a>
          <a class="lille" href="#maegler" title="Hop ned til Ejendomsmæglere">Ejendomsmæglere ↓</a>
        </span>
      </div>
      <p class="lead">Én række pr. sommerhus og én linje pr. person: hvem der
        bor der, og om hver af dem har et login. Alle — ejer som medejer — får
        deres egen kode på deres egen mail. Skal én have en ny kode, så tryk
        <b>Ret</b> ud for personen og <b>Send login</b> derinde. Personens
        gamle kode holder op med at virke; de andre på adressen røres ikke.
        Hver kode er unik og virker kun én gang. Søg eller vælg et filter for
        at sende login til netop dem, der er udsøgt.</p>

      <div class="advarsel">
        Siden indeholder personoplysninger om navngivne mennesker. Del ikke
        skærmbilleder eller udtræk, og lad den ikke stå åben på en delt skærm.
      </div>

      <?php if ($besked !== ''): ?>
        <div class="besked ok"><?php echo $e($besked); ?></div>
      <?php endif; ?>
      <?php if ($fejl !== ''): ?>
        <div class="besked fejl"><?php echo $e($fejl); ?></div>
      <?php endif; ?>

      <div class="tal">
        <?php foreach ($filtre as $f => $tekst): ?>
          <?php
            $q = array_filter(['vis' => $f, 's' => $soeg], 'strlen');
            $klasse = trim(($vis === $f ? 'valgt' : '') . ($antal[$f] === 0 && $f !== '' ? ' nul' : ''));
          ?>
          <a href="admin.php<?php echo $q ? '?' . $e(http_build_query($q)) : ''; ?>" class="<?php echo $klasse; ?>">
            <b><?php echo $antal[$f]; ?></b><span><?php echo $e($tekst); ?></span>
          </a>
        <?php endforeach; ?>
      </div>

      <div class="linje">
        <form method="get" class="soeg">
          <?php if ($vis !== ''): ?><input type="hidden" name="vis" value="<?php echo $e($vis); ?>"><?php endif; ?>
          <input type="search" name="s" placeholder="Søg på navn, adresse, mail, by eller telefon"
                 value="<?php echo $e($soeg); ?>">
          <button type="submit">Søg</button>
          <?php if ($soeg !== '' || $vis !== ''): ?>
            <a class="login-btn" href="admin.php" style="padding:11px 20px;">Nulstil</a>
          <?php endif; ?>
        </form>
        <a class="tilfoej" href="beboer-ret.php">+ Tilføj beboer</a>
        <form method="post" data-bekraeft="Send en kode til <?php echo $naesteBunke; ?> personer nu?">
          <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
          <input type="hidden" name="s" value="<?php echo $e($soeg); ?>">
          <input type="hidden" name="vis" value="<?php echo $e($vis); ?>">
          <button type="submit" name="handling" value="send-alle" class="blaa"
                  title="Til hver person — ejer og medejer — der har en mail, men hverken har et login eller har fået en kode før. <?php echo ADMIN_SEND_AD_GANGEN; ?> ad gangen."
                  <?php echo $naesteBunke === 0 ? 'disabled' : ''; ?>>
            <?php if ($naesteBunke === 0): ?>
              Alle med mail har fået et login
            <?php elseif (count($tilUdsendelse) > $naesteBunke): ?>
              Send login til de næste <?php echo $naesteBunke; ?> (<?php echo count($tilUdsendelse); ?> mangler)
            <?php else: ?>
              Send login til alle (<?php echo $naesteBunke; ?>)
            <?php endif; ?>
          </button>
        </form>
        <?php if ($erUdsoegt): ?>
          <form method="post" data-bekraeft="Send et nyt login til <?php echo $naesteUdsoegte; ?> af de udsøgte nu?&#10;&#10;Hver får sin egen kode, der kun virker én gang. En kode, de har fået før, holder op med at virke. Dem, der allerede har et login, springes over.">
            <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
            <input type="hidden" name="s" value="<?php echo $e($soeg); ?>">
            <input type="hidden" name="vis" value="<?php echo $e($vis); ?>">
            <input type="hidden" name="runde" value="<?php echo $e($runde); ?>">
            <button type="submit" name="handling" value="send-udsoegte" class="blaa"
                    title="Til hver person i søgningen herunder, der har en mail, men intet login — også dem, der har fået en kode før uden at bruge den. <?php echo ADMIN_SEND_AD_GANGEN; ?> ad gangen."
                    <?php echo $naesteUdsoegte === 0 ? 'disabled' : ''; ?>>
              <?php if ($naesteUdsoegte === 0): ?>
                <?php echo $runde !== '' ? 'Alle udsøgte har fået en kode' : 'Ingen udsøgte mangler login'; ?>
              <?php elseif (count($tilUdsoegte) > $naesteUdsoegte): ?>
                Send login til de næste <?php echo $naesteUdsoegte; ?> udsøgte (<?php echo count($tilUdsoegte); ?> mangler)
              <?php else: ?>
                Send login til de udsøgte (<?php echo $naesteUdsoegte; ?>)
              <?php endif; ?>
            </button>
          </form>
        <?php endif; ?>
      </div>
      <?php if (count($tilUdsendelse) > ADMIN_SEND_AD_GANGEN): ?>
        <p class="smaat">Der sendes <?php echo ADMIN_SEND_AD_GANGEN; ?> ad gangen, så
          serveren ikke løber tør for tid. Tryk igen, til alle har fået en —
          ingen får koden to gange.</p>
      <?php endif; ?>
    </div>

    <div class="panel">
      <?php if (!$viste): ?>
        <p class="lead">
          <?php if (!$huse): ?>
            Der er ingen husstande endnu. Læg regnearket op på
            <a href="beboer-import.php">importsiden</a>.
          <?php else: ?>
            Ingen husstande passer på søgningen.
          <?php endif; ?>
        </p>
      <?php else: ?>
        <div class="tabel-rum">
          <table>
            <thead>
              <tr>
                <th>Sommerhus</th>
                <th>Login</th>
                <th>Beboere</th>
                <th><?php echo $kAar; ?></th>
                <th></th>
                <th></th>
              </tr>
            </thead>
            <?php foreach ($viste as $h): ?>
              <?php
                // Under "Bestyrelse" vises kun bestyrelsesmedlemmerne selv,
                // ikke medejerne på deres adresse.
                $personer = $visPersoner($h);
                // Én tabelrække pr. person, så Ret står ud for den, den retter.
                // Adresse, login og Ejer spænder over hele husstanden.
                $raekker = $personer !== [] ? $personer : [null];
                $span = count($raekker);
                $bfe = $h['bfe'];
              ?>
              <tbody class="husstand<?php echo $h['personer'] === [] ? ' tom-hus' : ''; ?>">
              <?php foreach ($raekker as $i => $p): ?>
                <tr>
                  <?php if ($i === 0): ?>
                    <td class="hus" rowspan="<?php echo $span; ?>"><?php echo $e($h['adresse']); ?></td>
                  <?php endif; ?>

                  <td class="login">
                    <?php if ($p !== null): ?>
                      <?php if ($p['login'] !== null): ?>
                        <span class="maerke ja" title="<?php echo $e($p['login']['username']); ?>">login</span>
                      <?php elseif (admin_person_mails($p) === []): ?>
                        <span class="maerke stop" title="Koden kan ikke sendes, før personen har en brugbar mail.">ingen mail</span>
                      <?php else: ?>
                        <span class="maerke nej">ingen login</span>
                      <?php endif; ?>
                      <?php if ($p['sendt'] !== null): ?>
                        <div class="smaat">kode sendt <?php echo $e(date('d-m-Y', strtotime($p['sendt']))); ?></div>
                      <?php endif; ?>
                    <?php endif; ?>
                    <?php if ($i === $span - 1 && $h['andre_logins'] !== []): ?>
                      <?php $n = count($h['andre_logins']); ?>
                      <div class="smaat" title="<?php echo $e(implode(', ', array_column($h['andre_logins'], 'username'))); ?>">
                        + <?php echo $n; ?> andet login<?php echo $n === 1 ? '' : 's'; ?> på adressen
                      </div>
                    <?php endif; ?>
                  </td>

                  <td class="person-celle">
                    <?php if ($p === null): ?>
                      <span class="maerke nej">ingen i kartoteket</span>
                    <?php else: ?>
                      <?php $venter = $p['status'] === 'afventer_oplysninger'; ?>
                      <div class="person <?php echo $p['forhold'] === 'medejer' ? 'medejer' : ''; ?>">
                        <span class="navn"><?php echo $e($p['kontaktperson']); ?></span>
                        <?php if ($p['forhold'] === 'medejer'): ?>
                          <span class="maerke nej">medejer</span>
                        <?php endif; ?>
                        <?php if ((int)$p['bestyrelse'] === 1): ?>
                          <span class="maerke best"><?php echo $e($p['rolle'] !== '' ? $p['rolle'] : 'Bestyrelse'); ?></span>
                        <?php endif; ?>

                        <?php
                          $kontakt = [];
                          foreach (['mail', 'mail2'] as $felt) {
                              if ($p[$felt] !== '') {
                                  $kontakt[] = '<a href="mailto:' . $e($p[$felt]) . '">' . $e($p[$felt]) . '</a>';
                              }
                          }
                          foreach (['telefon', 'telefon2'] as $felt) {
                              if ($p[$felt] !== '') {
                                  $kontakt[] = $e($p[$felt]);
                              }
                          }
                        ?>
                        <?php if ($kontakt): ?>
                          <div class="detalje"><?php echo implode(' · ', $kontakt); ?></div>
                        <?php endif; ?>

                        <div class="detalje">
                          <?php if ($venter): ?>
                            <span class="maerke vent">afventer hjemmeadresse</span>
                          <?php else: ?>
                            <?php echo $e(implode(', ', array_filter([
                                $p['hjemmeadresse'], $p['sted'], trim($p['postnr'] . ' ' . $p['by']),
                                $p['land'] !== 'Danmark' ? $p['land'] : '',
                            ], static fn($x) => trim((string)$x) !== ''))); ?>
                          <?php endif; ?>
                        </div>

                        <?php foreach (beboer_problemer($p) as $hvad): ?>
                          <div><span class="maerke stop"><?php echo $e($hvad); ?></span></div>
                        <?php endforeach; ?>
                        <?php if (trim((string)$p['noter']) !== ''): ?>
                          <div class="note"><?php echo $e($p['noter']); ?></div>
                        <?php endif; ?>
                      </div>
                    <?php endif; ?>
                  </td>

                  <?php if ($i === 0): ?>
                    <td class="knap-celle" rowspan="<?php echo $span; ?>">
                      <?php if ($h['personer'] !== []): ?>
                        <?php [$kKlasse, $kTekst, $kTitel] = $kStatus($h); ?>
                        <span class="betalt <?php echo $kKlasse; ?>" title="<?php echo $e($kTitel); ?>"><?php echo $e($kTekst); ?></span>
                      <?php endif; ?>
                    </td>
                    <td class="knap-celle" rowspan="<?php echo $span; ?>">
                      <?php if ($bfe !== ''): ?>
                        <a class="ejer <?php echo $e($h['ejertjek']['farve']); ?>" target="_blank" rel="noopener"
                           title="<?php echo $e($h['ejertjek']['tekst'] . "\nBFE " . $bfe . ' — åbner OIS i en ny fane'); ?>"
                           href="<?php echo $e(bfe_link($bfe)); ?>">Ejer</a>
                      <?php else: ?>
                        <button type="button" class="ejer" data-ejer-adresse="<?php
                            echo $e($h['adresse'] . ', ' . HBN_POSTNR . ' ' . HBN_BY);
                        ?>" title="Kopierer adressen og åbner boligejer.dk">Find ejer</button>
                      <?php endif; ?>
                    </td>
                  <?php endif; ?>

                  <td class="knap-celle">
                    <?php if ($p !== null): ?>
                      <a class="lille" href="beboer-ret.php?id=<?php echo (int)$p['id']; ?>"
                         title="Ret <?php echo $e($p['kontaktperson']); ?>">Ret</a>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            <?php endforeach; ?>
          </table>
        </div>
      <?php endif; ?>
    </div>

    <div class="panel" id="kontingent">
      <h2 style="font-size:1.4rem;margin-bottom:8px;">Kontingent</h2>
      <p class="lead">Medlemmerne tilmelder husstandens kort på
        <a href="kontingent.php">kontingentsiden</a>. Kontingentet trækkes automatisk
        på trækdatoen hvert år — én gang pr. husstand. Tilmelding trækker ingen penge;
        første træk sker på den første trækdato efter tilmeldingen.</p>

      <?php if (!qp_klar()): ?>
        <div class="advarsel">QuickPay er ikke sat op endnu, så medlemmerne kan ikke
          tilmelde kort. Sæt <code>quickpay_api_key</code>, <code>quickpay_private_key</code>
          og <code>kontingent_cron_token</code> ind i <code>includes/config.local.php</code>
          på serveren, og læg samme token i GitHub-secret <code>KONTINGENT_TOKEN</code>.</div>
      <?php endif; ?>

      <div class="tal">
        <div class="tal-boks"><b><?php echo $kOversigt['aftaler']; ?></b><span>husstande med kort</span></div>
        <div class="tal-boks"><b><?php echo $kOversigt['betalt']; ?></b><span>betalt for <?php echo $kAar; ?><?php
          echo $kOversigt['bank'] > 0 ? ' (heraf ' . $kOversigt['bank'] . ' via bank)' : ''; ?></span></div>
        <div class="tal-boks"><b><?php echo $e(kontingent_kr($kOversigt['sum'])); ?></b><span>indbetalt for <?php echo $kAar; ?></span></div>
        <a class="tal-boks" href="admin.php?vis=kontingent" style="text-decoration:none;"
           title="Vis husstandene i listen ovenfor"><b><?php echo $kOversigt['mangler']; ?></b><span>mangler at betale for <?php echo $kAar; ?> →</span></a>
        <div class="tal-boks"><b><?php echo count($kAfviste); ?></b><span>afviste kort i <?php echo $kAar; ?></span></div>
      </div>

      <form method="post" class="maegler">
        <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
        <input type="hidden" name="s" value="<?php echo $e($soeg); ?>">
        <input type="hidden" name="vis" value="<?php echo $e($vis); ?>">
        <div>
          <label for="k_beloeb">Kontingent pr. husstand pr. år (kr.)</label>
          <input id="k_beloeb" name="k_beloeb" type="text" inputmode="decimal" required
                 value="<?php echo $kBeloeb > 0 ? $e(number_format($kBeloeb / 100, 2, ',', '.')) : ''; ?>" placeholder="fx 1.250,00">
        </div>
        <div>
          <label for="k_dag">Trækdato hvert år</label>
          <div style="display:flex;gap:8px;">
            <input id="k_dag" name="k_dag" type="number" min="1" max="31" required style="width:80px;"
                   value="<?php echo (int)substr($kDato, 3, 2); ?>">
            <select name="k_maaned" style="flex:1;padding:10px 12px;border-radius:10px;font:inherit;border:1px solid rgba(255,255,255,0.28);background:rgba(20,30,35,0.9);color:#fff;">
              <?php foreach (['januar','februar','marts','april','maj','juni','juli','august','september','oktober','november','december'] as $i => $mn): ?>
                <option value="<?php echo $i + 1; ?>" <?php echo (int)substr($kDato, 0, 2) === $i + 1 ? 'selected' : ''; ?>><?php echo $mn; ?></option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>
        <div class="send">
          <button type="submit" name="handling" value="kontingent-indstil" class="blaa">Gem beløb og dato</button>
          <span class="smaat">Næste træk: <?php echo $e(kontingent_dato(kontingent_naeste_traekdag($pdo))); ?>.
            Et nyt beløb gælder fra næste træk.</span>
        </div>
      </form>

      <h3 style="margin:22px 0 4px;font-size:1rem;">Betalt via bank</h3>
      <p class="smaat" style="margin-top:0;">Har en husstand betalt ved bankoverførsel, så registrér det her.
        Så tæller året som betalt, og et tilmeldt kort bliver ikke trukket for det år.</p>
      <form method="post" class="maegler" style="margin-top:10px;">
        <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
        <input type="hidden" name="s" value="<?php echo $e($soeg); ?>">
        <input type="hidden" name="vis" value="<?php echo $e($vis); ?>">
        <div>
          <label for="k_adresse">Husstand</label>
          <input id="k_adresse" name="k_adresse" type="text" required list="kontingent-adresser"
                 placeholder="Skriv eller vælg adressen" autocomplete="off">
          <datalist id="kontingent-adresser">
            <?php foreach ($huse as $h): ?>
              <?php if ($h['personer'] !== []): ?>
                <option value="<?php echo $e($h['adresse']); ?>"><?php echo isset($kBetaltHuse[$h['noegle']]) ? 'betalt ' . $kAar : ''; ?></option>
              <?php endif; ?>
            <?php endforeach; ?>
          </datalist>
        </div>
        <div>
          <label for="k_aar">År</label>
          <input id="k_aar" name="k_aar" type="number" required min="2020" max="<?php echo $kAar + 1; ?>" value="<?php echo $kAar; ?>">
        </div>
        <div>
          <label for="k_bank_beloeb">Betalt beløb (kr.)</label>
          <input id="k_bank_beloeb" name="k_bank_beloeb" type="text" inputmode="decimal" required
                 value="<?php echo $kBeloeb > 0 ? $e(number_format($kBeloeb / 100, 2, ',', '.')) : ''; ?>">
        </div>
        <div class="send">
          <button type="submit" name="handling" value="kontingent-bank" class="blaa">Registrér som betalt</button>
        </div>
      </form>

      <?php if ($kBank): ?>
        <div class="tabel-rum">
          <table class="maeglere">
            <thead><tr><th>Husstand</th><th>År</th><th>Beløb</th><th>Registreret</th><th></th></tr></thead>
            <tbody>
              <?php foreach ($kBank as $b): ?>
                <tr>
                  <td><span class="navn"><?php echo $e($b['adresse']); ?></span></td>
                  <td><?php echo (int)$b['aar']; ?></td>
                  <td><?php echo $e(kontingent_kr((int)$b['beloeb'])); ?></td>
                  <td><?php echo $e(date('d-m-Y', strtotime((string)$b['created_at']))); ?>
                    <?php if ($b['registreret_af'] !== ''): ?><div class="smaat">af <?php echo $e($b['registreret_af']); ?></div><?php endif; ?></td>
                  <td class="knap-celle">
                    <form method="post" data-bekraeft="Fjern bankbetalingen for <?php echo $e($b['adresse']); ?> (<?php echo (int)$b['aar']; ?>)? Så kan et tilmeldt kort blive trukket for året.">
                      <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
                      <input type="hidden" name="s" value="<?php echo $e($soeg); ?>">
                      <input type="hidden" name="vis" value="<?php echo $e($vis); ?>">
                      <input type="hidden" name="betaling_id" value="<?php echo (int)$b['id']; ?>">
                      <button type="submit" name="handling" value="kontingent-bank-slet" class="lille">Fortryd</button>
                    </form>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>

      <?php if ($kAfviste): ?>
        <h3 style="margin:20px 0 6px;font-size:1rem;">Afviste kort i <?php echo $kAar; ?></h3>
        <div class="tabel-rum">
          <table class="maeglere">
            <thead><tr><th>Husstand</th><th>Kort</th><th>Forsøg</th><th>Seneste fejl</th></tr></thead>
            <tbody>
              <?php foreach ($kAfviste as $a): ?>
                <tr>
                  <td><span class="navn"><?php echo $e($a['adresse']); ?></span>
                    <div class="detalje"><?php echo $e($a['navn']); ?> · <a href="mailto:<?php echo $e($a['mail']); ?>"><?php echo $e($a['mail']); ?></a></div></td>
                  <td><?php echo $e($a['kort']); ?></td>
                  <td><?php echo (int)$a['forsoeg']; ?> af <?php echo KONTINGENT_FORSOEG; ?></td>
                  <td><?php echo $e($a['fejl']); ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>

      <?php if ($kAftaler): ?>
        <h3 style="margin:20px 0 6px;font-size:1rem;">Husstande med kort</h3>
        <div class="tabel-rum">
          <table class="maeglere">
            <thead><tr><th>Husstand</th><th>Kort</th><th>Tilmeldt</th><th><?php echo $kAar; ?></th><th></th></tr></thead>
            <tbody>
              <?php foreach ($kAftaler as $a): ?>
                <tr>
                  <td><span class="navn"><?php echo $e($a['adresse']); ?></span>
                    <div class="detalje"><?php echo $e($a['navn']); ?></div></td>
                  <td><?php echo $e($a['kort']); ?>
                    <?php if ((int)$a['test'] === 1): ?><span class="maerke vent">test</span><?php endif; ?></td>
                  <td><?php echo $e(date('d-m-Y', strtotime((string)$a['aktiv_at']))); ?></td>
                  <td>
                    <?php $st = $a['aarets_status']; ?>
                    <?php if ($st === 'betalt'): ?><span class="maerke ja">betalt</span>
                    <?php elseif ($st === 'afventer'): ?><span class="maerke vent">behandles</span>
                    <?php elseif ($st === 'afvist'): ?><span class="maerke stop">afvist</span>
                    <?php else: ?><span class="smaat">—</span><?php endif; ?>
                  </td>
                  <td class="knap-celle">
                    <form method="post" data-bekraeft="Afmeld kortet for <?php echo $e($a['adresse']); ?>? Så trækkes kontingentet ikke automatisk.">
                      <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
                      <input type="hidden" name="s" value="<?php echo $e($soeg); ?>">
                      <input type="hidden" name="vis" value="<?php echo $e($vis); ?>">
                      <input type="hidden" name="aftale_id" value="<?php echo (int)$a['id']; ?>">
                      <button type="submit" name="handling" value="kontingent-afmeld" class="lille">Afmeld</button>
                    </form>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </div>

    <div class="panel" id="maegler">
      <h2 style="font-size:1.4rem;margin-bottom:8px;">Ejendomsmæglere</h2>
      <p class="lead">Send et personligt link til en ejendomsmægler. Linket virker kun
        første gang, der klikkes på det; derefter er mægleren logget ind i den browser
        i op til <?php echo MAEGLER_TIMER; ?> timer fra afsendelsen. Det giver kun adgang til
        <a href="maegler.php">mæglersiden</a> med vedtægter, regnskaber, referater og
        dagsordener — ikke til medlemsområdet. Sendes et nyt link til samme mail,
        holder det gamle op med at virke.</p>

      <form method="post" class="maegler">
        <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
        <input type="hidden" name="s" value="<?php echo $e($soeg); ?>">
        <input type="hidden" name="vis" value="<?php echo $e($vis); ?>">
        <div>
          <label for="maegler_mail">Mæglerens mail *</label>
          <input id="maegler_mail" name="maegler_mail" type="email" required maxlength="255" autocomplete="off">
        </div>
        <div>
          <label for="maegler_navn">Navn</label>
          <input id="maegler_navn" name="maegler_navn" type="text" maxlength="255" autocomplete="off">
        </div>
        <div>
          <label for="maegler_firma">Firma</label>
          <input id="maegler_firma" name="maegler_firma" type="text" maxlength="255" autocomplete="off">
        </div>
        <div>
          <label for="maegler_ejendom">Ejendom, der sælges</label>
          <input id="maegler_ejendom" name="maegler_ejendom" type="text" maxlength="255"
                 list="maegler-adresser" placeholder="fx Ahornvænget 3" autocomplete="off">
          <datalist id="maegler-adresser">
            <?php foreach ($huse as $h): ?>
              <option value="<?php echo $e($h['adresse']); ?>">
            <?php endforeach; ?>
          </datalist>
        </div>
        <div class="send">
          <button type="submit" name="handling" value="maegler-send" class="blaa">Send mæglerlink</button>
          <a class="lille" href="maegler.php" target="_blank" rel="noopener">Se mæglersiden</a>
        </div>
      </form>

      <?php if ($maeglere): ?>
        <div class="tabel-rum">
          <table class="maeglere">
            <thead>
              <tr><th>Mægler</th><th>Ejendom</th><th>Sendt</th><th>Status</th><th>Linket</th><th></th></tr>
            </thead>
            <tbody>
              <?php foreach ($maeglere as $m): ?>
                <?php $aktiv = (int)$m['aktiv'] === 1; ?>
                <tr class="<?php echo $aktiv ? '' : 'udloebet'; ?>">
                  <td>
                    <span class="navn"><?php echo $e($m['navn'] !== '' ? $m['navn'] : $m['mail']); ?></span>
                    <div class="detalje"><?php echo $e(implode(' · ', array_filter([$m['navn'] !== '' ? $m['mail'] : '', $m['firma']]))); ?></div>
                  </td>
                  <td><?php echo $e($m['ejendom']); ?></td>
                  <td>
                    <?php echo $e(date('d-m-Y H.i', strtotime($m['created_at']))); ?>
                    <?php if ($m['oprettet_navn'] !== ''): ?><div class="smaat">af <?php echo $e($m['oprettet_navn']); ?></div><?php endif; ?>
                  </td>
                  <td>
                    <?php if ($aktiv): ?>
                      <span class="maerke ja">aktiv</span>
                      <div class="smaat">til <?php echo $e(date('d-m-Y H.i', strtotime($m['udloeber_at']))); ?></div>
                    <?php elseif ($m['lukket_at'] !== null && $m['lukket_at'] < $m['udloeber_at']): ?>
                      <span class="maerke stop">lukket</span>
                    <?php else: ?>
                      <span class="maerke nej">udløbet</span>
                    <?php endif; ?>
                  </td>
                  <td>
                    <?php if ($m['foerste_brug_at'] !== null): ?>
                      åbnet <?php echo $e(date('d-m-Y H.i', strtotime($m['foerste_brug_at']))); ?>
                      <?php if ($m['sidst_brugt_at'] !== null && $m['sidst_brugt_at'] !== $m['foerste_brug_at']): ?>
                        <div class="smaat">sidst set <?php echo $e(date('d-m-Y H.i', strtotime($m['sidst_brugt_at']))); ?></div>
                      <?php endif; ?>
                    <?php else: ?>
                      <span class="smaat">ikke åbnet</span>
                    <?php endif; ?>
                  </td>
                  <td class="knap-celle">
                    <?php if ($aktiv): ?>
                      <form method="post" data-bekraeft="Luk linket til <?php echo $e($m['mail']); ?> nu?">
                        <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
                        <input type="hidden" name="s" value="<?php echo $e($soeg); ?>">
                        <input type="hidden" name="vis" value="<?php echo $e($vis); ?>">
                        <input type="hidden" name="maegler_id" value="<?php echo (int)$m['id']; ?>">
                        <button type="submit" name="handling" value="maegler-luk" class="lille">Luk</button>
                      </form>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </div>

    <div class="panel">
      <p class="lead">
        <?php if ($antal['ingen-mail'] > 0): ?>
          <a href="admin.php?vis=ingen-mail"><?php echo $antal['ingen-mail']; ?>
            husstand<?php echo $antal['ingen-mail'] === 1 ? '' : 'e'; ?></a> kan ikke få en kode,
          fordi ejeren ikke har en brugbar mail. &nbsp;·&nbsp;
        <?php endif; ?>
        <a href="beboer-import.php">Importér regneark</a>
      </p>
      <p class="smaat" style="margin-top:10px;">
        Ejer-knappen er <b style="color:#9fe6b4;">grøn</b>, når mindst én fra
        kartoteket står som ejer hos OIS, og <b style="color:#ffb0b0;">rød</b>,
        når ingen af dem gør. Uden farve er den ikke tjekket endnu, eller OIS
        kunne ikke svare — hold musen over knappen for at se navnene.
        <?php if ($sidstTjekket): ?>
          OIS blev sidst spurgt <?php echo $e(date('d-m-Y', strtotime($sidstTjekket))); ?>;
        <?php endif; ?>
        det sker af sig selv den 1. i hver måned.
      </p>
    </div>
  </div>

  <footer>&copy; <?php echo date('Y'); ?> Grundejerforeningen Hesselbjerg Nord</footer>
<script>
  /* Formularer med data-bekraeft spørger først. Teksten ligger i et
     attribut og ikke i onsubmit, så en adresse eller mail med ' i ikke
     ødelægger JavaScriptet. */
  document.addEventListener('submit', function (e) {
    var spoerg = e.target.getAttribute('data-bekraeft');
    if (spoerg && !confirm(spoerg)) { e.preventDefault(); }
  });

  /* "Find ejer": BFE-nummeret mangler. Kopiér adressen og åbn
     boligejer.dk, hvor den kan søges frem. Nummeret til sidst i
     OIS-adressen gemmes på beboer-ret.php, og derefter er knappen et
     direkte link. */
  (function () {
    function kopier(tekst) {
      try {
        var felt = document.createElement('textarea');
        felt.value = tekst;
        felt.setAttribute('readonly', '');
        felt.style.position = 'fixed';
        felt.style.top = '-1000px';
        document.body.appendChild(felt);
        felt.select();
        var ok = document.execCommand('copy');
        document.body.removeChild(felt);
        if (ok) { return true; }
      } catch (e) { /* falder igennem til Clipboard-API'et */ }

      if (navigator.clipboard) {
        navigator.clipboard.writeText(tekst);
        return true;
      }
      return false;
    }

    document.addEventListener('click', function (e) {
      var mål = e.target instanceof Element ? e.target : null;
      var knap = mål ? mål.closest('button[data-ejer-adresse]') : null;
      if (!knap) { return; }

      var adresse = knap.getAttribute('data-ejer-adresse');
      var ok = kopier(adresse);
      var oprindelig = knap.textContent;
      knap.textContent = ok ? 'Adressen er kopieret' : adresse;
      setTimeout(function () { knap.textContent = oprindelig; }, 4000);

      window.open('https://boligejer.dk/', '_blank', 'noopener');
    });
  })();
</script>
</body>
</html>
