<?php
/**
 * Ret én beboer i kartoteket — eller opret en ny.
 *
 * Felterne kommer fra BEBOER_FELTER i includes/beboer.php, så siden følger
 * automatisk med, hvis regnearket får en kolonne mere.
 *
 * Under formularen står husstandens login og kontingent: årets status,
 * kortet, alle betalinger — og her registrerer kassereren en betaling via
 * bank. Se includes/kontingent.php.
 *
 * INDEHOLDER PERSONOPLYSNINGER. Kræver login som bestyrelsesmedlem.
 */

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/beboer.php';
require_once __DIR__ . '/includes/bfe.php';
require_once __DIR__ . '/includes/mail.php';
require_once __DIR__ . '/includes/admin.php';
require_once __DIR__ . '/includes/kontingent.php';
require_once __DIR__ . '/includes/ejertjek.php';

auth_require('index.html');

$user = auth_user();

if (!beboer_can_manage($user)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Kun bestyrelsen har adgang til denne side.');
}

$e = 'beboer_e';
$csrf = auth_csrf_token();
$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$nyRaekke = $id === 0;

$fejl = '';
$besked = (string)($_GET['besked'] ?? '');

// Tomme værdier til en ny række.
$v = [];

foreach (array_keys(BEBOER_FELTER) as $felt) {
    $v[$felt] = '';
}

$v['forhold'] = 'ejer';
$v['land'] = 'Danmark';
$v['noter'] = '';
$v['bfe'] = '';

