<?php
/**
 * Telefonbreve — printbare breve med en personlig QR-kode til hver ejer,
 * der mangler et telefonnummer i kartoteket. Medejere får ikke brev.
 *
 * QR-koden fører til telefon.php med personens egen kode, så de kun kan
 * rette deres eget nummer. Koden laves første gang, brevet vises, og
 * genbruges, til den er brugt eller næsten udløbet — se beboer_tlf_kode().
 *
 * QR-koderne tegnes i browseren med js/qrcode.js (qrcode-generator, MIT),
 * så linkene ikke sendes til en fremmed tjeneste.
 *
 * INDEHOLDER PERSONOPLYSNINGER. Kun for bestyrelsen, noindex.
 *
 *   telefon-breve.php        alle ejere, der mangler et nummer
 *   telefon-breve.php?id=12  kun én person
 */

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/beboer.php';
require_once __DIR__ . '/includes/forening.php';

auth_require('index.html');

if (!beboer_can_manage(auth_user())) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Kun bestyrelsen har adgang til denne side.');
}

$e = 'beboer_e';
$id = (int)($_GET['id'] ?? 0);
$personer = beboer_uden_telefon($pdo);

if ($id > 0) {
    $personer = array_values(array_filter($personer, static fn($p) => (int)$p['id'] === $id));
}

// Brevet er på papir og skal virke i et halvt år: altid https og det rigtige domæne.
$base = 'https://hesselbjergnord.dk';
$breve = [];

