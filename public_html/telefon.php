<?php
/**
 * Telefonnummer — siden, QR-koden på det printede brev fører hen til.
 *
 * Bestyrelsen printer breve på telefon-breve.php til dem, der mangler et
 * telefonnummer i kartoteket. Hvert brev har en personlig kode i linket.
 * Her skriver personen sit nummer (og sin mail, hvis den også mangler).
 *
 * Siden er offentlig, men viser kun noget, hvis koden er gyldig. Koden
 * virker én gang: når nummeret er gemt, slettes den. Uden kode afsløres
 * hverken navne eller adresser.
 */

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/beboer.php';

auth_start_session();

$e = 'beboer_e';
$kode = (string)($_GET['k'] ?? $_POST['k'] ?? '');
$beboer = beboer_find_tlf_kode($pdo, $kode);
$manglerMail = $beboer !== null && beboer_mail((string)$beboer['mail']) === '' && beboer_mail((string)$beboer['mail2']) === '';

$fejl = '';
$done = false;
$form = ['telefon' => '', 'mail' => ''];

if ($beboer !== null && $_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach ($form as $k => $_) {
        $form[$k] = trim((string)($_POST[$k] ?? ''));
    }

    $cifre = preg_replace('/[\s\-]+/', '', $form['telefon']) ?? '';

    if (!auth_csrf_valid($_POST['csrf_token'] ?? null)) {
        $fejl = 'Siden var udløbet. Prøv at sende igen.';
    } elseif (!preg_match('/^\+?\d{8,15}$/', $cifre)) {
        $fejl = 'Telefonnummeret ser ikke rigtigt ud. Skriv 8 cifre, eller +landekode og nummer.';
    } elseif ($manglerMail && $form['mail'] !== '' && !filter_var($form['mail'], FILTER_VALIDATE_EMAIL)) {
        $fejl = 'Mailadressen ser ikke rigtig ud.';
    } else {
        // Koden slettes i samme omgang, så linket kun virker én gang.
        $pdo->prepare(
            "UPDATE beboerkartotek
                SET telefon = :tlf,
                    mail = IF(:mail <> '' AND mail = '', :mail2, mail),
                    tlf_kode = NULL, tlf_kode_udloeb = NULL
              WHERE id = :id AND tlf_kode = :kode"
        )->execute([
            ':tlf' => mb_substr($form['telefon'], 0, 32),
            ':mail' => $manglerMail ? mb_strtolower($form['mail']) : '',
            ':mail2' => $manglerMail ? mb_strtolower($form['mail']) : '',
            ':id' => (int)$beboer['id'],
            ':kode' => (string)$beboer['tlf_kode'],
        ]);
        $done = true;
    }
}

