<?php
/**
 * Kontingent — medlemmet tilmelder husstandens kort, så kontingentet
 * trækkes automatisk to gange om året (halvårligt). Erstatter betalingsservice.html og
 * kontingent.html.
 *
 * Kortet skrives hos QuickPay, ikke her. Se includes/kontingent.php for
 * reglerne (én aftale pr. husstand, første træk på næste trækdato osv.).
 *
 * Før tilmelding (og skift af kort) skal medlemmet sætte flueben i
 * betingelserne. Det tjekkes både i browseren (required) og her på
 * serveren. Teksten står i includes/betingelser.php og vises også offentligt
 * på handelsbetingelser.php.
 */

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/kontingent.php';
require_once __DIR__ . '/includes/betingelser.php';

auth_require('index.html');

$user = auth_user();
$e = 'beboer_e';
$hus = kontingent_husstand_for_bruger($pdo, (int)$user['id']);
$besked = '';
$fejl = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $handling = (string)($_POST['handling'] ?? '');

    if (!auth_csrf_valid($_POST['csrf_token'] ?? null)) {
        $fejl = 'Siden var udløbet. Prøv igen.';
    } elseif ($hus === null) {
        $fejl = 'Dit login er ikke knyttet til en adresse i foreningen.';
    } elseif ($handling === 'tilmeld' && ($_POST['accepter'] ?? '') !== '1') {
        $fejl = 'Sæt flueben ved betingelserne for automatisk kortbetaling for at fortsætte.';
    } elseif ($handling === 'tilmeld') {
        $svar = kontingent_tilmeld($pdo, $hus, $user, admin_base_url(), BETINGELSER_VERSION);

        if ($svar['ok']) {
            header('Location: ' . $svar['url'], true, 303);
            exit;
        }

        $fejl = $svar['fejl'];
    } elseif ($handling === 'afmeld') {
        $aftale = kontingent_aktiv_aftale($pdo, $hus['noegle']);

        if ($aftale !== null && kontingent_luk_aftale($pdo, $aftale, 'afmeldt', (string)$user['display_name'])) {
            header('Location: kontingent.php?besked=afmeldt', true, 303);
            exit;
        }

        $fejl = 'Kortet kunne ikke afmeldes lige nu. Prøv igen om lidt, eller skriv til bestyrelsen.';
    }
}

// Tilbage fra QuickPays betalingsvindue: slå aftalen op med det samme, så
// siden viser det rigtige, selv om callbacken ikke er nået frem endnu.
if (($_GET['retur'] ?? '') === 'ok' && $hus !== null && qp_klar()) {
    $stmt = $pdo->prepare(
        "SELECT * FROM kontingent_aftale WHERE husstand = :h AND user_id = :u AND status = 'oprettet'
            AND qp_id IS NOT NULL ORDER BY id DESC LIMIT 1"
    );
    $stmt->execute([':h' => $hus['noegle'], ':u' => (int)$user['id']]);

    if ($ny = $stmt->fetch()) {
        $svar = qp_kald('GET', '/subscriptions/' . (int)$ny['qp_id']);

        if ($svar['ok']) {
            kontingent_opdater_aftale($pdo, $svar['data']);
        }
    }

    $besked = 'Tak! Dit kort er tilmeldt.';
} elseif (($_GET['retur'] ?? '') === 'annulleret') {
    $besked = 'Tilmeldingen blev afbrudt. Der er ikke trukket noget.';
} elseif (($_GET['besked'] ?? '') === 'afmeldt') {
    $besked = 'Kortet er afmeldt. Der bliver ikke trukket mere på det.';
}

$aftale = $hus !== null ? kontingent_aktiv_aftale($pdo, $hus['noegle']) : null;
$betalinger = $hus !== null ? kontingent_betalinger($pdo, $hus['noegle']) : [];
$beloeb = $hus !== null ? kontingent_beloeb_hus($pdo, $hus['noegle']) : kontingent_beloeb($pdo);
$naeste = kontingent_naeste_traekdag($pdo);
$aaben = qp_klar() && $beloeb > 0;
$csrf = auth_csrf_token();

