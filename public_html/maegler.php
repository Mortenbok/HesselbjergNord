<?php
/**
 * Mæglersiden — foreningens materiale til ejendomsmæglere.
 *
 * Mægleren kommer hertil med et personligt link fra admin.php
 * (hesselbjergnord.dk/maegler/K7M2-P9QX-4HTW-8RNC), der virker i 48 timer.
 * maegler/index.php logger ind og sender videre hertil, så koden ikke
 * bliver stående i adresselinjen. Se includes/maegler.php.
 *
 * Bestyrelsen kan se siden, som mæglerne ser den, når den er logget ind.
 */

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/documents.php';
require_once __DIR__ . '/includes/maegler.php';

header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store, private');

$e = 'beboer_e';
$fejl = '';

if (isset($_GET['t'])) {
    $svar = maegler_log_ind($pdo, (string)$_GET['t']);

    if ($svar === 'ok') {
        header('Location: maegler.php', true, 303);
        exit;
    }

    $fejl = $svar;
} elseif (in_array($_GET['fejl'] ?? '', ['udloebet', 'ukendt', 'brugt'], true)) {
    // Fra maegler/index.php, når koden i linket ikke virker.
    $fejl = (string)$_GET['fejl'];
} elseif (isset($_GET['ud'])) {
    maegler_log_ud($pdo);
    $fejl = 'logget-ud';
}

$maegler = $fejl === '' ? maegler_aktiv() : null;
$bruger = auth_user();
$forhaandsvisning = $maegler === null && $fejl === '' && beboer_can_manage($bruger);

if ($maegler === null && !$forhaandsvisning && $fejl === '') {
    $fejl = 'ingen';
}

if ($maegler !== null) {
    maegler_noter_visning($pdo, (int)$maegler['id']);
}

$arkiv = $fejl === '' ? documents_list($pdo) : [];
$udloeber = $maegler !== null ? maegler_tid((string)$maegler['udloeber_at']) : '';
$navn = $maegler !== null ? ($maegler['navn'] !== '' ? $maegler['navn'] : $maegler['mail']) : '';