if (!$nyRaekke) {
    $stmt = $pdo->prepare('SELECT * FROM beboerkartotek WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $id]);
    $raekke = $stmt->fetch();

    if (!$raekke) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        exit('Rækken blev ikke fundet.');
    }

    foreach (array_keys(BEBOER_FELTER) as $felt) {
        $v[$felt] = (string)($raekke[$felt] ?? '');
    }

    $v['noter'] = (string)($raekke['noter'] ?? '');
    // Står nummeret ikke i databasen, foreslår vi det, vi kender i
    // forvejen fra includes/bfe.php. Så er det gemt, næste gang rækken
    // bliver rettet.
    $v['bfe'] = bfe_for_raekke($raekke);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!auth_csrf_valid($_POST['csrf_token'] ?? null)) {
        $fejl = 'Sessionen er udløbet. Genindlæs siden, og prøv igen.';
    } elseif (($_POST['handling'] ?? '') === 'slet' && !$nyRaekke) {
        $pdo->prepare('DELETE FROM beboerkartotek WHERE id = :id')->execute([':id' => $id]);
        header('Location: admin.php?besked=' . rawurlencode('Rækken er slettet.'), true, 302);
        exit;
    } elseif (str_starts_with((string)($_POST['handling'] ?? ''), 'kontingent-') && !$nyRaekke) {
        // Kontingent for husstanden — ud fra den gemte adresse.
        $hus = admin_hus($pdo, (string)$raekke['sommerhusadresse']);
        $handling = (string)$_POST['handling'];
        $tilbage = static function (string $tekst, bool $ok = true) use ($id): void {
            header('Location: beboer-ret.php?id=' . $id . '&' . ($ok ? 'besked' : 'kfejl') . '=' . rawurlencode($tekst) . '#kontingent', true, 303);
            exit;
        };

        if ($hus === null) {
            $tilbage('Husstanden blev ikke fundet.', false);
        }

        if ($handling === 'kontingent-bank') {
            $aar = (int)($_POST['k_aar'] ?? 0);
            $termin = (int)($_POST['k_termin'] ?? 0);
            $raa = str_replace(',', '.', str_replace(['.', ' ', 'kr'], '', trim((string)($_POST['k_beloeb'] ?? ''))));

            if ($aar < 2020 || $aar > (int)date('Y') + 1) {
                $tilbage('Året ser forkert ud.', false);
            }

            if (!is_numeric($raa) || (float)$raa <= 0) {
                $tilbage('Skriv det beløb, der er betalt, fx 1.250,00.', false);
            }

            $svar = kontingent_registrer_bank($pdo, $hus, $aar, $termin, (int)round((float)$raa * 100), (string)$user['display_name']);
            $svar['ok']
                ? $tilbage($hus['adresse'] . ' er registreret som betalt for ' . kontingent_termin_navn($termin, $aar) . ' via bank.')
                : $tilbage($svar['fejl'], false);
        }

        if ($handling === 'kontingent-beloeb') {
            // Husstandens eget kontingent. Tomt felt = foreningens beløb.
            $raa = str_replace(',', '.', str_replace(['.', ' ', 'kr'], '', trim((string)($_POST['k_eget'] ?? ''))));

            if ($raa !== '' && (!is_numeric($raa) || (float)$raa < 0 || (float)$raa > 100000)) {
                $tilbage('Skriv kontingentet som et beløb i kroner, fx 600,00.', false);
            }

            $nyt = $raa === '' ? null : (int)round((float)$raa * 100);
            kontingent_saet_beloeb_hus($pdo, $hus, $nyt, (string)$user['display_name']);
            $tilbage('Kontingentet for ' . $hus['adresse'] . ' er nu '
                . kontingent_kr(kontingent_beloeb_hus($pdo, $hus['noegle'])) . ' om året'
                . (kontingent_eget_beloeb($pdo, $hus['noegle']) === null ? ' (foreningens beløb).' : '.'));
        }

        if ($handling === 'kontingent-bank-slet') {
            // Kun betalinger på denne husstand.
            $b = kontingent_slet_bank($pdo, (int)($_POST['betaling_id'] ?? 0), $hus['noegle']);
            $b !== null
                ? $tilbage('Bankbetalingen for ' . kontingent_termin_navn((int)$b['termin'], (int)$b['aar']) . ' er fjernet.')
                : $tilbage('Betalingen blev ikke fundet.', false);
        }

        if ($handling === 'kontingent-afmeld') {
            $aftale = kontingent_aktiv_aftale($pdo, $hus['noegle']);
            $aftale !== null && kontingent_luk_aftale($pdo, $aftale, 'afmeldt', (string)$user['display_name'] . ' (bestyrelsen)')
                ? $tilbage('Kortet for ' . $hus['adresse'] . ' er afmeldt.')
                : $tilbage('Kortet kunne ikke afmeldes. Prøv igen om lidt.', false);
        }

        $tilbage('Ukendt handling.', false);
    } elseif (($_POST['handling'] ?? '') === 'send-kode' && !$nyRaekke) {
        // Koden går til den person, der er åbnet — ud fra den gemte række,
        // ikke det, der måske står halvt rettet i formularen. Se
        // admin_send_kode().
        $hus = admin_hus($pdo, (string)$raekke['sommerhusadresse']);
        $person = $hus !== null ? admin_hus_person($hus, $id) : null;

        if ($person === null) {
            $fejl = 'Husstanden blev ikke fundet.';
        } else {
            $svar = admin_send_kode($pdo, $hus, $person, admin_base_url(), (int)$user['id']);

            if (!$svar['ok']) {
                $fejl = $svar['fejl'];
            } else {
                $tekst = 'Ny kode sendt til ' . $svar['mail'] . '.'
                    . ($svar['lukkede'] > 0 ? ' Det gamle login er lukket, til den nye kode er brugt.' : '');
                header('Location: beboer-ret.php?id=' . $id . '&besked=' . rawurlencode($tekst), true, 303);
                exit;
            }
        }
    } else {
        foreach (array_keys(BEBOER_FELTER) as $felt) {
            $v[$felt] = trim((string)($_POST[$felt] ?? ''));
        }

        $v['noter'] = trim((string)($_POST['noter'] ?? ''));
        // BFE er altid tal; alt andet kasseres.
        $v['bfe'] = preg_replace('/[^0-9]/', '', (string)($_POST['bfe'] ?? '')) ?? '';

        // Bestyrelse er et afkrydsningsfelt: det sendes kun med, når det er sat.
        $v['bestyrelse'] = isset($_POST['bestyrelse']) ? '1' : '0';
        $v['forhold'] = $v['forhold'] === 'medejer' ? 'medejer' : 'ejer';
        $v['mail'] = mb_strtolower($v['mail']);
        $v['mail2'] = mb_strtolower($v['mail2']);

        if ($v['kontaktperson'] === '') {
            $fejl = 'Kontaktpersonen skal udfyldes.';
        } elseif ($v['sommerhusadresse'] === '') {
            $fejl = 'Sommerhusadressen skal udfyldes.';
        } elseif ($v['mail'] !== '' && !filter_var($v['mail'], FILTER_VALIDATE_EMAIL)) {
            $fejl = 'Mailadressen ser ikke rigtig ud.';
        } elseif ($v['mail2'] !== '' && !filter_var($v['mail2'], FILTER_VALIDATE_EMAIL)) {
            $fejl = 'Den anden mailadresse ser ikke rigtig ud.';
        } else {
            $felter = array_keys(BEBOER_FELTER);
            $bind = [];

            foreach ($felter as $felt) {
                $bind[':' . $felt] = $v[$felt];
            }

            $bind[':noter'] = $v['noter'];
            $bind[':bfe'] = $v['bfe'];

            if ($nyRaekke) {
                $kolonner = implode(', ', array_map('beboer_kolonne', $felter)) . ', noter, bfe, kilde';
                $pladser = ':' . implode(', :', $felter) . ', :noter, :bfe, \'kartotek\'';

                $pdo->prepare("INSERT INTO beboerkartotek ($kolonner) VALUES ($pladser)")->execute($bind);
                $id = (int)$pdo->lastInsertId();
                $tekst = 'Rækken er oprettet.';
            } else {
                $saet = [];

                foreach ($felter as $felt) {
                    $saet[] = beboer_kolonne($felt) . ' = :' . $felt;
                }

                $saet[] = 'noter = :noter';
                $saet[] = 'bfe = :bfe';
                $bind[':id'] = $id;

                $pdo->prepare('UPDATE beboerkartotek SET ' . implode(', ', $saet) . ' WHERE id = :id')
                    ->execute($bind);
                $tekst = 'Ændringen er gemt.';
            }

            header('Location: beboer-ret.php?id=' . $id . '&besked=' . rawurlencode($tekst), true, 302);
            exit;
        }
    }
}