// Hvornår trækkes det næste gang for denne husstand? Et kort, der
// tilmeldes på selve trækdagen, trækkes først ved næste termin. Et kort,
// der var tilmeldt før i dag, trækkes også i dag, hvis i dag er en trækdag.
$foerI = $aftale !== null && substr((string)$aftale['aktiv_at'], 0, 10) < date('Y-m-d');
$foersteTraek = kontingent_traek_efter($pdo, date('Y-m-d'), $foerI)[2];
$traekBeloeb = kontingent_termin_beloeb($beloeb, 1);
$datoer = kontingent_traekdatoer_tekst($pdo);

$statusTekst = ['betalt' => 'Betalt', 'afventer' => 'Behandles', 'afvist' => 'Afvist'];
?>
<!DOCTYPE html>
<html lang="da">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<title>Kontingent — Hesselbjerg Nord</title>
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

  .container { position: relative; z-index: 1; max-width: 820px; margin: 0 auto; padding: 24px 16px 70px; }
  .panel {
    background: rgba(10, 20, 25, 0.6); border: 1px solid rgba(255,255,255,0.18);
    border-radius: 18px; padding: 24px clamp(18px, 4vw, 30px); margin-bottom: 18px; backdrop-filter: blur(4px);
  }
  h1 { font-size: clamp(1.9rem, 5vw, 2.5rem); margin-bottom: 10px; }
  h2 { font-size: 1.25rem; margin-bottom: 12px; }
  p, li { line-height: 1.6; font-weight: 300; color: rgba(255,255,255,0.92); }
  p + p { margin-top: 10px; }
  a { color: #cfe9ff; }
  .tal { display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 10px; margin-top: 16px; }
  .tal div { background: rgba(255,255,255,0.06); border: 1px solid rgba(255,255,255,0.14); border-radius: 12px; padding: 12px 14px; }
  .tal b { display: block; font-size: 1.3rem; }
  .tal span { font-size: 0.82rem; color: rgba(255,255,255,0.65); }
  .kort {
    display: flex; flex-wrap: wrap; gap: 14px; align-items: center; justify-content: space-between;
    padding: 16px 18px; border-radius: 14px;
    background: rgba(80,190,120,0.18); border: 1px solid rgba(140,230,170,0.5);
  }
  .kort.ingen { background: rgba(255,255,255,0.06); border-color: rgba(255,255,255,0.2); }
  .kort b { font-size: 1.1rem; }
  .kort small { display: block; color: rgba(255,255,255,0.7); margin-top: 3px; }
  .knapper { display: flex; gap: 8px; flex-wrap: wrap; }
  button {
    font: inherit; color: #fff; cursor: pointer; border-radius: 10px; padding: 11px 20px;
    background: rgba(255,255,255,0.12); border: 1px solid rgba(255,255,255,0.4);
  }
  button:hover:not(:disabled) { background: rgba(255,255,255,0.2); }
  button:disabled { opacity: 0.5; cursor: default; }
  button.blaa { background: rgba(70,150,225,0.55); border-color: rgba(150,200,255,0.75); font-weight: 600; }
  button.blaa:hover:not(:disabled) { background: rgba(80,165,240,0.7); }
  button.lille { padding: 7px 14px; font-size: 0.88rem; }
  .besked { padding: 12px 14px; border-radius: 10px; margin-bottom: 16px; line-height: 1.5; }
  .besked.ok { background: rgba(40,140,70,0.32); color: #dcffe4; }
  .besked.fejl { background: rgba(180,40,40,0.35); color: #ffdede; }
  .besked.info { background: rgba(170,120,20,0.25); border: 1px solid rgba(255,200,100,0.4); }
  .maerke { display: inline-block; padding: 1px 9px; border-radius: 20px; font-size: 0.76rem; border: 1px solid rgba(255,255,255,0.3); }
  .maerke.betalt { background: rgba(80,190,120,0.3); border-color: rgba(140,230,170,0.6); }
  .maerke.afventer { background: rgba(220,170,60,0.3); border-color: rgba(255,210,120,0.6); }
  .maerke.afvist { background: rgba(200,60,60,0.32); border-color: rgba(255,150,150,0.65); }
  .maerke.test { background: rgba(160,120,255,0.3); border-color: rgba(200,170,255,0.6); }
  table { width: 100%; border-collapse: collapse; font-size: 0.92rem; }
  th, td { text-align: left; padding: 9px 8px; border-bottom: 1px solid rgba(255,255,255,0.12); }
  th { font-size: 0.74rem; letter-spacing: 1px; text-transform: uppercase; color: rgba(255,255,255,0.6); }
  ol.trin { margin: 6px 0 0 20px; }
  ol.trin li { margin-bottom: 6px; }
  .smaat { font-size: 0.85rem; color: rgba(255,255,255,0.65); }
  footer { position: relative; z-index: 1; text-align: center; padding: 10px 10px 30px; font-size: 0.85rem; color: rgba(255,255,255,0.8); }
  footer a { color: rgba(255,255,255,0.85); }
  label.accepter { display: flex; gap: 9px; align-items: flex-start; margin-top: 16px; line-height: 1.45; cursor: pointer; }
  label.accepter input { margin-top: 4px; width: 17px; height: 17px; flex: none; }
  .skift { margin-top: 10px; padding: 14px 18px; border-radius: 14px; background: rgba(255,255,255,0.06); border: 1px solid rgba(255,255,255,0.2); }
  .skift p { margin-top: 4px; }
  .skift label.accepter { margin-top: 10px; }
  <?php echo betingelser_css(); ?>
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
      <a href="kontingent.php" class="active">Kontingent</a>
      <?php if (($user['role'] ?? '') === 'bestyrelse'): ?>
        <a href="besked.php">Beskeder</a>
        <a href="admin.php">Admin</a>
        <a href="bogfoering.php">Regnskab</a>
      <?php endif; ?>
    </div>
    <div class="nav-account">
      <span class="nav-user">Logget ind som <?php echo $e($user['display_name']); ?></span>
      <a href="logout.php" class="login-btn">Log ud</a>
    </div>
  </nav>

  <div class="container">
    <div class="panel">
      <h1>Kontingent</h1>
      <p>Tilmeld husstandens betalingskort, så trækkes kontingentet automatisk
        to gange om året — halvdelen den <?php echo $e($datoer); ?>. Du skal ikke huske at betale, og foreningen slipper for
        at opkræve og rykke.</p>

      <div class="tal">
        <div><b><?php echo $beloeb > 0 ? $e(kontingent_kr($beloeb)) : '—'; ?></b><span>kontingent pr. år pr. husstand<?php
          echo $beloeb > 0 ? ' — trækkes som ' . KONTINGENT_TERMINER . ' × ' . $e(kontingent_kr($traekBeloeb)) : ''; ?></span></div>
        <div><b><?php echo $e(kontingent_dato($naeste)); ?></b><span>næste trækdato</span></div>
        <?php if ($hus !== null): ?>
          <div><b><?php echo $e($hus['adresse']); ?></b><span>din husstand</span></div>
        <?php endif; ?>
      </div>
    </div>

    <div class="panel">
      <?php if ($besked !== ''): ?><div class="besked ok"><?php echo $e($besked); ?></div><?php endif; ?>
      <?php if ($fejl !== ''): ?><div class="besked fejl"><?php echo $e($fejl); ?></div><?php endif; ?>

      <?php if ($hus === null): ?>
        <h2>Ingen adresse på dit login</h2>
        <p>Dit login er ikke knyttet til et sommerhus i foreningen, så du kan
          ikke tilmelde et kort herfra. Skriv til
          <a href="mailto:bestyrelsen@hesselbjergnord.dk">bestyrelsen@hesselbjergnord.dk</a>.</p>

      <?php elseif ($aftale !== null): ?>
        <h2>Husstandens kort</h2>
        <div class="kort">
          <div>
            <b><?php echo $e($aftale['kort'] !== '' ? $aftale['kort'] : 'Betalingskort'); ?></b>
            <?php if ((int)$aftale['test'] === 1): ?><span class="maerke test">testkort</span><?php endif; ?>
            <small>Tilmeldt af <?php echo $e($aftale['navn']); ?>
              <?php echo $e(kontingent_dato((string)$aftale['aktiv_at'])); ?> ·
              næste træk <?php echo $e(kontingent_dato($foersteTraek)); ?></small>
          </div>
          <div class="knapper">
            <button type="button" class="lille" data-vis="skift-kort" aria-expanded="false" aria-controls="skift-kort"
                    <?php echo $aaben ? '' : 'disabled'; ?>>Skift kort</button>
            <form method="post" data-bekraeft="Afmeld kortet? Så trækkes kontingentet ikke automatisk, og husstanden skal betale på anden vis.">
              <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
              <button type="submit" name="handling" value="afmeld" class="lille">Afmeld</button>
            </form>
          </div>
        </div>
        <?php // Skift kort: betingelserne vises først, når man vil skifte. ?>
        <form method="post" id="skift-kort" class="skift" hidden>
          <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
          <b>Skift til et andet kort</b>
          <p class="smaat">Du sendes til QuickPay og skriver det nye kort. Der trækkes ingen penge nu,
            og det nuværende kort afmeldes, når det nye er godkendt.</p>
          <label class="accepter"><input type="checkbox" name="accepter" value="1" required>
            <span>Jeg accepterer <a href="#betingelser">betingelserne for automatisk kortbetaling</a></span></label>
          <div class="knapper" style="margin-top:12px;">
            <button type="submit" name="handling" value="tilmeld" class="blaa lille">Fortsæt til QuickPay</button>
            <button type="button" class="lille" data-vis="skift-kort">Fortryd</button>
          </div>
        </form>
        <?php echo betingelser_kortlogoer(); ?>
        <p class="smaat" style="margin-top:12px;">Ét kort dækker hele husstanden.
          Du får en kvittering på mail, hver gang kontingentet er trukket.</p>

      <?php else: ?>
        <h2>Tilmeld kortbetaling</h2>
        <?php if (!$aaben): ?>
          <div class="besked info">Kortbetaling åbner snart. Indtil da betaler du
            kontingentet, som du plejer.</div>
        <?php endif; ?>
        <ol class="trin">
          <li>Tryk på knappen. Du sendes til QuickPay, foreningens betalingsudbyder.</li>
          <li>Skriv dit kort, og godkend med MitID eller din banks app.</li>
          <li><b>Der trækkes ingen penge nu.</b> Første gang trækkes kontingentet
            <?php echo $e(kontingent_dato($foersteTraek)); ?>, og derefter hvert halve år (den <?php echo $e($datoer); ?>).</li>
        </ol>
        <?php echo betingelser_kortlogoer(); ?>
        <form method="post">
          <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
          <label class="accepter"><input type="checkbox" name="accepter" value="1" required>
            <span>Jeg accepterer <a href="#betingelser">betingelserne for automatisk kortbetaling</a>:
              <?php echo $beloeb > 0 ? $e(kontingent_kr($traekBeloeb)) : 'halvdelen af kontingentet'; ?> trækkes hvert halve år
              den <?php echo $e($datoer); ?>, til jeg afmelder kortet.</span></label>
          <button type="submit" name="handling" value="tilmeld" class="blaa" style="margin-top:14px;" <?php echo $aaben ? '' : 'disabled'; ?>>
            Tilmeld kort for <?php echo $e($hus['adresse']); ?>
          </button>
        </form>
        <p class="smaat" style="margin-top:12px;">Ét kort dækker hele husstanden —
          det er nok, at én på adressen tilmelder sig. Foreningen ser aldrig dit
          kortnummer, og du kan altid afmelde igen her på siden.</p>
      <?php endif; ?>
    </div>

    <?php if ($betalinger): ?>
      <div class="panel">
        <h2>Betalinger</h2>
        <table>
          <thead><tr><th>Periode</th><th>Beløb</th><th>Status</th><th>Dato</th></tr></thead>
          <tbody>
            <?php foreach ($betalinger as $b): ?>
              <tr>
                <td><?php echo $e(ucfirst(kontingent_termin_navn((int)$b['termin'], (int)$b['aar']))); ?></td>
                <td><?php echo $e(kontingent_kr((int)$b['beloeb'])); ?></td>
                <td>
                  <span class="maerke <?php echo $e($b['status']); ?>"><?php echo $e($statusTekst[$b['status']] ?? $b['status']); ?></span>
                  <span class="smaat"><?php echo ($b['metode'] ?? 'kort') === 'bank' ? 'via bank' : 'med kort'; ?></span>
                  <?php if ((int)$b['test'] === 1): ?><span class="maerke test">test</span><?php endif; ?>
                </td>
                <td><?php echo $e(date('d-m-Y', strtotime((string)($b['afgjort_at'] ?? $b['created_at'])))); ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>

    <div class="panel">
      <h2>Spørgsmål og svar</h2>
      <p><b>Hvorfor ét kort pr. husstand?</b> Kontingentet betales pr. ejendom
        (vedtægternes § 2). Er I flere ejere, tilmelder én af jer kortet.</p>
      <p><b>Hvad hvis kontingentet ændrer sig?</b> Generalforsamlingen fastsætter
        kontingentet. Det nye beløb står her på siden, før det trækkes.</p>
      <p><b>Hvad hvis jeg sælger huset?</b> Afmeld kortet her, og giv bestyrelsen
        besked om køberen (§ 3). Tilmelder den nye ejer sit kort, afløser det dit.</p>
      <p><b>Er mit kort sikkert?</b> Kortet skrives hos QuickPay, der er
        godkendt til at håndtere kortbetalinger. Foreningen ser kun korttype og
        de sidste fire cifre.</p>
    </div>

    <div class="panel" id="betingelser">
      <h2>Betingelser for kortbetaling</h2>
      <?php echo betingelser_html($beloeb, $datoer); ?>
      <p class="smaat" style="margin-top:10px;">Betingelserne kan også læses uden login på
        <a href="handelsbetingelser.php">handelsbetingelser.php</a>.</p>
    </div>
  </div>

  <footer>&copy; <?php echo date('Y'); ?> Grundejerforeningen Hesselbjerg Nord ·
    <a href="handelsbetingelser.php">Betingelser for kortbetaling</a></footer>
<script>
  document.addEventListener('submit', function (e) {
    var spoerg = e.target.getAttribute('data-bekraeft');
    if (spoerg && !confirm(spoerg)) { e.preventDefault(); }
  });
  // Skift kort: fold boksen med betingelserne ud og ind.
  document.addEventListener('click', function (e) {
    var knap = e.target.closest('[data-vis]');
    if (!knap) { return; }
    var boks = document.getElementById(knap.getAttribute('data-vis'));
    boks.hidden = !boks.hidden;
    document.querySelectorAll('[aria-controls="' + boks.id + '"]').forEach(function (k) {
      k.setAttribute('aria-expanded', boks.hidden ? 'false' : 'true');
    });
    if (!boks.hidden) { boks.scrollIntoView({ block: 'nearest', behavior: 'smooth' }); }
  });
</script>
</body>
</html>
