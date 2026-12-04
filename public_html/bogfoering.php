<?php
/**
 * Regnskab — foreningens kassebog. Kun for bestyrelsen; kun bogholdere
 * (typisk kassereren) kan bogføre. Logikken står i includes/regnskab.php.
 *
 *   ?vis=poster        posteringer i et år (+ ny postering)        [standard]
 *   ?vis=bank          bankudtræk: indlæs CSV og kontér linjerne
 *   ?vis=aarsregnskab  resultatopgørelse og status til generalforsamlingen
 *   ?vis=budget        budget og forbrug pr. konto
 *   ?vis=indstillinger kontoplan, beholdninger, bogholdere, lukning af år, log
 *   ?post=ID           én postering: bilag, ret, annullér
 *   ?eksport=csv&aar=  årets posteringer som CSV
 */

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/regnskab.php';
require_once __DIR__ . '/includes/forening.php';

auth_require('index.html');

$user = auth_user();

if (!regnskab_kan_se($user)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Regnskabet er kun for bestyrelsen.');
}

$e = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$hvem = (string)$user['display_name'];
$kanRette = regnskab_kan_rette($pdo, $user);

// Startåret låses første gang, regnskabet åbnes — ellers ville det flytte sig hvert år.
if (regnskab_indstilling($pdo, 'regnskab_startaar') === '') {
    regnskab_gem_indstilling($pdo, 'regnskab_startaar', date('Y'), $hvem);
}

$visninger = ['poster' => 'Poster', 'bank' => 'Banklinjer', 'aarsregnskab' => 'Årsregnskab',
              'budget' => 'Budget', 'indstillinger' => 'Indstillinger'];
$vis = (string)($_GET['vis'] ?? $_POST['vis'] ?? 'poster');
$vis = isset($visninger[$vis]) ? $vis : 'poster';
$alleAar = regnskab_aar($pdo);
$aar = (int)($_GET['aar'] ?? $_POST['aar'] ?? date('Y'));
$aar = in_array($aar, $alleAar, true) || $aar === (int)date('Y') + 1 ? $aar : (int)date('Y');

/** Tilbage til en visning med en besked (POST → redirect → GET). */
$tilbage = static function (string $besked, string $fejl = '', array $params = []) use ($vis, $aar): void {
    $_SESSION['regnskab_besked'] = ['ok' => $besked, 'fejl' => $fejl];
    $q = array_merge(['vis' => $vis, 'aar' => $aar], $params);
    header('Location: bogfoering.php?' . http_build_query($q), true, 303);
    exit;
};

/** "1.234,56" fra en formular → øre (positivt), eller null. */
$beloebFelt = static function (string $navn): ?int {
    $b = regnskab_parse_beloeb((string)($_POST[$navn] ?? ''));

    return $b === null ? null : abs($b);
};

// ---------------------------------------------------------------------------
// CSV-udtræk
// ---------------------------------------------------------------------------

