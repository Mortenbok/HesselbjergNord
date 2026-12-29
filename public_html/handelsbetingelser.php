<?php
/**
 * Betingelser for kortbetaling — offentlig side uden login.
 *
 * Indløseren (Clearhaus) og QuickPay gennemgår hjemmesiden, før kortbetaling
 * godkendes, og skal kunne se pris, betingelser, kortmærker og foreningens
 * identitet (navn, CVR, adresse, mail, telefon) uden at logge ind.
 * Medlemmerne tilmelder selve kortet på kontingent.php (bag login), hvor
 * den samme tekst står.
 *
 * Teksten står i includes/betingelser.php, foreningens oplysninger i
 * includes/forening.php. Beløb og trækdato kommer fra databasen (sat på
 * admin.php).
 */

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/betingelser.php';

$user = auth_user();
$loggedIn = $user !== null;
$e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
$beloeb = kontingent_beloeb($pdo);
$traekdatoer = kontingent_traekdatoer_tekst($pdo);
?>
<!DOCTYPE html>
<html lang="da">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="description" content="Betingelser for automatisk kortbetaling af kontingent til Grundejerforeningen Hesselbjerg Nord: pris, trækdato, afmelding, kvittering og kontaktoplysninger.">
<title>Betingelser for kortbetaling — Grundejerforeningen Hesselbjerg Nord</title>
<link rel="icon" type="image/jpeg" href="favicon.jpg">
<link rel="icon" type="image/png" sizes="48x48" href="favicon-48.png">
<link rel="apple-touch-icon" href="apple-touch-icon.png">
<link rel="canonical" href="https://hesselbjergnord.dk/handelsbetingelser.php">
<!-- Forhåndsvisning, når linket deles (Facebook, Messenger, SMS) -->
<meta property="og:type" content="website">
<meta property="og:locale" content="da_DK">
<meta property="og:site_name" content="Grundejerforeningen Hesselbjerg Nord">
<meta property="og:title" content="Betingelser for kortbetaling — Grundejerforeningen Hesselbjerg Nord">
<meta property="og:description" content="Betingelser for automatisk kortbetaling af kontingent til Grundejerforeningen Hesselbjerg Nord: pris, trækdato, afmelding, kvittering og kontaktoplysninger.">
<meta property="og:url" content="https://hesselbjergnord.dk/handelsbetingelser.php">
<meta property="og:image" content="https://hesselbjergnord.dk/og-billede.jpg">
<meta property="og:image:width" content="1200">
<meta property="og:image:height" content="630">
<meta name="twitter:card" content="summary_large_image">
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
  nav a:hover, .login-btn:hover { background: rgba(255,255,255,0.18); }
  .nav-account { display: flex; align-items: center; gap: 10px; margin-right: 10px; white-space: nowrap; }
  .nav-user { font-size: 0.9rem; color: rgba(255,255,255,0.85); }
  .login-btn { background: rgba(255,255,255,0.08); border: 1px solid rgba(255,255,255,0.4); }

  .container { position: relative; z-index: 1; max-width: 820px; margin: 0 auto; padding: 24px 16px 70px; }
  .panel {
    background: rgba(10, 20, 25, 0.6); border: 1px solid rgba(255,255,255,0.18);
    border-radius: 18px; padding: 24px clamp(18px, 4vw, 30px); margin-bottom: 18px; backdrop-filter: blur(4px);
  }
  h1 { font-size: clamp(1.7rem, 5vw, 2.3rem); margin-bottom: 10px; }
  h2 { font-size: 1.25rem; margin-bottom: 12px; }
  p, li, dd, dt { line-height: 1.6; font-weight: 300; color: rgba(255,255,255,0.92); }
  p + p { margin-top: 10px; }
  a { color: #cfe9ff; }
  .smaat { font-size: 0.85rem; color: rgba(255,255,255,0.65); }
  footer { position: relative; z-index: 1; text-align: center; padding: 10px 10px 30px; font-size: 0.85rem; color: rgba(255,255,255,0.8); }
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
      <?php if ($loggedIn): ?>
        <a href="kontingent.php">Kontingent</a>
      <?php endif; ?>
    </div>
    <div class="nav-account">
      <?php if ($loggedIn): ?>
        <span class="nav-user">Logget ind som <?php echo $e((string)$user['display_name']); ?></span>
        <a href="logout.php" class="login-btn">Log ud</a>
      <?php else: ?>
        <a href="index.html" class="login-btn">Login</a>
      <?php endif; ?>
    </div>
  </nav>

  <div class="container">
    <div class="panel">
      <h1>Betingelser for kortbetaling</h1>
      <p>Medlemmerne af <?php echo $e(FORENING_NAVN); ?> kan betale det årlige
        kontingent automatisk med betalingskort. Kortet tilmeldes i medlemsområdet
        (<a href="kontingent.php">kontingent.php</a>, kræver login), og kontingentet
        trækkes derefter to gange om året (halvårligt).</p>
      <?php echo betingelser_kortlogoer(); ?>
    </div>

    <div class="panel">
      <?php echo betingelser_html($beloeb, $traekdatoer); ?>
    </div>
  </div>

  <footer>&copy; <?php echo date('Y'); ?> <?php echo $e(FORENING_NAVN); ?>
    <?php echo FORENING_CVR !== '' ? ' · CVR ' . $e(FORENING_CVR) : ''; ?></footer>
</body>
</html>