foreach ($personer as $p) {
    $kode = beboer_tlf_kode($pdo, $p);
    $udloeb = $pdo->prepare('SELECT tlf_kode_udloeb FROM beboerkartotek WHERE id = :id');
    $udloeb->execute([':id' => (int)$p['id']]);

    // Brevet sendes til hjemmeadressen, hvis den kendes — ellers sommerhuset.
    // Nogle hjemmeadresser står med postnummer og by i samme felt — så deles
    // de op i linjer i stedet for at gentage byen. Danmark skrives ikke.
    $hjem = trim((string)$p['hjemmeadresse']);
    $postby = trim($p['postnr'] . ' ' . $p['by']);
    $land = trim((string)$p['land']);
    $adresse = ($p['postnr'] !== '' && str_contains($hjem, (string)$p['postnr']))
        ? array_map('trim', explode(',', $hjem))
        : [$hjem, $postby];

    if (!in_array(mb_strtolower($land), ['', 'danmark', 'dk', 'denmark'], true)) {
        $adresse[] = $land;
    }

    if ($hjem === '') {
        $adresse = [(string)$p['sommerhusadresse']];
    }

    $breve[] = [
        'id' => (int)$p['id'],
        'navn' => (string)$p['kontaktperson'],
        'adresse' => array_values(array_filter($adresse, 'strlen')),
        'sommerhus' => (string)$p['sommerhusadresse'],
        'link' => $base . '/telefon.php?k=' . $kode,
        'udloeb' => date('d-m-Y', strtotime((string)$udloeb->fetchColumn())),
    ];
}
?>
<!DOCTYPE html>
<html lang="da">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<meta name="referrer" content="no-referrer">
<title>Telefonbreve — Grundejerforeningen Hesselbjerg Nord</title>
<link rel="icon" type="image/jpeg" href="favicon.jpg">
<style>
  * { margin: 0; padding: 0; box-sizing: border-box; }
  body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background: #e9ecef; color: #1d2327; }
  .styr {
    position: sticky; top: 0; z-index: 2; display: flex; gap: 14px; align-items: center; flex-wrap: wrap;
    padding: 14px 24px; background: #2b3035; color: #fff;
  }
  .styr a { color: #cfe9ff; }
  .styr button {
    background: #3a7bc8; color: #fff; border: 0; border-radius: 8px; padding: 9px 18px;
    font: inherit; cursor: pointer;
  }
  .styr .smaat { font-size: 0.88rem; color: rgba(255,255,255,0.75); }
  .brev {
    width: 210mm; min-height: 297mm; margin: 24px auto; padding: 22mm 22mm 18mm;
    background: #fff; box-shadow: 0 4px 18px rgba(0,0,0,0.15);
    display: flex; flex-direction: column; font-size: 11.5pt; line-height: 1.5;
  }
  .hoved { display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 18mm; }
  .afsender { font-size: 9.5pt; color: #555; text-align: right; }
  .afsender b { display: block; font-size: 11pt; color: #1d2327; }
  /* Modtageren står, hvor ruden i en C5/C65-kuvert sidder. */
  .modtager { min-height: 30mm; font-size: 11pt; }
  .dato { text-align: right; margin-bottom: 10mm; color: #555; }
  h1 { font-size: 17pt; margin-bottom: 6mm; }
  p { margin-bottom: 4mm; }
  .qr-felt {
    display: flex; gap: 10mm; align-items: center; margin: 6mm 0 8mm; padding: 7mm;
    border: 1.5px solid #c9d3dc; border-radius: 4mm;
  }
  .qr { width: 45mm; height: 45mm; flex: 0 0 45mm; }
  .qr svg, .qr img { width: 100%; height: 100%; display: block; }
  .qr-tekst b { display: block; font-size: 13pt; margin-bottom: 2mm; }
  .link { font-family: Consolas, 'Courier New', monospace; font-size: 10pt; word-break: break-all; color: #333; }
  .bund { margin-top: auto; font-size: 9pt; color: #666; border-top: 1px solid #ddd; padding-top: 4mm; }
  .tom { max-width: 600px; margin: 60px auto; background: #fff; padding: 30px; border-radius: 12px; }
  @page { size: A4; margin: 0; }
  @media print {
    body { background: #fff; }
    .styr { display: none; }
    .brev { margin: 0; box-shadow: none; page-break-after: always; break-after: page; }
    .brev:last-child { page-break-after: auto; break-after: auto; }
  }
</style>
</head>
<body>
  <div class="styr">
    <a href="admin.php?vis=oplysninger">← Admin</a>
    <?php if ($breve !== []): ?>
      <button type="button" onclick="window.print()">Print <?php echo count($breve); ?> brev<?php echo count($breve) === 1 ? '' : 'e'; ?></button>
      <span class="smaat">Ét brev pr. ejer uden telefonnummer (medejere er ikke med). Linket virker én gang og udløber efter
        <?php echo BEBOER_TLF_DAGE; ?> dage. Når nummeret er skrevet ind, forsvinder ejeren fra listen.</span>
    <?php endif; ?>
  </div>

  <?php if ($breve === []): ?>
    <div class="tom">
      <h1>Ingen ejere mangler et telefonnummer</h1>
      <p>Alle ejere i kartoteket har et telefonnummer. Der er ingen breve at printe.</p>
    </div>
  <?php endif; ?>

  <?php foreach ($breve as $b): ?>
    <section class="brev">
      <div class="hoved">
        <div class="modtager">
          <?php echo $e($b['navn']); ?><br>
          <?php foreach ($b['adresse'] as $linje): ?><?php echo $e($linje); ?><br><?php endforeach; ?>
        </div>
        <div class="afsender">
          <b>Grundejerforeningen Hesselbjerg Nord</b>
          bestyrelsen@hesselbjergnord.dk<br>
          hesselbjergnord.dk
        </div>
      </div>

      <div class="dato"><?php echo $e(date('d-m-Y')); ?></div>

      <h1>Vi mangler dit telefonnummer</h1>
      <p>Kære <?php echo $e($b['navn']); ?></p>
      <p>I foreningens medlemsliste mangler vi et telefonnummer på dig som ejer af
        <b><?php echo $e($b['sommerhus']); ?></b>. Med dit nummer kan bestyrelsen sende dig en sms,
        når der er nyt — fx om veje, generalforsamling eller kontingent.</p>

      <div class="qr-felt">
        <div class="qr" data-qr="<?php echo $e($b['link']); ?>"></div>
        <div class="qr-tekst">
          <b>Scan koden med kameraet på din telefon</b>
          Så kommer du direkte til en side, hvor du skriver dit nummer. Det tager under et minut.
          <p style="margin-top:3mm; margin-bottom:0;">Du kan også skrive adressen i en browser:</p>
          <span class="link"><?php echo $e($b['link']); ?></span>
        </div>
      </div>

      <p>Linket er personligt og kan kun bruges til at give os dit eget nummer. Det virker til
        <?php echo $e($b['udloeb']); ?>. Nummeret bruges kun af bestyrelsen og vises ikke på hjemmesiden.</p>
      <p>Har du spørgsmål, så skriv til bestyrelsen@hesselbjergnord.dk.</p>
      <p style="margin-top:6mm;">Med venlig hilsen<br>Bestyrelsen</p>

      <div class="bund">Grundejerforeningen Hesselbjerg Nord · CVR <?php echo $e(FORENING_CVR); ?> · hesselbjergnord.dk</div>
    </section>
  <?php endforeach; ?>

  <script src="js/qrcode.js"></script>
  <script>
    // Tegner hver QR-kode som SVG. Fejlrettelse M tåler lidt snavs på papiret.
    document.querySelectorAll('[data-qr]').forEach(function (el) {
      var qr = qrcode(0, 'M');
      qr.addData(el.getAttribute('data-qr'));
      qr.make();
      el.innerHTML = qr.createSvgTag({ cellSize: 4, margin: 0, scalable: true });
    });
  </script>
</body>
</html>