$csrf = auth_csrf_token();
?>
<!DOCTYPE html>
<html lang="da">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<meta name="referrer" content="no-referrer">
<title>Dit telefonnummer — Grundejerforeningen Hesselbjerg Nord</title>
<link rel="icon" type="image/jpeg" href="favicon.jpg">
<style>
  * { margin: 0; padding: 0; box-sizing: border-box; }
  html, body { min-height: 100%; font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; }
  body {
    background: url('beach-bg.jpg') no-repeat center center fixed;
    background-size: cover; color: #fff; position: relative;
    display: flex; align-items: center; justify-content: center;
    padding: 24px 16px 60px;
  }
  body::before { content: ""; position: fixed; inset: 0; background: rgba(0,0,0,0.55); }
  .panel {
    position: relative; z-index: 1; width: min(96vw, 520px);
    background: rgba(10, 20, 25, 0.78); border: 1px solid rgba(255,255,255,0.2);
    border-radius: 18px; padding: 28px; backdrop-filter: blur(4px);
    box-shadow: 0 20px 50px rgba(0,0,0,0.35);
  }
  .brand {
    font-size: 0.8rem; letter-spacing: 3px; text-transform: uppercase;
    color: rgba(255,255,255,0.6); margin-bottom: 6px;
  }
  h1 { font-size: 1.7rem; margin-bottom: 12px; }
  p.intro { font-weight: 300; line-height: 1.55; color: rgba(255,255,255,0.88); margin-bottom: 20px; }
  .adresse {
    display: block; padding: 12px 16px; margin-bottom: 22px; border-radius: 12px;
    background: rgba(150, 210, 255, 0.16); border: 1px solid rgba(150, 210, 255, 0.45);
    font-size: 1.1rem; font-weight: 600;
  }
  .adresse small {
    display: block; font-size: 0.75rem; font-weight: 400; letter-spacing: 1px;
    text-transform: uppercase; color: rgba(255,255,255,0.6); margin-bottom: 2px;
  }
  label { display: block; margin-bottom: 6px; font-size: 0.88rem; color: rgba(255,255,255,0.8); }
  input {
    width: 100%; margin-bottom: 16px; padding: 12px 14px; border-radius: 10px;
    border: 1px solid rgba(255,255,255,0.24); background: rgba(255,255,255,0.08);
    color: #fff; font: inherit; font-size: 16px;
  }
  input:focus-visible { outline: 2px solid rgba(255,255,255,0.7); outline-offset: 1px; }
  .to { display: flex; gap: 12px; }
  .to .lille { flex: 0 0 120px; }
  .to .stor { flex: 1; min-width: 0; }
  button {
    width: 100%; background: rgba(70, 150, 225, 0.55); color: #fff;
    border: 1px solid rgba(150, 200, 255, 0.7); border-radius: 10px;
    padding: 13px 18px; font: inherit; font-size: 1.02rem; cursor: pointer;
  }
  button:hover { background: rgba(80, 165, 240, 0.7); }
  .besked { padding: 12px 14px; border-radius: 10px; margin-bottom: 18px; font-size: 0.93rem; line-height: 1.5; }
  .besked.fejl { background: rgba(180,40,40,0.35); color: #ffdede; }
  .besked.ok { background: rgba(40,140,70,0.32); color: #dcffe4; }
  .hjaelp { margin-top: 18px; font-size: 0.86rem; line-height: 1.5; color: rgba(255,255,255,0.6); }
  .hjaelp a { color: #cfe9ff; }
  .knap-link {
    display: block; text-align: center; margin-top: 16px; padding: 13px 18px;
    border-radius: 10px; background: rgba(255,255,255,0.12);
    border: 1px solid rgba(255,255,255,0.4); color: #fff; text-decoration: none;
  }
  .valgfri { color: rgba(255,255,255,0.5); font-weight: 400; }
</style>
</head>
<body>
  <div class="panel">
    <p class="brand">Grundejerforeningen Hesselbjerg Nord</p>

    <?php if ($done): ?>
      <h1>Tak!</h1>
      <div class="besked ok">Dit telefonnummer er gemt.</div>
      <p class="intro">Nu kan bestyrelsen nå dig med en sms, når der er nyt i
        foreningen. Skal nummeret rettes senere, så skriv til bestyrelsen.</p>
      <a class="knap-link" href="index.html">Til forsiden</a>

    <?php elseif ($beboer === null): ?>
      <h1>Linket virker ikke</h1>
      <p class="intro">Koden er enten forkert, udløbet eller allerede brugt.
        Har du allerede skrevet dit nummer, er det gemt — så behøver du ikke
        gøre mere.</p>
      <p class="hjaelp">Ellers skriv til
        <a href="mailto:bestyrelsen@hesselbjergnord.dk">bestyrelsen@hesselbjergnord.dk</a>.</p>

    <?php else: ?>
      <h1>Hej <?php echo $e($beboer['kontaktperson']); ?></h1>
      <p class="intro">Vi mangler dit telefonnummer i foreningens medlemsliste.
        Skriv det her, så kan bestyrelsen sende dig en sms, når der er nyt.</p>

      <span class="adresse">
        <small>Dit sommerhus</small>
        <?php echo $e($beboer['sommerhusadresse']); ?>
      </span>

      <?php if ($fejl !== ''): ?>
        <div class="besked fejl"><?php echo $e($fejl); ?></div>
      <?php endif; ?>

      <form method="post">
        <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
        <input type="hidden" name="k" value="<?php echo $e($kode); ?>">

        <label for="tlf">Telefonnummer (mobil)</label>
        <input id="tlf" name="telefon" type="tel" required maxlength="32" autofocus
               autocomplete="tel" placeholder="fx 20 30 40 50"
               value="<?php echo $e($form['telefon']); ?>">

        <?php if ($manglerMail): ?>
          <label for="mail">Mail <span class="valgfri">— vi mangler også den</span></label>
          <input id="mail" name="mail" type="email" maxlength="255"
                 autocomplete="email" value="<?php echo $e($form['mail']); ?>">
        <?php endif; ?>

        <button type="submit">Gem</button>
      </form>

      <p class="hjaelp">Nummeret bruges kun af bestyrelsen til at drive
        foreningen. Det vises ikke andre steder på hjemmesiden.</p>
    <?php endif; ?>
  </div>
</body>
</html>