if ($fejl !== '') {
    http_response_code($fejl === 'logget-ud' ? 200 : 403);
}
?>
<!DOCTYPE html>
<html lang="da">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<meta name="referrer" content="no-referrer">
<title>Til ejendomsmæglere — Hesselbjerg Nord</title>
<link rel="icon" type="image/jpeg" href="favicon.jpg">
<style>
  * { margin: 0; padding: 0; box-sizing: border-box; }
  html, body { min-height: 100%; font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; }
  body {
    background: url('beach-bg.jpg') no-repeat center center fixed;
    background-size: cover; color: #fff; position: relative;
  }
  body::before { content: ""; position: fixed; inset: 0; background: rgba(0,0,0,0.55); z-index: 0; }
  .container { position: relative; z-index: 1; max-width: 900px; margin: 0 auto; padding: 28px 16px 60px; }
  .top { text-align: center; padding: 30px 0 26px; }
  .badge {
    display: inline-block; margin-bottom: 14px; padding: 8px 20px;
    border: 2px solid rgba(255,255,255,0.8); border-radius: 30px;
    font-size: 0.85rem; letter-spacing: 3px; text-transform: uppercase;
    background: rgba(255,255,255,0.08);
  }
  h1 { font-size: clamp(2rem, 6vw, 3rem); letter-spacing: 1px; text-shadow: 0 2px 10px rgba(0,0,0,0.6); }
  .undertitel { margin-top: 8px; font-weight: 300; font-size: 1.1rem; color: rgba(255,255,255,0.9); }
  .panel {
    background: rgba(10, 20, 25, 0.6); border: 1px solid rgba(255,255,255,0.18);
    border-radius: 18px; padding: 24px clamp(18px, 4vw, 30px); margin-bottom: 18px; backdrop-filter: blur(4px);
  }
  h2 { font-size: 1.3rem; margin-bottom: 12px; }
  h3 { font-size: 1rem; margin: 18px 0 8px; color: rgba(255,255,255,0.85); }
  p, li { line-height: 1.6; font-weight: 300; color: rgba(255,255,255,0.92); }
  p + p { margin-top: 10px; }
  ul.punkter { margin: 8px 0 0 20px; }
  a { color: #cfe9ff; }
  .personlig {
    display: flex; flex-wrap: wrap; gap: 10px 18px; align-items: center; justify-content: space-between;
    background: rgba(150, 210, 255, 0.14); border-color: rgba(150, 210, 255, 0.45);
  }
  .personlig b { font-weight: 600; }
  .personlig small { display: block; color: rgba(255,255,255,0.7); margin-top: 2px; }
  .knap {
    display: inline-block; padding: 9px 18px; border-radius: 10px; text-decoration: none; color: #fff;
    border: 1px solid rgba(255,255,255,0.4); background: rgba(255,255,255,0.1); white-space: nowrap;
  }
  .knap:hover { background: rgba(255,255,255,0.2); }
  .knap.blaa { background: rgba(70, 150, 225, 0.5); border-color: rgba(150, 200, 255, 0.7); }
  .fakta { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 10px; margin-top: 16px; }
  .fakta div {
    background: rgba(255,255,255,0.06); border: 1px solid rgba(255,255,255,0.14);
    border-radius: 12px; padding: 12px 14px;
  }
  .fakta b { display: block; font-size: 1.25rem; }
  .fakta span { font-size: 0.82rem; color: rgba(255,255,255,0.65); }
  .vigtigt {
    margin-top: 14px; padding: 12px 14px; border-radius: 12px;
    background: rgba(170, 120, 20, 0.25); border: 1px solid rgba(255, 200, 100, 0.4);
  }
  .doc {
    display: flex; gap: 12px; align-items: center; justify-content: space-between;
    padding: 10px 0; border-bottom: 1px solid rgba(255,255,255,0.1);
  }
  .doc:last-child { border-bottom: 0; }
  .doc .titel { font-weight: 400; }
  .doc .meta { font-size: 0.8rem; color: rgba(255,255,255,0.6); }
  .doc .knapper { display: flex; gap: 6px; flex-shrink: 0; }
  .doc .knap { padding: 5px 12px; font-size: 0.85rem; }
  .tom { color: rgba(255,255,255,0.6); font-size: 0.92rem; }
  .besked { text-align: center; }
  .besked p { max-width: 52ch; margin-left: auto; margin-right: auto; }
  .besked .knap { margin-top: 18px; }
  footer { position: relative; z-index: 1; text-align: center; padding: 10px 10px 30px; font-size: 0.85rem; color: rgba(255,255,255,0.8); }
  @media (max-width: 560px) {
    .doc { flex-direction: column; align-items: flex-start; }
  }
</style>
</head>
<body>
  <div class="container">
    <div class="top">
      <span class="badge">Grundejerforeningen</span>
      <h1>Hesselbjerg Nord</h1>
      <p class="undertitel">Information til ejendomsmæglere</p>
    </div>

    <?php if ($fejl !== ''): ?>
      <div class="panel besked">
        <?php if ($fejl === 'udloebet'): ?>
          <h2>Linket er udløbet</h2>
          <p>Adgangen for ejendomsmæglere virker i <?php echo MAEGLER_TIMER; ?> timer,
            og dette link er udløbet eller lukket. Skriv til bestyrelsen, så
            sender vi et nyt.</p>
        <?php elseif ($fejl === 'brugt'): ?>
          <h2>Linket er allerede brugt</h2>
          <p>Linket virker kun én gang, og det er åbnet før. Har du brug for at
            se materialet igen — eller på en anden computer — så skriv til
            bestyrelsen, så sender vi et nyt link.</p>
        <?php elseif ($fejl === 'logget-ud'): ?>
          <h2>Du er logget ud</h2>
          <p>Linket fra mailen virker kun én gang. Skal du se materialet igen,
            så skriv til bestyrelsen, så sender vi et nyt link.</p>
        <?php else: ?>
          <h2>Ingen adgang</h2>
          <p>Siden kræver et personligt link fra foreningen. Er du
            ejendomsmægler og skal bruge foreningens materiale, så skriv til
            bestyrelsen.</p>
        <?php endif; ?>
        <a class="knap blaa" href="mailto:bestyrelsen@hesselbjergnord.dk">bestyrelsen@hesselbjergnord.dk</a>
      </div>

    <?php else: ?>
      <div class="panel personlig">
        <div>
          <?php if ($forhaandsvisning): ?>
            <b>Forhåndsvisning for bestyrelsen</b>
            <small>Sådan ser mæglerne siden. Her står ellers mæglerens navn og udløbstid.</small>
          <?php else: ?>
            Personlig adgang for <b><?php echo $e($navn); ?></b><?php
              echo $maegler['firma'] !== '' ? ', ' . $e($maegler['firma']) : ''; ?>
            <small>
              <?php if ($maegler['ejendom'] !== ''): ?>Vedrørende <?php echo $e($maegler['ejendom']); ?> · <?php endif; ?>
              Adgangen udløber <?php echo $e($udloeber); ?>
            </small>
          <?php endif; ?>
        </div>
        <?php if ($forhaandsvisning): ?>
          <a class="knap" href="admin.php">Tilbage til admin</a>
        <?php else: ?>
          <a class="knap" href="maegler.php?ud=1">Log ud</a>
        <?php endif; ?>
      </div>

      <div class="panel">
        <h2>Om foreningen</h2>
        <p>Grundejerforeningen Hesselbjerg Nord dækker sommerhusområdet nord for
          Hesselbjerg på Sydlangeland, <?php echo $e(HBN_POSTNR . ' ' . HBN_BY); ?> — mellem
          Ristinge Strand og Ristinge Klint. Foreningen varetager grundejernes
          fælles interesser i området, herunder vejene.</p>

        <div class="fakta">
          <div><b>20</b><span>veje i foreningen</span></div>
          <div><b>ca. 200</b><span>husstande</span></div>
          <div><b>42 ha</b><span>område i alt</span></div>
          <div><b>Pligtigt</b><span>medlemskab for grundejere</span></div>
        </div>

        <div class="vigtigt">
          <p><b>Ved ejerskifte:</b> Medlemskab er pligtigt for alle ejere af fast
            ejendom i området (vedtægternes § 2). Sælger skal oplyse foreningen om
            køberens navn og adresse senest 14 dage efter ejerskiftet (§ 3) — skriv
            til <a href="mailto:bestyrelsen@hesselbjergnord.dk">bestyrelsen@hesselbjergnord.dk</a>.</p>
        </div>

        <h3>Se også</h3>
        <ul class="punkter">
          <li><a href="omraade.html" target="_blank" rel="noopener">Kort over området og ordensregler</a></li>
          <li><a href="aarshjul.php" target="_blank" rel="noopener">Årshjul — generalforsamling, arbejdsdag og aktiviteter</a></li>
          <li><a href="bestyrelsen.php" target="_blank" rel="noopener">Bestyrelsen</a></li>
          <li><a href="hjertestarter.html" target="_blank" rel="noopener">Hjertestarter i området</a></li>
        </ul>
      </div>

      <div class="panel">
        <h2>Vedtægter</h2>
        <div class="doc">
          <div>
            <div class="titel">Vedtægter for Grundejerforeningen Hesselbjerg Nord</div>
            <div class="meta">Gældende, vedtaget 19. februar 2017 · PDF</div>
          </div>
          <div class="knapper">
            <a class="knap" href="vedtaegter.php?fil=pdf" target="_blank" rel="noopener">Åbn</a>
            <a class="knap" href="vedtaegter.php?fil=pdf&amp;download=1">Hent</a>
          </div>
        </div>
      </div>

      <?php foreach (['regnskab', 'referat', 'dagsorden'] as $mappe): ?>
        <?php $info = DOCUMENT_FOLDERS[$mappe]; ?>
        <div class="panel">
          <h2><?php echo $e($mappe === 'regnskab' ? 'Regnskaber og budgetter' : ($mappe === 'referat' ? 'Referater fra generalforsamlinger' : 'Dagsordener')); ?></h2>
          <?php if (($arkiv[$mappe] ?? []) === []): ?>
            <p class="tom"><?php echo $e($info['tom']); ?> Skriv til bestyrelsen, hvis du mangler noget.</p>
          <?php else: ?>
            <?php foreach ($arkiv[$mappe] as $aar => $docs): ?>
              <h3><?php echo (int)$aar; ?></h3>
              <?php foreach ($docs as $doc): ?>
                <div class="doc">
                  <div>
                    <div class="titel"><?php echo $e($doc['title']); ?></div>
                    <div class="meta"><?php echo $e(documents_kind($doc['original_name']) . ' · ' . documents_format_size((int)$doc['file_size'])); ?></div>
                  </div>
                  <div class="knapper">
                    <a class="knap" href="dokument.php?id=<?php echo (int)$doc['id']; ?>" target="_blank" rel="noopener">Åbn</a>
                    <a class="knap" href="dokument.php?id=<?php echo (int)$doc['id']; ?>&amp;download=1">Hent</a>
                  </div>
                </div>
              <?php endforeach; ?>
            <?php endforeach; ?>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>

      <div class="panel">
        <h2>Spørgsmål</h2>
        <p>Mangler du oplysninger til salgsopstillingen — fx om kontingent,
          restancer eller planlagte arbejder på vejene — så skriv til bestyrelsen
          på <a href="mailto:bestyrelsen@hesselbjergnord.dk">bestyrelsen@hesselbjergnord.dk</a>.</p>
      </div>
    <?php endif; ?>
  </div>

  <footer>&copy; <?php echo date('Y'); ?> Grundejerforeningen Hesselbjerg Nord</footer>
</body>
</html>