if (($_GET['eksport'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="regnskab-' . $aar . '.csv"');
    header('Cache-Control: no-store');
    echo regnskab_csv($pdo, $aar);
    exit;
}

// ---------------------------------------------------------------------------
// Handlinger
// ---------------------------------------------------------------------------

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $h = (string)($_POST['handling'] ?? '');

    if (!auth_csrf_valid($_POST['csrf_token'] ?? null)) {
        $tilbage('', 'Siden var udløbet. Prøv igen.');
    }

    // Den første bogholder: findes der ingen, må et bestyrelsesmedlem tage rollen.
    if ($h === 'bliv-bogholder') {
        if (!regnskab_ingen_bogholder($pdo)) {
            $tilbage('', 'Der er allerede en bogholder. Bed vedkommende give dig adgang under Indstillinger.');
        }

        $pdo->prepare("UPDATE users SET bogholder = 1 WHERE id = :id AND role = 'bestyrelse'")->execute([':id' => $user['id']]);
        regnskab_log($pdo, null, $hvem, 'bogholder', ['tilfoejet' => $hvem, 'som' => 'første bogholder']);
        $tilbage('Du er nu bogholder og kan bogføre.');
    }

    if (!$kanRette) {
        $tilbage('', 'Kun bogholderen kan bogføre og rette. Du kan se det hele.');
    }

    switch ($h) {
        case 'ny-post':
            $beloeb = $beloebFelt('beloeb');
            $beholdning = (int)($_POST['beholdning_id'] ?? 0);
            $tolket = regnskab_tolk_kontovalg($pdo, (string)($_POST['konto'] ?? ''), $beholdning);

            if ($beloeb === null || $beloeb === 0) {
                $tilbage('', 'Skriv beløbet, fx 1.250,00.');
            }

            if ($tolket === null || !isset(regnskab_beholdninger($pdo, true)[$beholdning])) {
                $tilbage('', 'Vælg en konto og en beholdning.');
            }

            $svar = regnskab_bogfoer($pdo, [
                'dato' => (string)($_POST['dato'] ?? ''),
                'tekst' => (string)($_POST['tekst'] ?? ''),
                'beloeb' => ($_POST['retning'] ?? '') === 'ind' ? $beloeb : -$beloeb,
                'konto_id' => (int)$tolket['konto']['id'],
                'beholdning_id' => $beholdning,
                'modbeholdning' => $tolket['modbeholdning'],
                'kilde' => 'manuel',
            ], $hvem);

            if (!$svar['ok']) {
                $tilbage('', $svar['fejl']);
            }

            $bilagFejl = [];

            foreach (regnskab_filer('bilag') as $fil) {
                if (($f = regnskab_gem_bilag($pdo, $svar['id'], $fil, $hvem)) !== '') {
                    $bilagFejl[] = $fil['name'] . ': ' . $f;
                }
            }

            $p = regnskab_post($pdo, $svar['id']);
            $tilbage('Bogført som bilag ' . $p['aar'] . '-' . $p['bilag_nr'] . '.', implode(' ', $bilagFejl),
                ['aar' => (int)$p['aar']]);

        case 'ret-post':
            $id = (int)($_POST['post_id'] ?? 0);
            $post = regnskab_post($pdo, $id);
            $ny = ['tekst' => (string)($_POST['tekst'] ?? ''), 'konto_id' => (int)substr((string)($_POST['konto'] ?? ''), 2)];

            if ($post && $post['kilde'] === 'manuel') {
                $b = $beloebFelt('beloeb');
                $ny += ['dato' => (string)($_POST['dato'] ?? ''), 'beholdning_id' => (int)($_POST['beholdning_id'] ?? 0),
                        'beloeb' => $b === null ? 0 : (($_POST['retning'] ?? '') === 'ind' ? $b : -$b)];
            }

            $fejl = regnskab_ret($pdo, $id, $ny, $hvem);
            $tilbage($fejl === '' ? 'Posteringen er rettet.' : '', $fejl, ['post' => $id]);

        case 'annuller':
            $id = (int)($_POST['post_id'] ?? 0);
            $fejl = regnskab_annuller($pdo, $id, $hvem);
            $tilbage($fejl === '' ? 'Posteringen er annulleret. Den står stadig, men tæller ikke.' : '', $fejl, ['post' => $id]);

        case 'bilag-op':
            $id = (int)($_POST['post_id'] ?? 0);
            $fejl = [];
            $antal = 0;

            foreach (regnskab_filer('bilag') as $fil) {
                ($f = regnskab_gem_bilag($pdo, $id, $fil, $hvem)) === '' ? $antal++ : $fejl[] = $fil['name'] . ': ' . $f;
            }

            $tilbage($antal > 0 ? $antal . ' bilag lagt på.' : '', $fejl ? implode(' ', $fejl) : ($antal ? '' : 'Vælg en fil.'), ['post' => $id]);

        case 'bilag-fjern':
            $fejl = regnskab_fjern_bilag($pdo, (int)($_POST['bilag_id'] ?? 0), $hvem);
            $tilbage($fejl === '' ? 'Bilaget er fjernet.' : '', $fejl, ['post' => (int)($_POST['post_id'] ?? 0)]);

        case 'bank-upload':
            $fil = $_FILES['csv'] ?? null;

            if (!$fil || $fil['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($fil['tmp_name'])) {
                $tilbage('', 'Vælg bankens CSV-fil.');
            }

            $laest = regnskab_laes_csv((string)file_get_contents($fil['tmp_name']));

            if ($laest['fejl'] !== '') {
                $tilbage('', $laest['fejl']);
            }

            // Rækkerne venter i sessionen, til kolonnerne er bekræftet. Filen gemmes ikke.
            $_SESSION['regnskab_csv'] = [
                'raekker' => $laest['raekker'],
                'navn' => mb_substr(basename((string)$fil['name']), 0, 100),
                'beholdning_id' => (int)($_POST['beholdning_id'] ?? 0),
            ];
            $tilbage('');

        case 'bank-importer':
            $csv = $_SESSION['regnskab_csv'] ?? null;

            if (!$csv) {
                $tilbage('', 'Indlæs filen igen.');
            }

            $kol = [];

            foreach (['dato', 'tekst', 'tekst2', 'beloeb', 'saldo'] as $f) {
                $v = (string)($_POST['kol_' . $f] ?? '');
                $kol[$f] = $v === '' ? null : (int)$v;
            }

            if ($kol['dato'] === null || $kol['beloeb'] === null || $kol['tekst'] === null) {
                $tilbage('', 'Vælg mindst kolonnerne for dato, tekst og beløb.');
            }

            $beholdning = (int)$csv['beholdning_id'];

            if (!isset(regnskab_beholdninger($pdo, true)[$beholdning])) {
                $beholdning = (int)(regnskab_beholdning_rolle($pdo, 'bank')['id'] ?? 0);
            }

            $svar = regnskab_importer_bank($pdo, $csv['raekker'], $kol, !empty($_POST['overskrift']), $beholdning, $hvem);
            regnskab_gem_indstilling($pdo, 'regnskab_csv_kolonner', json_encode($kol), $hvem);
            unset($_SESSION['regnskab_csv']);

            $fejl = '';

            if ($svar['fejl']) {
                $fejl = count($svar['fejl']) . ' linje(r) blev ikke læst: '
                    . implode(' · ', array_map(static fn($n, $t) => 'linje ' . $n . ': ' . $t,
                        array_keys(array_slice($svar['fejl'], 0, 3, true)), array_slice($svar['fejl'], 0, 3, true)));
            }

            $tilbage($svar['nye'] . ' nye banklinjer' . ($svar['kendte'] ? ', ' . $svar['kendte'] . ' var indlæst før' : '') . '.', $fejl);

        case 'bank-fortryd':
            unset($_SESSION['regnskab_csv']);
            $tilbage('Indlæsningen er afbrudt. Intet er gemt.');

        case 'bank-behandl':
            $bogfoert = $sprunget = 0;
            $fejl = [];

            foreach ((array)($_POST['linje'] ?? []) as $id => $valgt) {
                $handling = (string)($valgt['handling'] ?? '');

                if (!in_array($handling, ['bogfoer', 'spring'], true)) {
                    continue;
                }

                $f = regnskab_behandl_bank($pdo, (int)$id, $handling, (string)($valgt['konto'] ?? ''),
                    (string)($valgt['tekst'] ?? ''), $hvem);

                if ($f !== '') {
                    $fejl[] = $f;
                } else {
                    $handling === 'bogfoer' ? $bogfoert++ : $sprunget++;
                }
            }

            $tilbage(($bogfoert || $sprunget) ? $bogfoert . ' bogført, ' . $sprunget . ' sprunget over.' : '',
                $fejl ? implode(' ', array_slice($fejl, 0, 5)) : ($bogfoert || $sprunget ? '' : 'Vælg Bogfør eller Spring over ud for en linje.'));

        case 'budget-gem':
            $tal = [];

            foreach ((array)($_POST['budget'] ?? []) as $k => $v) {
                $v = trim((string)$v);
                $b = $v === '' ? null : regnskab_parse_beloeb($v);

                if ($v !== '' && $b === null) {
                    $tilbage('', 'Kunne ikke læse beløbet "' . $v . '". Skriv fx 25.000 eller 25.000,00.');
                }

                $tal[(int)$k] = $b;
            }

            regnskab_gem_budget($pdo, $aar, $tal, $hvem);
            $tilbage('Budgettet for ' . $aar . ' er gemt.');

        case 'budget-kopier':
            $fra = (string)($_POST['fra'] ?? '');
            $kilde = $fra === 'faktisk'
                ? array_map(static fn($k) => $k['faktisk'], regnskab_aarsregnskab($pdo, $aar - 1)['konti'])
                : regnskab_budget($pdo, $aar - 1);
            $kilde = array_filter($kilde, static fn($v) => (int)$v !== 0);

            if ($kilde === []) {
                $tilbage('', 'Der er intet ' . ($fra === 'faktisk' ? 'regnskab' : 'budget') . ' for ' . ($aar - 1) . ' at kopiere.');
            }

            regnskab_gem_budget($pdo, $aar, $kilde, $hvem);
            $tilbage('Budgettet er udfyldt fra ' . ($fra === 'faktisk' ? 'regnskabet' : 'budgettet') . ' for ' . ($aar - 1) . '. Ret det til, og gem.');

        case 'konto-opret':
            $fejl = regnskab_opret_konto($pdo, (int)($_POST['nr'] ?? 0), (string)($_POST['navn'] ?? ''),
                (string)($_POST['type'] ?? ''), $hvem);
            $tilbage($fejl === '' ? 'Kontoen er oprettet.' : '', $fejl);

        case 'konto-ret':
            $id = (int)($_POST['konto_id'] ?? 0);
            $navn = trim((string)($_POST['navn'] ?? ''));
            $konto = regnskab_konti($pdo)[$id] ?? null;

            if ($konto === null || $navn === '') {
                $tilbage('', 'Kontoen skal have et navn.');
            }

            // Konti med en rolle bruges af programmet selv og kan ikke lukkes.
            $aktiv = $konto['rolle'] !== '' ? 1 : (int)!empty($_POST['aktiv']);
            $pdo->prepare('UPDATE regnskab_konto SET navn = :n, aktiv = :a WHERE id = :id')
                ->execute([':n' => mb_substr($navn, 0, 100), ':a' => $aktiv, ':id' => $id]);
            regnskab_log($pdo, null, $hvem, 'konto-ret', ['nr' => $konto['nr'], 'navn' => $navn, 'aktiv' => $aktiv]);
            $tilbage('Kontoen er gemt.');

        case 'beholdning-ret':
            $id = (int)($_POST['beholdning_id'] ?? 0);
            $b = regnskab_beholdninger($pdo)[$id] ?? null;
            $navn = trim((string)($_POST['navn'] ?? ''));
            $start = regnskab_parse_beloeb((string)($_POST['startsaldo'] ?? '0'));

            if ($b === null || $navn === '' || $start === null) {
                $tilbage('', 'Skriv et navn og en startsaldo (fx 48.250,75).');
            }

            if ($start !== (int)$b['startsaldo'] && regnskab_lukket_til($pdo) >= regnskab_startaar($pdo)) {
                $tilbage('', 'Startsaldoen kan ikke ændres, når første år er lukket.');
            }

            $aktiv = $b['rolle'] !== 'andet' ? 1 : (int)!empty($_POST['aktiv']);
            $pdo->prepare('UPDATE regnskab_beholdning SET navn = :n, startsaldo = :s, aktiv = :a WHERE id = :id')
                ->execute([':n' => mb_substr($navn, 0, 100), ':s' => $start, ':a' => $aktiv, ':id' => $id]);
            regnskab_log($pdo, null, $hvem, 'beholdning', ['navn' => $navn, 'startsaldo' => $start, 'aktiv' => $aktiv]);
            $tilbage('Beholdningen er gemt.');

        case 'beholdning-opret':
            $navn = trim((string)($_POST['navn'] ?? ''));

            if ($navn === '') {
                $tilbage('', 'Skriv et navn, fx "Kontantkasse".');
            }

            $pdo->prepare("INSERT INTO regnskab_beholdning (navn, rolle, sortering) VALUES (:n, 'andet', 9)")
                ->execute([':n' => mb_substr($navn, 0, 100)]);
            regnskab_log($pdo, null, $hvem, 'beholdning-opret', ['navn' => $navn]);
            $tilbage('Beholdningen er oprettet.');

        case 'startaar':
            $ny = (int)($_POST['startaar'] ?? 0);
            $foerste = (int)$pdo->query('SELECT COALESCE(MIN(aar), 9999) FROM regnskab_post')->fetchColumn();

            if ($ny < 2000 || $ny > (int)date('Y') || $ny > $foerste) {
                $tilbage('', 'Startåret skal ligge mellem 2000 og i år, og før den første postering.');
            }

            $historik = regnskab_historik_aar($pdo);

            if ($historik !== [] && $ny <= max($historik)) {
                $tilbage('', 'Regnskabet for ' . max($historik) . ' er indlæst fra det reviderede regnskab. Startåret skal ligge efter.');
            }

            regnskab_gem_indstilling($pdo, 'regnskab_startaar', (string)$ny, $hvem);
            regnskab_log($pdo, null, $hvem, 'startaar', ['aar' => $ny]);
            $tilbage('Regnskabet starter nu i ' . $ny . '.');

        case 'luk-aar':
            $luk = regnskab_lukket_til($pdo) > 0 ? regnskab_lukket_til($pdo) + 1 : regnskab_startaar($pdo);

            if ($luk >= (int)date('Y')) {
                $tilbage('', 'Et år kan først lukkes, når det er slut.');
            }

            regnskab_gem_indstilling($pdo, 'regnskab_lukket_til', (string)$luk, $hvem);
            regnskab_log($pdo, null, $hvem, 'luk-aar', ['aar' => $luk]);
            $tilbage($luk . ' er lukket. Intet med dato i ' . $luk . ' kan ændres.');

        case 'genaabn-aar':
            $lukket = regnskab_lukket_til($pdo);

            if ($lukket === 0) {
                $tilbage('', 'Intet år er lukket.');
            }

            regnskab_gem_indstilling($pdo, 'regnskab_lukket_til', (string)($lukket - 1 >= regnskab_startaar($pdo) ? $lukket - 1 : 0), $hvem);
            regnskab_log($pdo, null, $hvem, 'genaabn-aar', ['aar' => $lukket]);
            $tilbage($lukket . ' er åbnet igen. Husk at lukke det, når rettelsen er lavet.');

        case 'bogholdere':
            $valgte = array_map('intval', (array)($_POST['bogholder'] ?? []));

            if ($valgte === []) {
                $tilbage('', 'Mindst én skal være bogholder.');
            }

            $pdo->beginTransaction();

            try {
                foreach (regnskab_bestyrelse($pdo) as $b) {
                    $ny = in_array((int)$b['id'], $valgte, true) ? 1 : 0;

                    if ($ny !== (int)$b['bogholder']) {
                        $pdo->prepare('UPDATE users SET bogholder = :b WHERE id = :id')->execute([':b' => $ny, ':id' => (int)$b['id']]);
                        regnskab_log($pdo, null, $hvem, 'bogholder', [$ny ? 'tilfoejet' : 'fjernet' => $b['display_name']]);
                    }
                }

                $pdo->commit();
            } catch (Throwable $t) {
                $pdo->rollBack();
                throw $t;
            }

            $tilbage('Bogholderne er gemt.');
    }

    $tilbage('', 'Ukendt handling.');
}

/** Filerne fra et <input type="file" multiple name="bilag[]"> som en liste. */
function regnskab_filer(string $navn): array
{
    $f = $_FILES[$navn] ?? null;

    if (!$f || !is_array($f['name'])) {
        return $f && ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE ? [$f] : [];
    }

    $ud = [];

    foreach ($f['name'] as $i => $n) {
        if (($f['error'][$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $ud[] = ['name' => $n, 'type' => $f['type'][$i], 'tmp_name' => $f['tmp_name'][$i],
                     'error' => $f['error'][$i], 'size' => $f['size'][$i]];
        }
    }

    return $ud;
}

// ---------------------------------------------------------------------------
// Data til siden
// ---------------------------------------------------------------------------

auth_start_session();
$flash = $_SESSION['regnskab_besked'] ?? ['ok' => '', 'fejl' => ''];
unset($_SESSION['regnskab_besked']);

$nyeKontingent = regnskab_synk_kontingent($pdo);

if ($nyeKontingent > 0 && $flash['ok'] === '') {
    $flash['ok'] = $nyeKontingent . ' kortbetaling(er) af kontingent er bogført af sig selv.';
}

$csrf = auth_csrf_token();
$konti = regnskab_konti($pdo);
$beholdninger = regnskab_beholdninger($pdo);
$aktiveBeholdninger = regnskab_beholdninger($pdo, true);
$lukketTil = regnskab_lukket_til($pdo);
$foerStart = $aar < regnskab_startaar($pdo);   // år fra før kassebogen: kun det reviderede regnskab
$aarLukket = $aar <= $lukketTil || $foerStart;
$bankNye = regnskab_bank_nye($pdo);
$idag = date('Y-m-d');
$saldiNu = regnskab_saldi($pdo, $idag);
$bankId = (int)(regnskab_beholdning_rolle($pdo, 'bank')['id'] ?? array_key_first($aktiveBeholdninger));
$postId = (int)($_GET['post'] ?? 0);
$post = $postId > 0 ? regnskab_post($pdo, $postId) : null;

/** <option>-liste til kontovalg. $valgt = "k:ID"/"o:ID". */
$kontoOptions = static function (?int $fraBeholdning, string $valgt = '', bool $tom = true) use ($pdo, $e): string {
    $ud = $tom ? '<option value="">— vælg konto —</option>' : '';
    $gruppe = '';

    foreach (regnskab_kontovalg($pdo, $fraBeholdning) as $k) {
        $g = ['indtaegt' => 'Indtægter', 'udgift' => 'Udgifter', 'overfoersel' => 'Overførsler'][$k['type']];

        if ($g !== $gruppe) {
            $ud .= ($gruppe !== '' ? '</optgroup>' : '') . '<optgroup label="' . $e($g) . '">';
            $gruppe = $g;
        }

        $ud .= '<option value="' . $e($k['vaerdi']) . '" data-type="' . $e($k['type']) . '"'
            . ($k['vaerdi'] === $valgt ? ' selected' : '') . '>' . $e($k['tekst']) . '</option>';
    }

    return $ud . ($gruppe !== '' ? '</optgroup>' : '');
};

$kr = static fn(int $oere): string => regnskab_kr($oere);
$typeNavn = ['indtaegt' => 'Indtægt', 'udgift' => 'Udgift', 'overfoersel' => 'Overførsel'];
?>
<!DOCTYPE html>
<html lang="da">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<title>Regnskab — Hesselbjerg Nord</title>
<link rel="icon" type="image/jpeg" href="favicon.jpg">
<style>
  * { margin: 0; padding: 0; box-sizing: border-box; }
  html, body { min-height: 100%; font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; }
  body {
    background: url('beach-bg.jpg') no-repeat center center fixed;
    background-size: cover; color: #fff; position: relative;
  }
  body::before { content: ""; position: fixed; inset: 0; background: rgba(0,0,0,0.6); z-index: 0; }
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

  .container { position: relative; z-index: 1; max-width: 1280px; margin: 0 auto; padding: 24px 20px 80px; }
  .panel {
    background: rgba(10, 20, 25, 0.62); border: 1px solid rgba(255,255,255,0.18);
    border-radius: 18px; padding: 22px 24px; margin-bottom: 18px; backdrop-filter: blur(4px);
  }
  h1 { font-size: clamp(1.8rem, 4vw, 2.3rem); margin-bottom: 6px; }
  h2 { font-size: 1.2rem; margin-bottom: 12px; }
  h3 { font-size: 0.78rem; letter-spacing: 1.5px; text-transform: uppercase; color: rgba(255,255,255,0.6); margin: 18px 0 8px; }
  p, li { line-height: 1.55; font-weight: 300; color: rgba(255,255,255,0.9); }
  a { color: #cfe9ff; }
  .smaat { font-size: 0.82rem; color: rgba(255,255,255,0.62); }
  .top { display: flex; justify-content: space-between; align-items: flex-start; gap: 16px; flex-wrap: wrap; }
  .faner { display: flex; gap: 6px; flex-wrap: wrap; margin-top: 14px; }
  .faner a {
    text-decoration: none; color: #fff; padding: 8px 16px; border-radius: 10px; font-size: 0.92rem;
    background: rgba(255,255,255,0.06); border: 1px solid rgba(255,255,255,0.16);
  }
  .faner a:hover { background: rgba(255,255,255,0.14); }
  .faner a.valgt { background: rgba(70,150,225,0.45); border-color: rgba(150,200,255,0.7); }
  .faner .antal { display: inline-block; margin-left: 6px; padding: 0 7px; border-radius: 10px; font-size: 0.75rem; background: rgba(255,200,90,0.45); }
  .tal { display: flex; gap: 10px; flex-wrap: wrap; }
  .tal div { padding: 9px 14px; border-radius: 12px; background: rgba(255,255,255,0.06); border: 1px solid rgba(255,255,255,0.14); min-width: 150px; }
  .tal b { display: block; font-size: 1.15rem; font-variant-numeric: tabular-nums; }
  .tal span { font-size: 0.76rem; color: rgba(255,255,255,0.6); }

  .besked { padding: 11px 14px; border-radius: 10px; margin-bottom: 14px; font-size: 0.93rem; line-height: 1.5; }
  .besked.ok { background: rgba(40,140,70,0.32); color: #dcffe4; }
  .besked.fejl { background: rgba(180,40,40,0.38); color: #ffdede; }
  .besked.info { background: rgba(170,120,20,0.25); border: 1px solid rgba(255,200,100,0.4); }

  input[type=text], input[type=date], input[type=number], input[type=file], select, textarea {
    font: inherit; font-size: 0.92rem; color: #fff; padding: 8px 10px; border-radius: 9px;
    border: 1px solid rgba(255,255,255,0.28); background: rgba(255,255,255,0.08); width: 100%;
  }
  select option, select optgroup { color: #000; }
  input.beloeb { text-align: right; font-variant-numeric: tabular-nums; }
  label { font-size: 0.78rem; color: rgba(255,255,255,0.68); display: block; margin-bottom: 3px; }
  button, a.knap {
    font: inherit; font-size: 0.92rem; color: #fff; cursor: pointer; border-radius: 10px; padding: 9px 18px;
    background: rgba(255,255,255,0.12); border: 1px solid rgba(255,255,255,0.4); text-decoration: none; display: inline-block;
  }
  button:hover, a.knap:hover { background: rgba(255,255,255,0.2); }
  button.blaa { background: rgba(70,150,225,0.55); border-color: rgba(150,200,255,0.75); font-weight: 600; }
  button.roed { background: rgba(200,60,60,0.35); border-color: rgba(255,150,150,0.6); }
  button.lille, a.lille { padding: 4px 11px; font-size: 0.82rem; border-radius: 8px; }
  .gitter { display: grid; gap: 10px 12px; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); align-items: end; }
  .gitter .bred { grid-column: span 2; }
  .retning { display: flex; gap: 14px; padding: 8px 0; }
  .retning label { display: flex; gap: 6px; align-items: center; font-size: 0.9rem; color: #fff; margin: 0; cursor: pointer; }
  .handlinger { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; margin-top: 14px; }
  form.filter { display: flex; gap: 8px; flex-wrap: wrap; align-items: end; margin-bottom: 12px; }
  form.filter > div { min-width: 140px; }

  .tabel-rum { overflow-x: auto; }
  table { width: 100%; border-collapse: collapse; font-size: 0.88rem; }
  th, td { text-align: left; padding: 8px 8px; border-bottom: 1px solid rgba(255,255,255,0.11); vertical-align: top; }
  th { font-size: 0.72rem; letter-spacing: 1px; text-transform: uppercase; color: rgba(255,255,255,0.58); white-space: nowrap; }
  td.tal-celle, th.tal-celle { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
  td.dato, td.nr { white-space: nowrap; }
  tr.annulleret td { text-decoration: line-through; color: rgba(255,255,255,0.45); }
  tr.sum td { font-weight: 700; border-top: 2px solid rgba(255,255,255,0.35); }
  tr.delsum td { font-weight: 600; border-top: 1px solid rgba(255,255,255,0.3); }
  td.ind { color: #a8efbf; }
  td.ud { color: #ffc4c4; }
  .neg { color: #ffc4c4; }
  .maerke { display: inline-block; padding: 0 8px; border-radius: 20px; font-size: 0.72rem; border: 1px solid rgba(255,255,255,0.3); white-space: nowrap; }
  .maerke.kontingent { background: rgba(70,150,225,0.3); }
  .maerke.bank { background: rgba(160,120,255,0.28); }
  .maerke.forslag { background: rgba(80,190,120,0.25); }
  .bilag-ikon { text-decoration: none; }
  table.bank td { vertical-align: middle; }
  table.bank select, table.bank input[type=text] { padding: 6px 8px; font-size: 0.85rem; min-width: 170px; }
  .kort-boks { padding: 12px 14px; border-radius: 12px; background: rgba(255,255,255,0.05); border: 1px solid rgba(255,255,255,0.14); }
  .to-kol { display: grid; gap: 18px; grid-template-columns: repeat(auto-fit, minmax(340px, 1fr)); }
  details summary { cursor: pointer; }
  .underskrift { display: none; }
  footer { position: relative; z-index: 1; text-align: center; padding: 10px 10px 30px; font-size: 0.85rem; color: rgba(255,255,255,0.8); }

  /* Årsregnskabet skal kunne printes til generalforsamlingen. */
  @media print {
    body { background: #fff; color: #000; }
    body::before, nav, .faner, .ikke-print, footer, .besked { display: none !important; }
    .container { padding: 0; max-width: none; }
    .panel { background: none; border: none; padding: 0; backdrop-filter: none; }
    p, li, th, td, .smaat, h3 { color: #000 !important; }
    td.ind, td.ud, .neg { color: #000; }
    th, td { border-color: #999; }
    .underskrift { display: grid; grid-template-columns: 1fr 1fr; gap: 40px; margin-top: 50px; }
    .underskrift div { border-top: 1px solid #000; padding-top: 6px; font-size: 0.85rem; }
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
      <a href="admin.php">Admin</a>
      <a href="bogfoering.php" class="active">Regnskab</a>
    </div>
    <div class="nav-account">
      <span class="nav-user">Logget ind som <?php echo $e($hvem); ?></span>
      <a href="logout.php" class="login-btn">Log ud</a>
    </div>
  </nav>

  <div class="container">
    <div class="panel ikke-print">
      <div class="top">
        <div>
          <h1>Regnskab</h1>
          <p class="smaat">Foreningens kassebog · regnskabsåret er kalenderåret ·
            <?php echo $kanRette ? 'du er bogholder og kan bogføre' : 'du kan se alt; kun bogholderen kan bogføre'; ?></p>
        </div>
        <div class="tal">
          <?php foreach ($aktiveBeholdninger as $bid => $b): ?>
            <div><b><?php echo $e($kr($saldiNu[$bid] ?? 0)); ?></b><span><?php echo $e($b['navn']); ?> i dag</span></div>
          <?php endforeach; ?>
        </div>
      </div>
      <div class="faner">
        <?php foreach ($visninger as $v => $navn): ?>
          <a href="bogfoering.php?vis=<?php echo $v; ?>&amp;aar=<?php echo $aar; ?>" class="<?php echo $v === $vis && !$post ? 'valgt' : ''; ?>">
            <?php echo $e($navn); ?><?php if ($v === 'bank' && $bankNye): ?><span class="antal"><?php echo count($bankNye); ?></span><?php endif; ?>
          </a>
        <?php endforeach; ?>
      </div>
    </div>

    <?php if ($flash['ok'] !== ''): ?><div class="besked ok"><?php echo $e($flash['ok']); ?></div><?php endif; ?>
    <?php if ($flash['fejl'] !== ''): ?><div class="besked fejl"><?php echo $e($flash['fejl']); ?></div><?php endif; ?>

    <?php if (!$kanRette && regnskab_ingen_bogholder($pdo)): ?>
      <div class="panel ikke-print">
        <h2>Ingen bogholder endnu</h2>
        <p>Regnskabet har ingen bogholder. Er du kasserer, så tag rollen her — derefter
          kan du give andre adgang under Indstillinger.</p>
        <form method="post" class="handlinger">
          <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
          <button type="submit" name="handling" value="bliv-bogholder" class="blaa">Gør mig til bogholder</button>
        </form>
      </div>
    <?php endif; ?>

<?php if ($post !== null): /* ================= Én postering ================= */
    $bilag = regnskab_bilag_liste($pdo, (int)$post['id']);
    $pk = $konti[(int)$post['konto_id']] ?? ['nr' => '?', 'navn' => '?', 'type' => 'udgift'];
    $modpost = $post['modpost_id'] !== null ? regnskab_post($pdo, (int)$post['modpost_id']) : null;
    $postAaben = regnskab_dato_aaben($pdo, (string)$post['dato']) === '' && $post['annulleret_at'] === null;
    $kanRetteHer = $kanRette && $postAaben;
    $logStmt = $pdo->prepare('SELECT * FROM regnskab_log WHERE post_id IN (:a, :b) ORDER BY id');
    $logStmt->execute([':a' => (int)$post['id'], ':b' => (int)($post['modpost_id'] ?? 0)]);
?>
    <div class="panel">
      <p class="smaat"><a href="bogfoering.php?vis=poster&amp;aar=<?php echo (int)$post['aar']; ?>">← Alle poster <?php echo (int)$post['aar']; ?></a></p>
      <h2 style="margin-top:8px;">Bilag <?php echo $e($post['aar'] . '-' . $post['bilag_nr']); ?> · <?php echo $e($post['tekst']); ?></h2>
      <?php if ($post['annulleret_at'] !== null): ?>
        <div class="besked info">Annulleret <?php echo $e(regnskab_dato($post['annulleret_at'])); ?> af <?php echo $e($post['annulleret_af']); ?>. Den tæller ikke med.</div>
      <?php endif; ?>
      <div class="tal" style="margin-bottom:14px;">
        <div><b><?php echo $e(regnskab_dato($post['dato'])); ?></b><span>dato</span></div>
        <div><b class="<?php echo (int)$post['beloeb'] < 0 ? 'neg' : ''; ?>"><?php echo $e($kr((int)$post['beloeb'])); ?></b><span><?php echo (int)$post['beloeb'] < 0 ? 'ud af' : 'ind på'; ?> <?php echo $e($beholdninger[(int)$post['beholdning_id']]['navn'] ?? '?'); ?></span></div>
        <div><b><?php echo $e($pk['nr'] . ' ' . $pk['navn']); ?></b><span><?php echo $e($typeNavn[$pk['type']]); ?></span></div>
        <div><b><?php echo $e(['manuel' => 'Manuel', 'kontingent' => 'Kontingent (kort)', 'bank' => 'Bankudtræk'][$post['kilde']]); ?></b><span>af <?php echo $e($post['oprettet_af']); ?> <?php echo $e(regnskab_dato($post['created_at'])); ?></span></div>
      </div>
      <?php if ($modpost): ?>
        <p class="smaat">Overførsel: modposten står på <?php echo $e($beholdninger[(int)$modpost['beholdning_id']]['navn'] ?? '?'); ?>
          med <?php echo $e($kr((int)$modpost['beloeb'])); ?>.</p>
      <?php endif; ?>

      <h3>Bilag</h3>
      <?php if ($bilag === []): ?>
        <p class="smaat">Ingen bilag endnu.</p>
      <?php else: ?>
        <ul style="list-style:none;">
          <?php foreach ($bilag as $f): ?>
            <li style="display:flex; gap:10px; align-items:center; margin-bottom:6px;">
              📎 <a href="bilag.php?id=<?php echo (int)$f['id']; ?>" target="_blank" rel="noopener"><?php echo $e($f['original_name']); ?></a>
              <span class="smaat"><?php echo $e(round($f['stoerrelse'] / 1024)); ?> KB · <?php echo $e($f['uploaded_by']); ?></span>
              <?php if ($kanRetteHer): ?>
                <form method="post" data-bekraeft="Fjern bilaget <?php echo $e($f['original_name']); ?>?">
                  <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
                  <input type="hidden" name="post_id" value="<?php echo (int)$post['id']; ?>">
                  <input type="hidden" name="bilag_id" value="<?php echo (int)$f['id']; ?>">
                  <button type="submit" name="handling" value="bilag-fjern" class="lille">Fjern</button>
                </form>
              <?php endif; ?>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
      <?php if ($kanRetteHer): ?>
        <form method="post" enctype="multipart/form-data" class="handlinger">
          <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
          <input type="hidden" name="post_id" value="<?php echo (int)$post['id']; ?>">
          <input type="file" name="bilag[]" multiple accept="application/pdf,image/*" style="max-width:340px;">
          <button type="submit" name="handling" value="bilag-op">Læg bilag på</button>
        </form>
      <?php endif; ?>

      <?php if ($kanRetteHer && $modpost === null): ?>
        <h3>Ret</h3>
        <form method="post">
          <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
          <input type="hidden" name="post_id" value="<?php echo (int)$post['id']; ?>">
          <div class="gitter">
            <div class="bred"><label>Tekst</label><input type="text" name="tekst" value="<?php echo $e($post['tekst']); ?>" maxlength="255" required></div>
            <div class="bred"><label>Konto</label>
              <select name="konto" required><?php echo $kontoOptions(null, 'k:' . (int)$post['konto_id'], false); ?></select></div>
            <?php if ($post['kilde'] === 'manuel'): ?>
              <div><label>Dato</label><input type="date" name="dato" value="<?php echo $e($post['dato']); ?>" required></div>
              <div><label>Beløb (kr.)</label><input type="text" class="beloeb" name="beloeb" value="<?php echo $e(number_format(abs((int)$post['beloeb']) / 100, 2, ',', '.')); ?>" required></div>
              <div><label>Beholdning</label>
                <select name="beholdning_id">
                  <?php foreach ($aktiveBeholdninger as $bid => $b): ?>
                    <option value="<?php echo $bid; ?>" <?php echo $bid === (int)$post['beholdning_id'] ? 'selected' : ''; ?>><?php echo $e($b['navn']); ?></option>
                  <?php endforeach; ?>
                </select></div>
              <div class="retning">
                <label><input type="radio" name="retning" value="ind" <?php echo (int)$post['beloeb'] > 0 ? 'checked' : ''; ?>> Ind</label>
                <label><input type="radio" name="retning" value="ud" <?php echo (int)$post['beloeb'] < 0 ? 'checked' : ''; ?>> Ud</label>
              </div>
            <?php else: ?>
              <p class="smaat bred">Dato og beløb kommer fra <?php echo $post['kilde'] === 'bank' ? 'banken' : 'QuickPay'; ?> og kan ikke rettes — kun tekst og konto.</p>
            <?php endif; ?>
          </div>
          <div class="handlinger"><button type="submit" name="handling" value="ret-post" class="blaa">Gem rettelsen</button></div>
        </form>
      <?php endif; ?>

      <?php if ($kanRetteHer && $post['kilde'] !== 'kontingent'): ?>
        <form method="post" class="handlinger" data-bekraeft="Annullér bilag <?php echo $e($post['aar'] . '-' . $post['bilag_nr']); ?>?<?php echo $modpost ? ' Modposten annulleres også.' : ''; ?><?php echo $post['kilde'] === 'bank' ? ' Banklinjen bliver ubehandlet igen, så den kan bogføres rigtigt.' : ''; ?>">
          <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
          <input type="hidden" name="post_id" value="<?php echo (int)$post['id']; ?>">
          <button type="submit" name="handling" value="annuller" class="roed">Annullér posteringen</button>
          <span class="smaat">Den bliver stående med en streg over og tæller ikke med.</span>
        </form>
      <?php endif; ?>

      <h3>Historik</h3>
      <ul style="list-style:none;" class="smaat">
        <?php foreach ($logStmt->fetchAll() as $l): ?>
          <li><?php echo $e(date('d-m-Y H.i', strtotime($l['created_at']))); ?> · <?php echo $e($l['hvem']); ?> · <?php echo $e($l['handling']); ?></li>
        <?php endforeach; ?>
      </ul>
    </div>

<?php elseif ($vis === 'poster'): /* ================= Poster ================= */
    $filter = [
        'konto_id' => (int)($_GET['konto'] ?? 0),
        'beholdning_id' => (int)($_GET['beholdning'] ?? 0),
        'soeg' => trim((string)($_GET['s'] ?? '')),
        'annullerede' => !empty($_GET['annullerede']),
    ];
    $poster = regnskab_poster($pdo, $aar, $filter);
    $sumInd = $sumUd = 0;
?>
    <?php if ($kanRette && !$aarLukket): ?>
      <div class="panel ikke-print">
        <h2>Ny postering</h2>
        <form method="post" enctype="multipart/form-data" id="ny-post">
          <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
          <div class="gitter">
            <div><label>Dato</label><input type="date" name="dato" value="<?php echo $e(min($idag, $aar . '-12-31')); ?>" required></div>
            <div class="bred"><label>Tekst</label><input type="text" name="tekst" maxlength="255" required placeholder="fx Grus til Ørnevænget, faktura 1234"></div>
            <div><label>Beløb (kr.)</label><input type="text" class="beloeb" name="beloeb" required placeholder="1.250,00" inputmode="decimal"></div>
            <div class="bred"><label>Konto</label><select name="konto" required id="ny-konto"><?php echo $kontoOptions(null); ?></select></div>
            <div><label>Beholdning</label>
              <select name="beholdning_id">
                <?php foreach ($aktiveBeholdninger as $bid => $b): ?>
                  <option value="<?php echo $bid; ?>" <?php echo $bid === $bankId ? 'selected' : ''; ?>><?php echo $e($b['navn']); ?></option>
                <?php endforeach; ?>
              </select></div>
            <div class="retning">
              <label><input type="radio" name="retning" value="ind" required> Ind</label>
              <label><input type="radio" name="retning" value="ud" required checked> Ud</label>
            </div>
            <div class="bred"><label>Bilag (PDF eller foto — valgfrit, kan lægges på senere)</label>
              <input type="file" name="bilag[]" multiple accept="application/pdf,image/*"></div>
          </div>
          <div class="handlinger">
            <button type="submit" name="handling" value="ny-post" class="blaa">Bogfør</button>
            <span class="smaat">Udgifter er "Ud", indtægter "Ind". Ved en overførsel er retningen set fra den valgte beholdning.</span>
          </div>
        </form>
      </div>
    <?php elseif ($foerStart): ?>
      <div class="besked info"><?php echo $aar; ?> ligger før kassebogen her. Der er ingen posteringer — kun det reviderede
        regnskab, som står under <a href="bogfoering.php?vis=aarsregnskab&amp;aar=<?php echo $aar; ?>">Årsregnskab</a>.</div>
    <?php elseif ($aarLukket): ?>
      <div class="besked info"><?php echo $aar; ?> er lukket og kan kun ses.</div>
    <?php endif; ?>

    <div class="panel">
      <form class="filter ikke-print" method="get">
        <input type="hidden" name="vis" value="poster">
        <div><label>År</label><select name="aar" onchange="this.form.submit()">
          <?php foreach ($alleAar as $a): ?><option <?php echo $a === $aar ? 'selected' : ''; ?>><?php echo $a; ?></option><?php endforeach; ?>
        </select></div>
        <div><label>Konto</label><select name="konto">
          <option value="0">Alle konti</option>
          <?php foreach ($konti as $kid => $k): ?><option value="<?php echo $kid; ?>" <?php echo $kid === $filter['konto_id'] ? 'selected' : ''; ?>><?php echo $e($k['nr'] . ' ' . $k['navn']); ?></option><?php endforeach; ?>
        </select></div>
        <div><label>Beholdning</label><select name="beholdning">
          <option value="0">Alle</option>
          <?php foreach ($beholdninger as $bid => $b): ?><option value="<?php echo $bid; ?>" <?php echo $bid === $filter['beholdning_id'] ? 'selected' : ''; ?>><?php echo $e($b['navn']); ?></option><?php endforeach; ?>
        </select></div>
        <div style="flex:1;"><label>Søg (tekst eller bilagsnr., fx <?php echo $aar; ?>-12)</label><input type="text" name="s" value="<?php echo $e($filter['soeg']); ?>"></div>
        <label style="display:flex; gap:6px; align-items:center; margin-bottom:9px;"><input type="checkbox" name="annullerede" value="1" <?php echo $filter['annullerede'] ? 'checked' : ''; ?>> annullerede</label>
        <button type="submit">Vis</button>
        <a class="knap" href="bogfoering.php?eksport=csv&amp;aar=<?php echo $aar; ?>">Hent CSV</a>
      </form>

      <?php if ($poster === []): ?>
        <p class="smaat">Ingen posteringer<?php echo $filter['soeg'] || $filter['konto_id'] || $filter['beholdning_id'] ? ' med det filter' : ' i ' . $aar; ?>.</p>
      <?php else: ?>
        <div class="tabel-rum">
          <table>
            <thead><tr><th>Bilag</th><th>Dato</th><th>Tekst</th><th>Konto</th><th>Beholdning</th><th class="tal-celle">Ind</th><th class="tal-celle">Ud</th><th></th></tr></thead>
            <tbody>
              <?php foreach ($poster as $p):
                  $b = (int)$p['beloeb'];
                  if ($p['annulleret_at'] === null) { $b > 0 ? $sumInd += $b : $sumUd -= $b; }
              ?>
                <tr class="<?php echo $p['annulleret_at'] !== null ? 'annulleret' : ''; ?>">
                  <td class="nr"><a href="bogfoering.php?post=<?php echo (int)$p['id']; ?>"><?php echo $e($p['aar'] . '-' . $p['bilag_nr']); ?></a></td>
                  <td class="dato"><?php echo $e(regnskab_dato($p['dato'])); ?></td>
                  <td><?php echo $e($p['tekst']); ?>
                    <?php if ($p['kilde'] !== 'manuel'): ?><span class="maerke <?php echo $e($p['kilde']); ?>"><?php echo $p['kilde'] === 'bank' ? 'bank' : 'kort'; ?></span><?php endif; ?></td>
                  <td><?php echo $e($p['konto_nr'] . ' ' . $p['konto_navn']); ?></td>
                  <td><?php echo $e($p['beholdning_navn']); ?></td>
                  <td class="tal-celle ind"><?php echo $b > 0 ? $e($kr($b)) : ''; ?></td>
                  <td class="tal-celle ud"><?php echo $b < 0 ? $e($kr(-$b)) : ''; ?></td>
                  <td><?php if ((int)$p['bilag_antal'] > 0): ?><a class="bilag-ikon" href="bogfoering.php?post=<?php echo (int)$p['id']; ?>" title="<?php echo (int)$p['bilag_antal']; ?> bilag">📎</a><?php elseif ($p['kilde'] === 'manuel' && $p['konto_type'] === 'udgift'): ?><span class="smaat" title="Udgift uden bilag">—</span><?php endif; ?></td>
                </tr>
              <?php endforeach; ?>
              <tr class="sum"><td colspan="5">I alt (<?php echo count($poster); ?> linjer)</td>
                <td class="tal-celle"><?php echo $e($kr($sumInd)); ?></td><td class="tal-celle"><?php echo $e($kr($sumUd)); ?></td><td></td></tr>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </div>

<?php elseif ($vis === 'bank'): /* ================= Banklinjer ================= */
    $csv = $_SESSION['regnskab_csv'] ?? null;
    $afstemning = regnskab_afstemning($pdo, $idag);
    $behandlede = $pdo->query(
        "SELECT r.*, p.aar, p.bilag_nr FROM regnskab_bank r LEFT JOIN regnskab_post p ON p.id = r.post_id
          WHERE r.status <> 'ny' ORDER BY r.behandlet_at DESC, r.id DESC LIMIT 15"
    )->fetchAll();
?>
    <?php if ($csv): /* --- Trin 2: hvilke kolonner er hvad? --- */
        $gemt = json_decode(regnskab_indstilling($pdo, 'regnskab_csv_kolonner', ''), true);
        $gaet = regnskab_gaet_kolonner($csv['raekker']);
        $antalKol = max(array_map('count', array_slice($csv['raekker'], 0, 10)));

        // Den gemte opsætning fra sidst bruges, hvis filen har lige så mange kolonner.
        $kol = is_array($gemt) && max(array_map('intval', array_filter($gemt, 'is_int')) ?: [0]) < $antalKol ? $gemt + $gaet : $gaet;
        $harOverskrift = regnskab_csv_har_overskrift($csv['raekker']);
        $eksempel = array_slice($csv['raekker'], 0, 6);
        // Navnet er overskriften — eller, uden overskrift, værdien i første linje som eksempel.
        $kolNavn = static function (int $i) use ($csv): string {
            $v = trim((string)($csv['raekker'][0][$i] ?? ''));

            return 'Kolonne ' . ($i + 1) . ($v !== '' ? ': ' . mb_substr($v, 0, 30) : '');
        };
        $felter = ['dato' => 'Dato *', 'tekst' => 'Tekst *', 'tekst2' => 'Ekstra tekst (fx navn)', 'beloeb' => 'Beløb *', 'saldo' => 'Saldo'];
    ?>
      <div class="panel">
        <h2>Hvad står i kolonnerne?</h2>
        <p class="smaat" style="margin-bottom:12px;"><?php echo $e($csv['navn']); ?> · <?php echo count($csv['raekker']); ?> linjer ·
          indlæses på <?php echo $e($beholdninger[(int)$csv['beholdning_id']]['navn'] ?? 'Bank'); ?>.
          Programmet har gættet — tjek eksemplet, og ret, hvis noget er forkert. Valget huskes til næste gang.</p>
        <div class="tabel-rum" style="margin-bottom:14px;">
          <table>
            <tbody>
              <?php foreach ($eksempel as $i => $r): ?>
                <tr><?php for ($c = 0; $c < $antalKol; $c++): ?>
                  <<?php echo $i === 0 && $harOverskrift ? 'th' : 'td'; ?>><?php echo $e(mb_substr((string)($r[$c] ?? ''), 0, 40)); ?></<?php echo $i === 0 && $harOverskrift ? 'th' : 'td'; ?>>
                <?php endfor; ?></tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <form method="post">
          <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
          <input type="hidden" name="vis" value="bank">
          <div class="gitter">
            <?php foreach ($felter as $f => $navn): ?>
              <div><label><?php echo $e($navn); ?></label>
                <select name="kol_<?php echo $f; ?>">
                  <option value="">—</option>
                  <?php for ($c = 0; $c < $antalKol; $c++): ?>
                    <option value="<?php echo $c; ?>" <?php echo ($kol[$f] ?? null) === $c ? 'selected' : ''; ?>><?php echo $e($kolNavn($c)); ?></option>
                  <?php endfor; ?>
                </select></div>
            <?php endforeach; ?>
            <label style="display:flex; gap:6px; align-items:center;"><input type="checkbox" name="overskrift" value="1" <?php echo $harOverskrift ? 'checked' : ''; ?>> Første linje er overskrifter</label>
          </div>
          <div class="handlinger">
            <button type="submit" name="handling" value="bank-importer" class="blaa">Indlæs linjerne</button>
            <button type="submit" name="handling" value="bank-fortryd" formnovalidate>Fortryd</button>
          </div>
        </form>
      </div>
    <?php elseif ($kanRette): /* --- Trin 1: upload --- */ ?>
      <div class="panel ikke-print">
        <h2>Indlæs bankudtræk</h2>
        <p class="smaat" style="margin-bottom:12px;">Hent posteringerne som CSV i netbanken (de fleste banker
          kalder det "Eksportér" eller "Hent som CSV/Excel"), og læg filen her. Linjer, der er indlæst før,
          springes over, så udtrækkene må gerne overlappe. Filen gemmes ikke — kun linjerne.</p>
        <form method="post" enctype="multipart/form-data" class="handlinger">
          <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
          <input type="hidden" name="vis" value="bank">
          <input type="file" name="csv" accept=".csv,.txt,text/csv" required style="max-width:340px;">
          <select name="beholdning_id" style="max-width:220px;">
            <?php foreach ($aktiveBeholdninger as $bid => $b): ?>
              <option value="<?php echo $bid; ?>" <?php echo $bid === $bankId ? 'selected' : ''; ?>><?php echo $e($b['navn']); ?></option>
            <?php endforeach; ?>
          </select>
          <button type="submit" name="handling" value="bank-upload" class="blaa">Indlæs</button>
        </form>
      </div>
    <?php endif; ?>

    <div class="panel">
      <h2>Banklinjer, der venter (<?php echo count($bankNye); ?>)</h2>
      <?php if ($bankNye === []): ?>
        <p class="smaat">Ingen. Alle indlæste linjer er bogført eller sprunget over.</p>
      <?php else: ?>
        <p class="smaat" style="margin-bottom:10px;">Vælg konto, og sæt <b>Bogfør</b> ud for de linjer, der er klar.
          Grønt mærke = forslag ud fra tidligere linjer med samme tekst. En udbetaling fra Clearhaus er en
          <b>overførsel</b> fra "Clearhaus (kortbetalinger)" — kontingentet er allerede bogført, da kortet blev trukket.</p>
        <form method="post">
          <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
          <input type="hidden" name="vis" value="bank">
          <div class="tabel-rum">
            <table class="bank">
              <thead><tr><th>Dato</th><th>Tekst</th><th class="tal-celle">Beløb</th><th>Konto</th><th>Handling</th></tr></thead>
              <tbody>
                <?php foreach ($bankNye as $l):
                    $forslag = regnskab_forslag($pdo, $l);
                    $lukket = regnskab_dato_aaben($pdo, (string)$l['dato']);
                ?>
                  <tr>
                    <td class="dato"><?php echo $e(regnskab_dato($l['dato'])); ?><br><span class="smaat"><?php echo $e($l['beholdning_navn']); ?></span></td>
                    <td><input type="text" name="linje[<?php echo (int)$l['id']; ?>][tekst]" value="<?php echo $e($l['tekst']); ?>" maxlength="255" <?php echo $kanRette ? '' : 'disabled'; ?>></td>
                    <td class="tal-celle <?php echo (int)$l['beloeb'] < 0 ? 'ud' : 'ind'; ?>"><?php echo $e($kr((int)$l['beloeb'])); ?></td>
                    <td><select name="linje[<?php echo (int)$l['id']; ?>][konto]" <?php echo $kanRette ? '' : 'disabled'; ?>><?php echo $kontoOptions((int)$l['beholdning_id'], $forslag); ?></select>
                      <?php if ($forslag !== ''): ?><span class="maerke forslag">forslag</span><?php endif; ?></td>
                    <td>
                      <?php if ($lukket !== ''): ?>
                        <span class="smaat"><?php echo $e($lukket); ?></span>
                        <select name="linje[<?php echo (int)$l['id']; ?>][handling]" <?php echo $kanRette ? '' : 'disabled'; ?>>
                          <option value="">— vent —</option><option value="spring">Spring over</option></select>
                      <?php else: ?>
                        <select name="linje[<?php echo (int)$l['id']; ?>][handling]" <?php echo $kanRette ? '' : 'disabled'; ?>>
                          <option value="">— vent —</option>
                          <option value="bogfoer" <?php echo $forslag !== '' ? 'selected' : ''; ?>>Bogfør</option>
                          <option value="spring">Spring over</option>
                        </select>
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
          <?php if ($kanRette): ?>
            <div class="handlinger"><button type="submit" name="handling" value="bank-behandl" class="blaa">Gem valgene</button>
              <span class="smaat">Linjer med "— vent —" bliver stående.</span></div>
          <?php endif; ?>
        </form>
      <?php endif; ?>
    </div>

    <div class="to-kol">
      <div class="panel">
        <h2>Afstemning</h2>
        <?php if ($afstemning === []): ?>
          <p class="smaat">Når et bankudtræk med saldo er indlæst, sammenlignes bankens saldo her med regnskabets.</p>
        <?php else: ?>
          <table>
            <thead><tr><th>Beholdning</th><th>Dato</th><th class="tal-celle">Banken</th><th class="tal-celle">Regnskabet</th><th class="tal-celle">Forskel</th></tr></thead>
            <tbody>
              <?php foreach ($afstemning as $bid => $a): ?>
                <tr><td><?php echo $e($beholdninger[$bid]['navn'] ?? '?'); ?></td><td class="dato"><?php echo $e(regnskab_dato($a['dato'])); ?></td>
                  <td class="tal-celle"><?php echo $e($kr($a['bank'])); ?></td><td class="tal-celle"><?php echo $e($kr($a['regnskab'])); ?></td>
                  <td class="tal-celle <?php echo $a['forskel'] !== 0 ? 'neg' : 'ind'; ?>"><?php echo $a['forskel'] === 0 ? 'stemmer ✓' : $e($kr($a['forskel'])); ?></td></tr>
              <?php endforeach; ?>
            </tbody>
          </table>
          <p class="smaat" style="margin-top:8px;">En forskel betyder, at der er banklinjer, der venter, en forkert
            startsaldo, eller en postering på den forkerte beholdning.</p>
        <?php endif; ?>
      </div>
      <div class="panel">
        <h2>Senest behandlet</h2>
        <?php if ($behandlede === []): ?>
          <p class="smaat">Intet endnu.</p>
        <?php else: ?>
          <table>
            <tbody>
              <?php foreach ($behandlede as $l): ?>
                <tr><td class="dato"><?php echo $e(regnskab_dato($l['dato'])); ?></td><td><?php echo $e(mb_substr($l['tekst'], 0, 40)); ?></td>
                  <td class="tal-celle"><?php echo $e($kr((int)$l['beloeb'])); ?></td>
                  <td><?php echo $l['status'] === 'bogfoert' && $l['post_id']
                      ? '<a href="bogfoering.php?post=' . (int)$l['post_id'] . '">' . $e($l['aar'] . '-' . $l['bilag_nr']) . '</a>'
                      : '<span class="smaat">sprunget over</span>'; ?></td></tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
      </div>
    </div>

<?php elseif ($vis === 'aarsregnskab'): /* ================= Årsregnskab ================= */
    $r = regnskab_aarsregnskab($pdo, $aar);
    $afst = regnskab_afstemning($pdo, $aar . '-12-31');
    $sumPrimo = array_sum($r['primo']);
    $sumUltimo = array_sum($r['ultimo']);
    $hist = $r['historik'];
    $visBudget = $hist === null;
    $raekke = static function (array $k) use ($e, $kr, $visBudget): string {
        return '<tr><td class="nr">' . $e($k['nr']) . '</td><td>' . $e($k['navn']) . '</td>'
            . '<td class="tal-celle">' . $e($kr($k['faktisk'])) . '</td>'
            . ($visBudget ? '<td class="tal-celle">' . ($k['budget'] !== null ? $e($kr($k['budget'])) : '') . '</td>' : '')
            . '<td class="tal-celle">' . ($k['sidste_aar'] !== 0 ? $e($kr($k['sidste_aar'])) : '') . '</td></tr>';
    };
?>
    <div class="panel">
      <div class="top">
        <div>
          <h2 style="font-size:1.5rem;">Årsregnskab <?php echo $aar; ?></h2>
          <p class="smaat"><?php echo $e(FORENING_NAVN); ?> · 1. januar – 31. december <?php echo $aar; ?>
            <?php echo $hist ? '· revideret regnskab' : ($aarLukket ? '· godkendt og lukket' : ($aar >= (int)date('Y') ? '· foreløbigt (året er ikke slut)' : '· ikke lukket endnu')); ?></p>
          <?php if ($hist && $hist['note'] !== ''): ?><p class="smaat"><?php echo $e($hist['note']); ?></p><?php endif; ?>
        </div>
        <form method="get" class="handlinger ikke-print" style="margin:0;">
          <input type="hidden" name="vis" value="aarsregnskab">
          <select name="aar" onchange="this.form.submit()" style="width:auto;">
            <?php foreach ($alleAar as $a): ?><option <?php echo $a === $aar ? 'selected' : ''; ?>><?php echo $a; ?></option><?php endforeach; ?>
          </select>
          <button type="button" onclick="window.print()">Udskriv / gem som PDF</button>
        </form>
      </div>

      <h3>Resultatopgørelse</h3>
      <div class="tabel-rum">
        <table>
          <thead><tr><th>Konto</th><th></th><th class="tal-celle">Regnskab <?php echo $aar; ?></th><?php if ($visBudget): ?><th class="tal-celle">Budget <?php echo $aar; ?></th><?php endif; ?><th class="tal-celle">Regnskab <?php echo $aar - 1; ?></th></tr></thead>
          <tbody>
            <tr><td colspan="<?php echo $visBudget ? 5 : 4; ?>"><b>Indtægter</b></td></tr>
            <?php foreach ($r['konti'] as $k) { if ($k['type'] === 'indtaegt') { echo $raekke($k); } } ?>
            <tr class="delsum"><td></td><td>Indtægter i alt</td><td class="tal-celle"><?php echo $e($kr($r['indtaegter'])); ?></td>
              <?php if ($visBudget): ?><td class="tal-celle"><?php echo $e($kr($r['budget_indtaegter'])); ?></td><?php endif; ?><td class="tal-celle"><?php echo $e($kr($r['sidste_indtaegter'])); ?></td></tr>
            <tr><td colspan="<?php echo $visBudget ? 5 : 4; ?>" style="padding-top:16px;"><b>Udgifter</b></td></tr>
            <?php foreach ($r['konti'] as $k) { if ($k['type'] === 'udgift') { echo $raekke($k); } } ?>
            <tr class="delsum"><td></td><td>Udgifter i alt</td><td class="tal-celle"><?php echo $e($kr($r['udgifter'])); ?></td>
              <?php if ($visBudget): ?><td class="tal-celle"><?php echo $e($kr($r['budget_udgifter'])); ?></td><?php endif; ?><td class="tal-celle"><?php echo $e($kr($r['sidste_udgifter'])); ?></td></tr>
            <tr class="sum"><td></td><td>Årets resultat <?php echo $r['resultat'] >= 0 ? '(overskud)' : '(underskud)'; ?></td>
              <td class="tal-celle <?php echo $r['resultat'] < 0 ? 'neg' : ''; ?>"><?php echo $e($kr($r['resultat'])); ?></td>
              <?php if ($visBudget): ?><td class="tal-celle"><?php echo $e($kr($r['budget_resultat'])); ?></td><?php endif; ?><td class="tal-celle"><?php echo $e($kr($r['sidste_resultat'])); ?></td></tr>
          </tbody>
        </table>
      </div>

      <?php if ($hist): /* --- Status fra det reviderede regnskab --- */
          $sumAktiver = array_sum(array_map(static fn($l) => (int)$l[1], $hist['aktiver']));
          $formueUltimo = $hist['formue_primo'] + $r['resultat'];
          $sumPassiver = $formueUltimo + array_sum(array_map(static fn($l) => (int)$l[1], $hist['gaeld']));
      ?>
      <h3>Status pr. 31. december <?php echo $aar; ?></h3>
      <?php if ($hist['aktiver'] === []): ?>
      <p class="smaat">Kun resultatopgørelsen er indlæst for <?php echo $aar; ?> — status findes i det reviderede regnskab.</p>
      <?php else: ?>
      <div class="tabel-rum">
        <table>
          <tbody>
            <tr><td colspan="2"><b>Aktiver</b></td></tr>
            <?php foreach ($hist['aktiver'] as $l): ?>
              <tr><td><?php echo $e($l[0]); ?></td><td class="tal-celle"><?php echo $e($kr((int)$l[1])); ?></td></tr>
            <?php endforeach; ?>
            <tr class="delsum"><td>Aktiver i alt</td><td class="tal-celle"><?php echo $e($kr($sumAktiver)); ?></td></tr>
            <tr><td colspan="2" style="padding-top:16px;"><b>Passiver</b></td></tr>
            <tr><td>Formue 1. januar <?php echo $aar; ?></td><td class="tal-celle"><?php echo $e($kr($hist['formue_primo'])); ?></td></tr>
            <tr><td>Årets resultat</td><td class="tal-celle"><?php echo $e($kr($r['resultat'])); ?></td></tr>
            <tr class="delsum"><td>Formue 31. december <?php echo $aar; ?></td><td class="tal-celle"><?php echo $e($kr($formueUltimo)); ?></td></tr>
            <?php foreach ($hist['gaeld'] as $l): ?>
              <tr><td><?php echo $e($l[0]); ?></td><td class="tal-celle"><?php echo $e($kr((int)$l[1])); ?></td></tr>
            <?php endforeach; ?>
            <tr class="sum"><td>Passiver i alt</td><td class="tal-celle"><?php echo $e($kr($sumPassiver)); ?></td></tr>
          </tbody>
        </table>
      </div>
      <p class="smaat" style="margin-top:8px;"><?php echo $sumAktiver === $sumPassiver
          ? 'Aktiver og passiver stemmer ✓'
          : 'Aktiver og passiver stemmer ikke — forskel ' . $e($kr($sumAktiver - $sumPassiver)); ?>
        · Tallene er skrevet af fra det reviderede regnskab. Kassebogen her starter i <?php echo regnskab_startaar($pdo); ?>.</p>
      <?php endif; ?>
      <?php else: ?>
      <h3>Status — likvide beholdninger</h3>
      <div class="tabel-rum">
        <table>
          <thead><tr><th>Beholdning</th><th class="tal-celle">1. januar <?php echo $aar; ?></th><th class="tal-celle">31. december <?php echo $aar; ?></th></tr></thead>
          <tbody>
            <?php foreach ($beholdninger as $bid => $b): if (($r['primo'][$bid] ?? 0) === 0 && ($r['ultimo'][$bid] ?? 0) === 0 && !$b['aktiv']) { continue; } ?>
              <tr><td><?php echo $e($b['navn']); ?></td><td class="tal-celle"><?php echo $e($kr($r['primo'][$bid] ?? 0)); ?></td><td class="tal-celle"><?php echo $e($kr($r['ultimo'][$bid] ?? 0)); ?></td></tr>
            <?php endforeach; ?>
            <tr class="sum"><td>Foreningens formue</td><td class="tal-celle"><?php echo $e($kr($sumPrimo)); ?></td><td class="tal-celle"><?php echo $e($kr($sumUltimo)); ?></td></tr>
          </tbody>
        </table>
      </div>
      <?php $kontrol = $sumPrimo + $r['resultat'] - $sumUltimo; ?>
      <p class="smaat" style="margin-top:8px;">Formue 1. januar <?php echo $e($kr($sumPrimo)); ?> + årets resultat <?php echo $e($kr($r['resultat'])); ?>
        = <?php echo $e($kr($sumPrimo + $r['resultat'])); ?>
        <?php echo $kontrol === 0 ? '— stemmer med formuen 31. december ✓' : '— forskel ' . $e($kr($kontrol)) . ' (tjek startsaldi)'; ?></p>
      <?php foreach ($afst as $bid => $a): ?>
        <p class="smaat">Afstemt mod banken <?php echo $e(regnskab_dato($a['dato'])); ?> (<?php echo $e($beholdninger[$bid]['navn'] ?? ''); ?>):
          <?php echo $a['forskel'] === 0 ? 'stemmer ✓' : 'forskel ' . $e($kr($a['forskel'])); ?></p>
      <?php endforeach; ?>
      <?php endif; ?>

      <div class="underskrift">
        <div>Kasserer · dato</div>
        <div>Revisor · dato</div>
      </div>
    </div>

<?php elseif ($vis === 'budget'): /* ================= Budget ================= */
    $r = regnskab_aarsregnskab($pdo, $aar);
    $budgetAar = array_values(array_unique(array_merge([(int)date('Y') + 1], $alleAar)));
    rsort($budgetAar);
    $kanRetteBudget = $kanRette && !$aarLukket;
?>
    <div class="panel">
      <div class="top">
        <div>
          <h2>Budget <?php echo $aar; ?></h2>
          <p class="smaat">Skriv det budget, generalforsamlingen har vedtaget. "Brugt" er regnskabet indtil nu.</p>
        </div>
        <form method="get" class="handlinger" style="margin:0;">
          <input type="hidden" name="vis" value="budget">
          <select name="aar" onchange="this.form.submit()" style="width:auto;">
            <?php foreach ($budgetAar as $a): ?><option <?php echo $a === $aar ? 'selected' : ''; ?>><?php echo $a; ?></option><?php endforeach; ?>
          </select>
        </form>
      </div>
      <form method="post">
        <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
        <input type="hidden" name="vis" value="budget">
        <input type="hidden" name="aar" value="<?php echo $aar; ?>">
        <div class="tabel-rum">
          <table>
            <thead><tr><th>Konto</th><th></th><th class="tal-celle">Budget (kr.)</th><th class="tal-celle">Brugt / indtjent</th><th class="tal-celle">Rest</th><th class="tal-celle">%</th></tr></thead>
            <tbody>
              <?php foreach (['indtaegt' => 'Indtægter', 'udgift' => 'Udgifter'] as $type => $overskrift): ?>
                <tr><td colspan="6"><b><?php echo $overskrift; ?></b></td></tr>
                <?php foreach ($r['konti'] as $kid => $k): if ($k['type'] !== $type || (!$k['aktiv'] && $k['budget'] === null)) { continue; }
                    $pct = $k['budget'] ? (int)round(100 * $k['faktisk'] / $k['budget']) : null; ?>
                  <tr>
                    <td class="nr"><?php echo $e($k['nr']); ?></td><td><?php echo $e($k['navn']); ?></td>
                    <td class="tal-celle"><input type="text" class="beloeb" name="budget[<?php echo $kid; ?>]" style="max-width:140px;"
                      value="<?php echo $k['budget'] !== null ? $e(number_format($k['budget'] / 100, 2, ',', '.')) : ''; ?>" <?php echo $kanRetteBudget ? '' : 'disabled'; ?>></td>
                    <td class="tal-celle"><?php echo $e($kr($k['faktisk'])); ?></td>
                    <td class="tal-celle <?php echo $k['budget'] !== null && $k['budget'] - $k['faktisk'] < 0 && $type === 'udgift' ? 'neg' : ''; ?>"><?php echo $k['budget'] !== null ? $e($kr($k['budget'] - $k['faktisk'])) : ''; ?></td>
                    <td class="tal-celle <?php echo $pct !== null && $pct > 100 && $type === 'udgift' ? 'neg' : ''; ?>"><?php echo $pct !== null ? $pct . ' %' : ''; ?></td>
                  </tr>
                <?php endforeach; ?>
              <?php endforeach; ?>
              <tr class="sum"><td></td><td>Resultat</td><td class="tal-celle"><?php echo $e($kr($r['budget_resultat'])); ?></td><td class="tal-celle"><?php echo $e($kr($r['resultat'])); ?></td><td></td><td></td></tr>
            </tbody>
          </table>
        </div>
        <?php if ($kanRetteBudget): ?>
          <div class="handlinger">
            <button type="submit" name="handling" value="budget-gem" class="blaa">Gem budget</button>
            <button type="submit" name="handling" value="budget-kopier" formnovalidate onclick="this.form.fra.value='budget'" data-kopier>Udfyld fra budget <?php echo $aar - 1; ?></button>
            <button type="submit" name="handling" value="budget-kopier" formnovalidate onclick="this.form.fra.value='faktisk'" data-kopier>Udfyld fra regnskab <?php echo $aar - 1; ?></button>
            <input type="hidden" name="fra" value="">
          </div>
        <?php endif; ?>
      </form>
    </div>

<?php else: /* ================= Indstillinger ================= */
    $bestyrelse = regnskab_bestyrelse($pdo);
    $log = regnskab_log_liste($pdo, 60);
    $kanLukke = ($lukketTil > 0 ? $lukketTil + 1 : regnskab_startaar($pdo)) < (int)date('Y');
    $dis = $kanRette ? '' : 'disabled';
?>
    <div class="to-kol">
      <div class="panel">
        <h2>Kontoplan</h2>
        <table>
          <thead><tr><th>Nr.</th><th>Navn</th><th>Type</th><th>Aktiv</th><th></th></tr></thead>
          <tbody>
            <?php foreach ($konti as $kid => $k): ?>
              <?php $fid = 'konto-' . $kid; /* <form> må ikke stå i en <tr> — felterne peger på den med form="" */ ?>
              <tr>
                  <td class="nr"><?php echo $e($k['nr']); ?></td>
                  <td><form method="post" id="<?php echo $fid; ?>"><input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>"><input type="hidden" name="vis" value="indstillinger">
                    <input type="hidden" name="konto_id" value="<?php echo $kid; ?>"></form>
                    <input type="text" name="navn" form="<?php echo $fid; ?>" value="<?php echo $e($k['navn']); ?>" maxlength="100" <?php echo $dis; ?>></td>
                  <td class="smaat"><?php echo $e($typeNavn[$k['type']]); ?><?php echo $k['rolle'] !== '' ? ' · bruges af programmet' : ''; ?></td>
                  <td><input type="checkbox" name="aktiv" value="1" form="<?php echo $fid; ?>" <?php echo $k['aktiv'] ? 'checked' : ''; ?> <?php echo $k['rolle'] !== '' || !$kanRette ? 'disabled' : ''; ?>></td>
                  <td><?php if ($kanRette): ?><button type="submit" name="handling" value="konto-ret" form="<?php echo $fid; ?>" class="lille">Gem</button><?php endif; ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
        <?php if ($kanRette): ?>
          <h3>Ny konto</h3>
          <form method="post" class="gitter">
            <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>"><input type="hidden" name="vis" value="indstillinger">
            <div><label>Nr.</label><input type="number" name="nr" min="1" max="99999" required placeholder="2050"></div>
            <div class="bred"><label>Navn</label><input type="text" name="navn" maxlength="100" required placeholder="fx Snerydning"></div>
            <div><label>Type</label><select name="type"><option value="udgift">Udgift</option><option value="indtaegt">Indtægt</option></select></div>
            <div><button type="submit" name="handling" value="konto-opret" class="blaa">Opret</button></div>
          </form>
          <p class="smaat" style="margin-top:8px;">En konto, der er brugt, kan ikke slettes — fjern fluebenet ved Aktiv, så den ikke kan vælges mere.</p>
        <?php endif; ?>
      </div>

      <div>
        <div class="panel">
          <h2>Beholdninger</h2>
          <p class="smaat" style="margin-bottom:10px;">Startsaldo = saldoen 1. januar <?php echo regnskab_startaar($pdo); ?>, hvor regnskabet her begynder.</p>
          <table>
            <thead><tr><th>Navn</th><th class="tal-celle">Startsaldo</th><th>Aktiv</th><th></th></tr></thead>
            <tbody>
              <?php foreach ($beholdninger as $bid => $b): ?>
                <?php $fid = 'beholdning-' . $bid; ?>
                <tr>
                    <td><form method="post" id="<?php echo $fid; ?>"><input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>"><input type="hidden" name="vis" value="indstillinger">
                      <input type="hidden" name="beholdning_id" value="<?php echo $bid; ?>"></form>
                      <input type="text" name="navn" form="<?php echo $fid; ?>" value="<?php echo $e($b['navn']); ?>" maxlength="100" <?php echo $dis; ?>></td>
                    <td><input type="text" class="beloeb" name="startsaldo" form="<?php echo $fid; ?>" value="<?php echo $e(number_format((int)$b['startsaldo'] / 100, 2, ',', '.')); ?>" style="max-width:140px;" <?php echo $dis; ?>></td>
                    <td><input type="checkbox" name="aktiv" value="1" form="<?php echo $fid; ?>" <?php echo $b['aktiv'] ? 'checked' : ''; ?> <?php echo $b['rolle'] !== 'andet' || !$kanRette ? 'disabled' : ''; ?>></td>
                    <td><?php if ($kanRette): ?><button type="submit" name="handling" value="beholdning-ret" form="<?php echo $fid; ?>" class="lille">Gem</button><?php endif; ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
          <?php if ($kanRette): ?>
            <form method="post" class="handlinger">
              <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>"><input type="hidden" name="vis" value="indstillinger">
              <input type="text" name="navn" maxlength="100" placeholder="fx Kontantkasse" style="max-width:240px;" required>
              <button type="submit" name="handling" value="beholdning-opret">Tilføj beholdning</button>
            </form>
          <?php endif; ?>
        </div>

        <div class="panel">
          <h2>Regnskabsår</h2>
          <p>Regnskabet starter i <b><?php echo regnskab_startaar($pdo); ?></b>.
            <?php echo $lukketTil > 0 ? 'Lukket til og med <b>' . $lukketTil . '</b>.' : 'Intet år er lukket endnu.'; ?></p>
          <?php if ($kanRette): ?>
            <form method="post" class="handlinger">
              <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>"><input type="hidden" name="vis" value="indstillinger">
              <input type="number" name="startaar" value="<?php echo regnskab_startaar($pdo); ?>" min="2000" max="<?php echo date('Y'); ?>" style="max-width:110px;">
              <button type="submit" name="handling" value="startaar">Skift startår</button>
            </form>
            <div class="handlinger">
              <?php if ($kanLukke): $luk = $lukketTil > 0 ? $lukketTil + 1 : regnskab_startaar($pdo); ?>
                <form method="post" data-bekraeft="Luk <?php echo $luk; ?>? Gør det, når generalforsamlingen har godkendt regnskabet. Derefter kan intet med dato i <?php echo $luk; ?> ændres.">
                  <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>"><input type="hidden" name="vis" value="indstillinger">
                  <button type="submit" name="handling" value="luk-aar" class="blaa">Luk <?php echo $luk; ?> (godkendt på GF)</button>
                </form>
              <?php endif; ?>
              <?php if ($lukketTil > 0): ?>
                <form method="post" data-bekraeft="Åbn <?php echo $lukketTil; ?> igen? Det bliver skrevet i loggen.">
                  <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>"><input type="hidden" name="vis" value="indstillinger">
                  <button type="submit" name="handling" value="genaabn-aar">Åbn <?php echo $lukketTil; ?> igen</button>
                </form>
              <?php endif; ?>
            </div>
          <?php endif; ?>
        </div>

        <div class="panel">
          <h2>Bogholdere</h2>
          <p class="smaat" style="margin-bottom:10px;">Bogholdere kan bogføre og rette. Resten af bestyrelsen kan se alt.</p>
          <form method="post">
            <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>"><input type="hidden" name="vis" value="indstillinger">
            <?php foreach ($bestyrelse as $b): ?>
              <label style="display:flex; gap:8px; align-items:center; font-size:0.92rem; color:#fff; margin:4px 0;">
                <input type="checkbox" name="bogholder[]" value="<?php echo (int)$b['id']; ?>" <?php echo $b['bogholder'] ? 'checked' : ''; ?> <?php echo $dis; ?>>
                <?php echo $e($b['display_name']); ?></label>
            <?php endforeach; ?>
            <?php if ($kanRette): ?><div class="handlinger"><button type="submit" name="handling" value="bogholdere">Gem bogholdere</button></div><?php endif; ?>
          </form>
        </div>
      </div>
    </div>

    <div class="panel">
      <h2>Log</h2>
      <p class="smaat" style="margin-bottom:10px;">De seneste <?php echo count($log); ?> ændringer. Alt, der bogføres, rettes og annulleres, skrives her.</p>
      <div class="tabel-rum">
        <table>
          <thead><tr><th>Tid</th><th>Hvem</th><th>Hvad</th><th>Detaljer</th></tr></thead>
          <tbody>
            <?php foreach ($log as $l): ?>
              <tr><td class="dato"><?php echo $e(date('d-m-Y H.i', strtotime($l['created_at']))); ?></td><td><?php echo $e($l['hvem']); ?></td>
                <td><?php echo $l['post_id'] ? '<a href="bogfoering.php?post=' . (int)$l['post_id'] . '">' . $e($l['handling']) . '</a>' : $e($l['handling']); ?></td>
                <td class="smaat"><?php echo $e(mb_substr((string)$l['detaljer'], 0, 160)); ?></td></tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
<?php endif; ?>
  </div>

  <footer>&copy; <?php echo date('Y'); ?> Grundejerforeningen Hesselbjerg Nord</footer>
<script>
  document.addEventListener('submit', function (e) {
    var spoerg = e.target.getAttribute('data-bekraeft');
    if (spoerg && !confirm(spoerg)) { e.preventDefault(); }
  });
  // Ny postering: vælges en indtægtskonto, sættes retningen til "Ind" — og omvendt.
  var konto = document.getElementById('ny-konto');
  if (konto) {
    konto.addEventListener('change', function () {
      var valgt = konto.options[konto.selectedIndex];
      var type = valgt ? valgt.getAttribute('data-type') : '';
      var form = konto.form;
      if (type === 'indtaegt') { form.querySelector('input[name=retning][value=ind]').checked = true; }
      if (type === 'udgift') { form.querySelector('input[name=retning][value=ud]').checked = true; }
    });
  }
</script>
</body>
</html>