// Husstanden til boksen med adgangskoden — ud fra den gemte adresse, ikke
// det, der måske står halvt rettet i formularen.
$hus = !$nyRaekke ? admin_hus($pdo, (string)$raekke['sommerhusadresse']) : null;
$person = $hus !== null ? admin_hus_person($hus, $id) : null;

// Husstandens kontingent: årets status, kortet og alle betalinger.
$kFejl = (string)($_GET['kfejl'] ?? '');
$kStatus = $hus !== null ? kontingent_status(kontingent_statusdata($pdo), $hus['noegle']) : null;
$kAftale = $hus !== null ? kontingent_aktiv_aftale($pdo, $hus['noegle']) : null;
$kBetalinger = $hus !== null ? kontingent_betalinger($pdo, $hus['noegle']) : [];
$kForening = kontingent_beloeb($pdo);
$kEget = $hus !== null ? kontingent_eget_beloeb($pdo, $hus['noegle']) : null;
$kBeloeb = $kEget ?? $kForening;
$kStatusTekst = ['betalt' => 'Betalt', 'afventer' => 'Behandles', 'afvist' => 'Afvist'];

// Ejerne hos OIS: Ejer-knappens status og historikken over ejerskifter.
$ejerTjek = $hus !== null ? (ejertjek_alle($pdo)[$hus['noegle']] ?? null) : null;
$ejerStatus = $hus !== null ? ejertjek_status($hus, $ejerTjek, ejertjek_bfe($hus)) : null;
$ejerHistorik = $hus !== null ? ejertjek_historik($pdo, $hus['noegle']) : [];
$ejerKlasse = ['ok' => 'ok', 'nej' => 'roed', 'ukendt' => 'nej'];
$ejerOrd = ['ok' => 'Ejer passer', 'nej' => 'Ejer passer ikke', 'ukendt' => 'Ikke tjekket'];
?>
<!DOCTYPE html>
<html lang="da">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<title><?php echo $nyRaekke ? 'Ny beboer' : 'Ret beboer'; ?> — Hesselbjerg Nord</title>
<link rel="icon" type="image/jpeg" href="favicon.jpg">
<style>
  * { margin: 0; padding: 0; box-sizing: border-box; }
  html, body { min-height: 100%; font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; }
  body {
    background: url('beach-bg.jpg') no-repeat center center fixed;
    background-size: cover; color: #fff; position: relative;
  }
  body::before { content: ""; position: fixed; inset: 0; background: rgba(0,0,0,0.58); z-index: 0; }
  .container { position: relative; z-index: 1; max-width: 860px; margin: 0 auto; padding: 30px 20px 80px; }
  .panel {
    background: rgba(10, 20, 25, 0.6); border: 1px solid rgba(255,255,255,0.18);
    border-radius: 18px; padding: 26px; margin-bottom: 20px; backdrop-filter: blur(4px);
  }
  h1 { font-size: 1.8rem; margin-bottom: 6px; }
  .sti { font-size: 0.9rem; color: rgba(255,255,255,0.65); margin-bottom: 18px; }
  .sti a { color: #cfe9ff; }
  .gitter { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; }
  .felt { display: flex; flex-direction: column; gap: 5px; }
  .felt.bred { grid-column: 1 / -1; }
  .hjaelp {
    font-size: 0.82rem; line-height: 1.55; color: rgba(255,255,255,0.62); margin-top: 2px;
  }
  .hjaelp a { color: #cfe9ff; }
  label { font-size: 0.84rem; color: rgba(255,255,255,0.7); }
  input[type="text"], input[type="email"], select, textarea {
    padding: 11px 13px; border-radius: 10px; border: 1px solid rgba(255,255,255,0.26);
    background: rgba(255,255,255,0.08); color: #fff; font: inherit; font-size: 16px; width: 100%;
  }
  select option { background: #16222b; color: #fff; }
  textarea { min-height: 70px; resize: vertical; }
  input:focus-visible, select:focus-visible, textarea:focus-visible {
    outline: 2px solid rgba(255,255,255,0.7); outline-offset: 1px;
  }
  /* flex-direction skal sættes igen: .felt stabler ellers lodret. */
  .afkryds {
    display: flex; flex-direction: row; align-items: center;
    gap: 10px; padding-top: 24px; justify-content: flex-start;
  }
  .afkryds input { width: 22px; height: 22px; flex: none; }
  .knapper { display: flex; gap: 12px; flex-wrap: wrap; margin-top: 22px; align-items: center; }
  button, .knap {
    font: inherit; font-size: 1rem; padding: 12px 24px; border-radius: 10px; cursor: pointer;
    text-decoration: none; display: inline-block;
  }
  button.gem { background: rgba(70, 150, 225, 0.6); color: #fff; border: 1px solid rgba(150, 200, 255, 0.75); }
  button.gem:hover { background: rgba(80, 165, 240, 0.75); }
  .knap.retur { background: rgba(255,255,255,0.1); color: #fff; border: 1px solid rgba(255,255,255,0.4); }
  button.slet {
    background: transparent; color: #ffd3d3; border: 1px solid rgba(255,140,140,0.5); margin-left: auto;
  }
  button.slet:hover { background: rgba(180,60,60,0.3); }
  .besked { padding: 12px 15px; border-radius: 10px; margin-bottom: 18px; line-height: 1.5; }
  .besked.fejl { background: rgba(180,40,40,0.35); color: #ffdede; }
  .besked.ok { background: rgba(40,140,70,0.32); color: #dcffe4; }
  .status {
    font-size: 0.86rem; color: rgba(255,255,255,0.6); margin-top: 14px; line-height: 1.6;
  }
  /* .felt stabler lodret og strækker; knappen skal have sin egen bredde. */
  .gem-midt { align-items: flex-start; }
  h2 { font-size: 1.25rem; margin-bottom: 10px; }
  .tekst { font-size: 0.95rem; line-height: 1.55; color: rgba(255,255,255,0.88); margin-bottom: 14px; max-width: 68ch; }
  /* Kontingent */
  #kontingent { scroll-margin-top: 16px; }
  .k-top { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; flex-wrap: wrap; margin-bottom: 14px; }
  .k-top h2 { margin: 0 0 2px; }
  .betalt {
    display: inline-block; white-space: nowrap; font-size: 0.9rem; border-radius: 8px;
    padding: 5px 14px; border: 1px solid rgba(255,255,255,0.28);
  }
  .betalt.ok { color: #dcffe4; background: rgba(60,170,95,0.4); border-color: rgba(140,230,170,0.75); }
  .betalt.kort { color: #dcefff; background: rgba(70,150,225,0.35); border-color: rgba(150,200,255,0.7); }
  .betalt.nej { color: rgba(255,255,255,0.75); background: rgba(255,255,255,0.08); }
  .betalt.gul { color: #fff4d6; background: rgba(215,160,30,0.5); border-color: rgba(255,210,110,0.8); }
  .betalt.roed { color: #ffe0e0; background: rgba(200,60,60,0.5); border-color: rgba(255,150,150,0.8); }
  .k-kort {
    display: flex; flex-wrap: wrap; gap: 12px; align-items: center; justify-content: space-between;
    padding: 14px 16px; border-radius: 12px; margin-bottom: 16px;
    background: rgba(70,150,225,0.14); border: 1px solid rgba(150,200,255,0.4);
  }
  .k-kort.ingen { background: rgba(255,255,255,0.05); border-color: rgba(255,255,255,0.16); }
  .k-kort small { display: block; color: rgba(255,255,255,0.68); margin-top: 3px; font-size: 0.85rem; }
  table.k { width: 100%; border-collapse: collapse; font-size: 0.92rem; margin-bottom: 18px; }
  table.k th, table.k td { text-align: left; padding: 9px 8px; border-bottom: 1px solid rgba(255,255,255,0.12); vertical-align: middle; }
  table.k th { font-size: 0.72rem; letter-spacing: 1px; text-transform: uppercase; color: rgba(255,255,255,0.55); }
  table.k td.r { text-align: right; }
  .maerke { display: inline-block; padding: 1px 9px; border-radius: 20px; font-size: 0.76rem; border: 1px solid rgba(255,255,255,0.3); }
  .maerke.betalt-m { background: rgba(80,190,120,0.3); border-color: rgba(140,230,170,0.6); }
  .maerke.afventer { background: rgba(220,170,60,0.3); border-color: rgba(255,210,120,0.6); }
  .maerke.afvist { background: rgba(200,60,60,0.32); border-color: rgba(255,150,150,0.65); }
  .smaa { font-size: 0.82rem; color: rgba(255,255,255,0.6); }
  button.lille {
    font-size: 0.85rem; padding: 6px 13px; border-radius: 8px; cursor: pointer;
    background: transparent; color: #cfe9ff; border: 1px solid rgba(255,255,255,0.3);
  }
  button.lille:hover { background: rgba(150,210,255,0.18); }
  .k-bank {
    display: grid; grid-template-columns: 100px 140px 1fr auto; gap: 10px; align-items: end;
    padding: 14px 16px; border-radius: 12px; background: rgba(255,255,255,0.05); border: 1px solid rgba(255,255,255,0.14);
  }
  .k-bank .felt { gap: 5px; }
  /* Husstandens eget kontingent: ét felt og en knap. */
  .k-bank.k-eget { grid-template-columns: 1fr auto; margin-bottom: 16px; }
  .k-bank input, .k-bank select {
    padding: 10px 12px; border-radius: 10px; border: 1px solid rgba(255,255,255,0.26);
    background: rgba(255,255,255,0.08); color: #fff; font: inherit; font-size: 16px; width: 100%;
  }
  .k-bank select option { color: #000; }
  @media (max-width: 620px) {
    .gitter { grid-template-columns: 1fr; }
    .k-bank { grid-template-columns: 1fr 1fr; }
    .k-bank button { grid-column: 1 / -1; }
    .k-bank.k-eget { grid-template-columns: 1fr; }
  }
</style>
</head>
<body>
  <div class="container">
    <div class="panel">
      <h1><?php echo $nyRaekke ? 'Ny beboer' : $e($v['kontaktperson']); ?></h1>
      <p class="sti">
        <a href="admin.php">&larr; Admin</a>
        <?php if (!$nyRaekke): ?>
          &nbsp;·&nbsp; <?php echo $e($v['sommerhusadresse']); ?>
        <?php endif; ?>
      </p>

      <?php if ($fejl !== ''): ?>
        <div class="besked fejl"><?php echo $e($fejl); ?></div>
      <?php elseif ($besked !== ''): ?>
        <div class="besked ok"><?php echo $e($besked); ?></div>
      <?php endif; ?>

      <form method="post">
        <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
        <input type="hidden" name="id" value="<?php echo (int)$id; ?>">

        <div class="gitter">
          <?php foreach (BEBOER_FELTER as $felt => $info): ?>
            <?php if ($info['type'] === 'ja-nej'): ?>
              <div class="felt afkryds">
                <input id="f-<?php echo $e($felt); ?>" type="checkbox" name="<?php echo $e($felt); ?>"
                       value="1"<?php echo $v[$felt] === '1' ? ' checked' : ''; ?>>
                <label for="f-<?php echo $e($felt); ?>"><?php echo $e($info['navn']); ?></label>
              </div>
            <?php elseif ($info['type'] === 'valg'): ?>
              <div class="felt">
                <label for="f-<?php echo $e($felt); ?>"><?php echo $e($info['navn']); ?></label>
                <select id="f-<?php echo $e($felt); ?>" name="<?php echo $e($felt); ?>">
                  <option value="ejer"<?php echo $v[$felt] === 'ejer' ? ' selected' : ''; ?>>Ejer</option>
                  <option value="medejer"<?php echo $v[$felt] === 'medejer' ? ' selected' : ''; ?>>Medejer</option>
                </select>
              </div>
            <?php else: ?>
              <div class="felt<?php echo in_array($felt, ['sommerhusadresse', 'kontaktperson', 'hjemmeadresse'], true) ? ' bred' : ''; ?>">
                <label for="f-<?php echo $e($felt); ?>"><?php echo $e($info['navn']); ?></label>
                <input id="f-<?php echo $e($felt); ?>"
                       type="<?php echo $info['type'] === 'mail' ? 'email' : 'text'; ?>"
                       name="<?php echo $e($felt); ?>" maxlength="255"
                       value="<?php echo $e($v[$felt]); ?>">
              </div>
            <?php endif; ?>

            <?php if ($felt === 'telefon2'): ?>
              <?php // Ekstra Gem midt i formularen, så man ikke skal rulle ned efter mail og telefon. ?>
              <div class="felt bred gem-midt">
                <button type="submit" class="gem"><?php echo $nyRaekke ? 'Opret' : 'Gem'; ?></button>
              </div>
            <?php endif; ?>
          <?php endforeach; ?>

          <div class="felt bred">
            <label for="f-bfe">BFE-nummer</label>
            <input id="f-bfe" type="text" name="bfe" maxlength="12"
                   inputmode="numeric" pattern="[0-9]*"
                   value="<?php echo $e($v['bfe']); ?>">
            <p class="hjaelp">
              Ejendommens nummer i Det Fælleskommunale Ejendomsstamregister.
              Slå sommerhusadressen op på
              <a href="https://boligejer.dk/" target="_blank" rel="noopener">boligejer.dk</a>
              og klik videre til OIS. Tallet står til sidst i adressen på den
              side, du ender på &mdash; fx nyt.ois.dk/search/<b>9856478</b>.
              Når det står her, kan ejeren slås op direkte fra kartoteket.
            </p>
          </div>

          <div class="felt bred">
            <label for="f-noter">Note — kun til bestyrelsen</label>
            <textarea id="f-noter" name="noter"><?php echo $e($v['noter']); ?></textarea>
          </div>
        </div>

        <div class="knapper">
          <button type="submit" class="gem"><?php echo $nyRaekke ? 'Opret' : 'Gem'; ?></button>
          <a class="knap retur" href="admin.php">Tilbage</a>

          <?php if (!$nyRaekke): ?>
            <button type="submit" name="handling" value="slet" class="slet"
                    onclick="return confirm('Slet <?php echo $e($v['kontaktperson']); ?> fra kartoteket? Det kan ikke fortrydes.');">
              Slet rækken
            </button>
          <?php endif; ?>
        </div>
      </form>

      <?php if (!$nyRaekke && isset($raekke)): ?>
        <p class="status">
          Kilde: <?php echo $raekke['kilde'] === 'ny-beboer' ? 'tilmeldt selv på Ny beboer' : 'bestyrelsens regneark'; ?>.
          Status: <?php echo $raekke['status'] === 'afventer_oplysninger' ? 'afventer hjemmeadresse' : 'aktiv'; ?>.
          <?php if ($raekke['created_at']): ?>
            Oprettet <?php echo $e(date('d-m-Y', strtotime($raekke['created_at']))); ?>.
          <?php endif; ?>
          <?php if ($raekke['updated_at']): ?>
            Sidst rettet <?php echo $e(date('d-m-Y', strtotime($raekke['updated_at']))); ?>.
          <?php endif; ?>
        </p>
      <?php endif; ?>
    </div>

    <?php if ($person !== null): ?>
      <div class="panel">
        <h2>Login</h2>
        <p class="tekst">
          <?php if ($hus['logins'] !== []): ?>
            <?php echo $e($hus['adresse']); ?> har
            <?php echo count($hus['logins']); ?> login<?php echo count($hus['logins']) === 1 ? '' : 's'; ?>:
            <?php echo $e(implode(', ', array_column($hus['logins'], 'username'))); ?>.
          <?php else: ?>
            Ingen på <?php echo $e($hus['adresse']); ?> har et login endnu.
          <?php endif; ?>
        </p>

        <?php $modtager = admin_person_mail($person); ?>
        <p class="tekst"><b><?php echo $e($modtager['navn']); ?></b>
          <?php if ($person['login'] !== null): ?>
            har login som <?php echo $e($person['login']['username']); ?>.
          <?php else: ?>
            har ikke selv et login endnu.
          <?php endif; ?>
          <?php if ($person['sendt'] !== null): ?>
            Fik sidst en kode <?php echo $e(date('d-m-Y', strtotime($person['sendt']))); ?>.
          <?php else: ?>
            Har ikke fået en kode endnu.
          <?php endif; ?>
        </p>

        <?php if ($modtager['mail'] !== ''): ?>
          <p class="tekst">En ny kode sendes til
            <b><?php echo $e($modtager['navn']); ?></b> (<?php echo $e($modtager['mail']); ?>).
            <?php echo $e($modtager['navn']); ?>s tidligere kode holder op med
            at virke<?php echo $person['login'] !== null ? ', og loginnet lukkes, til den nye kode er brugt' : ''; ?>.
            De andre på adressen beholder deres login.</p>
          <form method="post" data-bekraeft="<?php echo $e(admin_send_spoergsmaal($person, (int)$user['id'])); ?>">
            <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
            <input type="hidden" name="id" value="<?php echo (int)$id; ?>">
            <button type="submit" name="handling" value="send-kode" class="gem">Send login</button>
          </form>
        <?php else: ?>
          <p class="tekst">Koden kan ikke sendes: <?php echo $e($modtager['navn']); ?>
            har ingen brugbar mail. Skriv en mail ovenfor og gem, så kommer
            knappen frem.</p>
        <?php endif; ?>
      </div>
    <?php endif; ?>

    <?php if ($hus !== null && $hus['personer'] !== []): ?>
      <div class="panel" id="kontingent">
        <?php [$kKlasse, $kTekst, $kTitel] = $kStatus; ?>
        <div class="k-top">
          <div>
            <h2>Kontingent</h2>
            <p class="smaa"><?php echo $e($hus['adresse']); ?> · gælder hele husstanden</p>
          </div>
          <span class="betalt <?php echo $kKlasse; ?>" title="<?php echo $e($kTitel); ?>"><?php
            echo (int)date('Y'); ?>: <?php echo $e($kTekst); ?></span>
        </div>
        <p class="tekst"><?php echo $e($kTitel); ?></p>

        <?php if ($kFejl !== ''): ?>
          <div class="besked fejl"><?php echo $e($kFejl); ?></div>
        <?php endif; ?>

        <form method="post" class="k-bank k-eget">
          <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
          <input type="hidden" name="id" value="<?php echo (int)$id; ?>">
          <div class="felt">
            <label for="k_eget">Husstandens kontingent pr. år (kr.)</label>
            <input id="k_eget" name="k_eget" type="text" inputmode="decimal"
                   placeholder="<?php echo $e(number_format($kForening / 100, 2, ',', '.')); ?>"
                   value="<?php echo $kBeloeb > 0 ? $e(number_format($kBeloeb / 100, 2, ',', '.')) : ''; ?>">
          </div>
          <button type="submit" name="handling" value="kontingent-beloeb" class="gem">Gem beløb</button>
        </form>
        <p class="hjaelp" style="margin:-8px 0 18px;">
          <?php if ($kEget !== null): ?>
            <b>Husstanden har sit eget beløb.</b> Foreningens kontingent er <?php echo $e(kontingent_kr($kForening)); ?>.
          <?php else: ?>
            Følger foreningens kontingent (<?php echo $e(kontingent_kr($kForening)); ?>, sættes på admin-siden).
          <?php endif; ?>
          Det er dette beløb, der vises for husstanden, og halvdelen trækkes på et tilmeldt kort hvert halve år.
          Skriv foreningens beløb eller tøm feltet for at følge foreningens igen.</p>

        <?php if ($kAftale !== null): ?>
          <div class="k-kort">
            <div>
              <b><?php echo $e($kAftale['kort'] !== '' ? $kAftale['kort'] : 'Betalingskort'); ?></b>
              <?php if ((int)$kAftale['test'] === 1): ?><span class="maerke afventer">testkort</span><?php endif; ?>
              <small>Tilmeldt af <?php echo $e($kAftale['navn']); ?> <?php echo $e(date('d-m-Y', strtotime((string)$kAftale['aktiv_at']))); ?>
                · trækkes automatisk hvert halve år, næste gang <?php echo $e(kontingent_dato(kontingent_naeste_traekdag($pdo))); ?></small>
            </div>
            <form method="post" data-bekraeft="Afmeld kortet for <?php echo $e($hus['adresse']); ?>? Så trækkes kontingentet ikke automatisk.">
              <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
              <input type="hidden" name="id" value="<?php echo (int)$id; ?>">
              <button type="submit" name="handling" value="kontingent-afmeld" class="lille">Afmeld kort</button>
            </form>
          </div>
        <?php else: ?>
          <div class="k-kort ingen">
            <div>Intet kort tilmeldt.
              <small>Et medlem på adressen kan tilmelde kort under Kontingent, når de er logget ind.</small></div>
          </div>
        <?php endif; ?>

        <?php if ($kBetalinger): ?>
          <table class="k">
            <thead><tr><th>Periode</th><th>Beløb</th><th>Betalt</th><th>Status</th><th>Dato</th><th></th></tr></thead>
            <tbody>
              <?php foreach ($kBetalinger as $b): ?>
                <tr>
                  <td><b><?php echo $e(ucfirst(kontingent_termin_navn((int)$b['termin'], (int)$b['aar']))); ?></b></td>
                  <td><?php echo $e(kontingent_kr((int)$b['beloeb'])); ?></td>
                  <td><?php echo $b['metode'] === 'bank' ? 'via bank' : 'med kort'; ?>
                    <?php if ($b['metode'] === 'bank' && $b['registreret_af'] !== ''): ?>
                      <div class="smaa">registreret af <?php echo $e($b['registreret_af']); ?></div>
                    <?php elseif ($b['status'] === 'afvist' && $b['fejl'] !== ''): ?>
                      <div class="smaa"><?php echo $e($b['fejl']); ?></div>
                    <?php endif; ?>
                  </td>
                  <td><span class="maerke <?php echo $b['status'] === 'betalt' ? 'betalt-m' : $e($b['status']); ?>"><?php
                    echo $e($kStatusTekst[$b['status']] ?? $b['status']); ?></span></td>
                  <td><?php echo $e(date('d-m-Y', strtotime((string)($b['afgjort_at'] ?? $b['created_at'])))); ?></td>
                  <td class="r">
                    <?php if ($b['metode'] === 'bank'): ?>
                      <form method="post" data-bekraeft="Fjern bankbetalingen for <?php echo $e(kontingent_termin_navn((int)$b['termin'], (int)$b['aar'])); ?>? Så kan et tilmeldt kort blive trukket for det.">
                        <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
                        <input type="hidden" name="id" value="<?php echo (int)$id; ?>">
                        <input type="hidden" name="betaling_id" value="<?php echo (int)$b['id']; ?>">
                        <button type="submit" name="handling" value="kontingent-bank-slet" class="lille">Fortryd</button>
                      </form>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php else: ?>
          <p class="tekst smaa">Ingen betalinger registreret endnu.</p>
        <?php endif; ?>

        <form method="post" class="k-bank">
          <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
          <input type="hidden" name="id" value="<?php echo (int)$id; ?>">
          <div class="felt">
            <label for="k_aar">År</label>
            <input id="k_aar" name="k_aar" type="number" required min="2020" max="<?php echo (int)date('Y') + 1; ?>" value="<?php echo (int)date('Y'); ?>">
          </div>
          <div class="felt">
            <label for="k_termin">For</label>
            <select id="k_termin" name="k_termin">
              <option value="0">Hele året</option>
              <?php for ($t = 1; $t <= KONTINGENT_TERMINER; $t++): ?>
                <option value="<?php echo $t; ?>"><?php echo $e(ucfirst(kontingent_termin_navn($t))); ?></option>
              <?php endfor; ?>
            </select>
          </div>
          <div class="felt">
            <label for="k_beloeb">Betalt via bank (kr.)</label>
            <input id="k_beloeb" name="k_beloeb" type="text" inputmode="decimal" required placeholder="fx 1.250,00"
                   value="<?php echo $kBeloeb > 0 ? $e(number_format($kBeloeb / 100, 2, ',', '.')) : ''; ?>">
          </div>
          <button type="submit" name="handling" value="kontingent-bank" class="gem">Registrér som betalt</button>
        </form>
        <p class="hjaelp" style="margin-top:8px;">Har husstanden betalt ved bankoverførsel, så registrér det her.
          Vælg, om det dækker hele året eller ét halvår. Så tæller det som betalt, og et tilmeldt
          kort bliver ikke trukket for den periode.</p>
      </div>
    <?php endif; ?>

    <?php if ($hus !== null && $ejerStatus !== null): ?>
      <div class="panel" id="ejerhistorik">
        <div class="k-top">
          <div>
            <h2>Ejerhistorik</h2>
            <p class="smaa"><?php echo $e($hus['adresse']); ?> · ejerne, som de står hos OIS</p>
          </div>
          <span class="betalt <?php echo $ejerKlasse[$ejerStatus['farve']]; ?>"><?php echo $e($ejerOrd[$ejerStatus['farve']]); ?></span>
        </div>
        <p class="tekst"><?php echo $e($ejerStatus['tekst']); ?></p>

        <?php if ($ejerHistorik): ?>
          <table class="k">
            <thead><tr><th>Set første gang</th><th>Ejere hos OIS</th></tr></thead>
            <tbody>
              <?php foreach ($ejerHistorik as $i => $hr): ?>
                <tr>
                  <td><b><?php echo $e(date('d-m-Y', strtotime((string)$hr['set_at']))); ?></b>
                    <?php if ($i === 0): ?><div class="smaa">nuværende</div><?php endif; ?></td>
                  <td><?php echo $e(implode(', ', $hr['navne'])); ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
        <p class="hjaelp" style="margin-top:8px;">Ejernavnene hentes fra OIS den 10. i hver måned. Skifter de,
          kommer der en ny linje øverst. Datoen er den dag, de nye navne blev set første gang — ikke skødedatoen.
          Tjekket startede i november 2026, så 01-12-2026 betyder "set senest da".</p>
      </div>
    <?php endif; ?>
  </div>
<script>
  document.addEventListener('submit', function (e) {
    var spoerg = e.target.getAttribute('data-bekraeft');
    if (spoerg && !confirm(spoerg)) { e.preventDefault(); }
  });
</script>
</body>
</html>
