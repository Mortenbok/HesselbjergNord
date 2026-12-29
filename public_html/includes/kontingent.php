<?php
/**
 * Kontingent med kortbetaling via QuickPay.
 *
 * Et medlem tilmelder husstandens kort på kontingent.php. Kortet gemmes hos
 * QuickPay som et abonnement (en "kortaftale"); foreningen ser aldrig
 * kortnummeret. To gange om året (halvårligt), på hver trækdato, trækker
 * kontingent-traek.php (startet af GitHub Actions hver morgen, se
 * .github/workflows/kontingent.yml) halvdelen af årets kontingent på alle
 * aktive aftaler.
 *
 * Terminer: året deles i KONTINGENT_TERMINER terminer (halvår). Termin 1
 * trækkes på trækdatoen, som bestyrelsen vælger (standard 1. marts), termin 2
 * seks måneder senere (1. september). Kontingentet, bestyrelsen sætter, er
 * stadig beløbet pr. år; hvert træk er en termin af det. En bankbetaling kan
 * dække hele året (termin 0) eller én termin.
 *
 * Regler:
 *   - Én aktiv aftale pr. husstand (vedtægternes § 2: kontingent pr.
 *     ejendom). Tilmelder en anden på adressen sig — ny ejer eller nyt kort —
 *     afløser den nye aftale den gamle, når kortet er godkendt.
 *   - Tilmelding trækker INGEN penge. Første træk sker på den første
 *     trækdato efter tilmeldingen. Så kan en husstand, der allerede har
 *     betalt terminen på anden vis, ikke komme til at betale to gange.
 *   - Samme husstand trækkes aldrig to gange for samme termin. Et afvist kort
 *     prøves op til KONTINGENT_FORSOEG gange med KONTINGENT_PAUSE_DAGE
 *     dages mellemrum; derefter får medlemmet en mail.
 *   - Kontingentets størrelse og trækdatoen retter bestyrelsen på admin.php.
 *   - Betaler en husstand via bank, registrerer kassereren det på admin.php
 *     (metode 'bank') for hele året eller én termin. Så tæller det som
 *     betalt, og kortet trækkes ikke for det.
 */

require_once __DIR__ . '/quickpay.php';
require_once __DIR__ . '/admin.php';

/** Antal forsøg pr. husstand pr. år, før vi giver op og skriver til medlemmet. */
const KONTINGENT_FORSOEG = 3;

/** Dage mellem to forsøg på et afvist kort. */
const KONTINGENT_PAUSE_DAGE = 3;

/**
 * Første år, kontingentet trækkes på kort. Årene før er overgangsår: her
 * regnes alle husstande som betalt på admin.php (kontingentet er opkrævet
 * på den gamle måde), og gul/rød bruges først fra dette år.
 */
const KONTINGENT_FOERSTE_KORTAAR = 2027;

/** Dage over betalingsfristen (trækdatoen), før en ubetalt husstand bliver gul og rød på admin.php. */
const KONTINGENT_GUL_DAGE = 14;
const KONTINGENT_ROED_DAGE = 21;

/** Trækdatoen for første termin, hvis bestyrelsen ikke har valgt en (måned-dag). */
const KONTINGENT_STANDARD_DATO = '03-01';

/** Antal træk om året. 2 = halvårligt (med seks måneders mellemrum). */
const KONTINGENT_TERMINER = 2;

// ---------------------------------------------------------------------------
// Indstillinger
// ---------------------------------------------------------------------------

function kontingent_indstilling(PDO $pdo, string $noegle, string $standard = ''): string
{
    $stmt = $pdo->prepare('SELECT vaerdi FROM indstillinger WHERE noegle = :n');
    $stmt->execute([':n' => $noegle]);
    $v = $stmt->fetchColumn();

    return $v === false ? $standard : (string)$v;
}

function kontingent_gem_indstilling(PDO $pdo, string $noegle, string $vaerdi, string $hvem): void
{
    $pdo->prepare(
        'INSERT INTO indstillinger (noegle, vaerdi, updated_by) VALUES (:n, :v, :h)
         ON DUPLICATE KEY UPDATE vaerdi = VALUES(vaerdi), updated_by = VALUES(updated_by)'
    )->execute([':n' => $noegle, ':v' => $vaerdi, ':h' => $hvem]);
}

/** Årets kontingent i øre. 0 = ikke sat, og så kan ingen tilmelde sig. */
function kontingent_beloeb(PDO $pdo): int
{
    return max(0, (int)kontingent_indstilling($pdo, 'kontingent_beloeb', '0'));
}

/** Husstandens eget kontingent i øre, eller null, hvis den følger foreningens. */
function kontingent_eget_beloeb(PDO $pdo, string $husstand): ?int
{
    $stmt = $pdo->prepare('SELECT beloeb FROM kontingent_husstand WHERE husstand = :h');
    $stmt->execute([':h' => $husstand]);
    $v = $stmt->fetchColumn();

    return $v === false ? null : (int)$v;
}

/**
 * Det, husstanden skal betale om året, i øre: dens eget beløb, hvis
 * bestyrelsen har sat et under Ret — ellers foreningens.
 */
function kontingent_beloeb_hus(PDO $pdo, string $husstand): int
{
    return kontingent_eget_beloeb($pdo, $husstand) ?? kontingent_beloeb($pdo);
}

/**
 * Sætter husstandens eget kontingent. Er det det samme som foreningens
 * (eller null), slettes det, så husstanden følger foreningens igen — også
 * hvis foreningens beløb ændres senere.
 */
function kontingent_saet_beloeb_hus(PDO $pdo, array $hus, ?int $beloeb, string $hvem): void
{
    if ($beloeb === null || $beloeb === kontingent_beloeb($pdo)) {
        $pdo->prepare('DELETE FROM kontingent_husstand WHERE husstand = :h')->execute([':h' => $hus['noegle']]);

        return;
    }

    $pdo->prepare(
        'INSERT INTO kontingent_husstand (husstand, adresse, beloeb, updated_by) VALUES (:h, :a, :b, :u)
         ON DUPLICATE KEY UPDATE adresse = VALUES(adresse), beloeb = VALUES(beloeb), updated_by = VALUES(updated_by)'
    )->execute([':h' => $hus['noegle'], ':a' => $hus['adresse'], ':b' => $beloeb, ':u' => mb_substr($hvem, 0, 255)]);
}

/** Alle beløb, en husstand kan skulle betale — til at genkende kontingent i banken. */
function kontingent_alle_beloeb(PDO $pdo): array
{
    $ud = array_map('intval', $pdo->query('SELECT DISTINCT beloeb FROM kontingent_husstand')->fetchAll(PDO::FETCH_COLUMN));
    $ud[] = kontingent_beloeb($pdo);

    // Et halvt års kontingent (én termin) kan også komme ind via banken.
    foreach ($ud as $b) {
        for ($t = 1; $t <= KONTINGENT_TERMINER; $t++) {
            $ud[] = kontingent_termin_beloeb($b, $t);
        }
    }

    return array_values(array_unique(array_filter($ud, static fn($b) => $b > 0)));
}

/**
 * Beløbet for én termin af et årskontingent, i øre. Går det ikke op, får
 * termin 1 de overskydende øre, så terminerne tilsammen giver årets beløb.
 */
function kontingent_termin_beloeb(int $aarsbeloeb, int $termin): int
{
    $del = intdiv($aarsbeloeb, KONTINGENT_TERMINER);

    return $termin === 1 ? $aarsbeloeb - $del * (KONTINGENT_TERMINER - 1) : $del;
}

/** "1. halvår 2027", "2. halvår 2027" — termin 0 er hele året: "hele 2027". */
function kontingent_termin_navn(int $termin, ?int $aar = null): string
{
    if ($termin === 0) {
        return $aar !== null ? 'hele ' . $aar : 'hele året';
    }

    $navn = $termin . '. ' . (KONTINGENT_TERMINER === 2 ? 'halvår' : 'termin');

    return $aar !== null ? $navn . ' ' . $aar : $navn;
}

/**
 * Terminernes trækdatoer som termin => "MM-DD", i kalenderens rækkefølge.
 * Første termin er bestyrelsens trækdato; de næste ligger 12/N måneder
 * efter hinanden. Falder en dato ind i næste kalenderår, rykkes den frem
 * i det samme år (fx 1. november → også 1. maj), så et år altid er ét
 * kalenderår.
 */
function kontingent_terminer(PDO $pdo): array
{
    [$m, $d] = array_map('intval', explode('-', kontingent_traekdato($pdo)));
    $maaneder = [];

    for ($i = 0; $i < KONTINGENT_TERMINER; $i++) {
        $maaneder[] = ($m - 1 + intdiv(12 * $i, KONTINGENT_TERMINER)) % 12 + 1;
    }

    sort($maaneder);
    $ud = [];

    foreach ($maaneder as $i => $mm) {
        $ud[$i + 1] = sprintf('%02d-%02d', $mm, $d);
    }

    return $ud;
}

/** Terminernes trækdage i et år som termin => "ÅÅÅÅ-MM-DD". */
function kontingent_termindage(PDO $pdo, int $aar): array
{
    $ud = [];

    foreach (kontingent_terminer($pdo) as $t => $mmdd) {
        $ud[$t] = kontingent_dag($aar, $mmdd);
    }

    return $ud;
}

/** "MM-DD" i et bestemt år som "ÅÅÅÅ-MM-DD". 31. i en kort måned bliver den sidste dag. */
function kontingent_dag(int $aar, string $mmdd): string
{
    [$m, $d] = array_map('intval', explode('-', $mmdd));
    $d = min($d, (int)date('t', mktime(0, 0, 0, $m, 1, $aar)));

    return sprintf('%04d-%02d-%02d', $aar, $m, $d);
}

/** "1. marts og 1. september" */
function kontingent_traekdatoer_tekst(PDO $pdo): string
{
    $maaneder = ['', 'januar', 'februar', 'marts', 'april', 'maj', 'juni', 'juli',
                 'august', 'september', 'oktober', 'november', 'december'];
    $dele = [];

    foreach (kontingent_terminer($pdo) as $mmdd) {
        [$m, $d] = array_map('intval', explode('-', $mmdd));
        $dele[] = $d . '. ' . $maaneder[$m];
    }

    $sidste = array_pop($dele);

    return $dele ? implode(', ', $dele) . ' og ' . $sidste : (string)$sidste;
}

/**
 * Første trækdag (som [år, termin, "ÅÅÅÅ-MM-DD"]), der ligger efter $efter
 * — eller på den, hvis $medDagen. Bruges til "næste træk".
 */
function kontingent_traek_efter(PDO $pdo, string $efter, bool $medDagen = true): array
{
    $aar = (int)substr($efter, 0, 4);

    for ($a = $aar; $a <= $aar + 1; $a++) {
        foreach (kontingent_termindage($pdo, $a) as $t => $dag) {
            if ($medDagen ? $dag >= $efter : $dag > $efter) {
                return [$a, $t, $dag];
            }
        }
    }

    return [$aar + 1, 1, kontingent_dag($aar + 1, kontingent_terminer($pdo)[1])];
}

/** Trækdatoen for første termin som "MM-DD". */
function kontingent_traekdato(PDO $pdo): string
{
    $d = kontingent_indstilling($pdo, 'kontingent_traekdato', KONTINGENT_STANDARD_DATO);

    return preg_match('/^(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])$/', $d) ? $d : KONTINGENT_STANDARD_DATO;
}

/** Næste trækdag fra i dag (i dag tæller med), uanset termin. */
function kontingent_naeste_traekdag(PDO $pdo): string
{
    return kontingent_traek_efter($pdo, date('Y-m-d'))[2];
}

/** 125000 øre → "1.250,00 kr." */
function kontingent_kr(int $oere): string
{
    return number_format($oere / 100, 2, ',', '.') . ' kr.';
}

/** "1. marts 2027" */
function kontingent_dato(string $dato): string
{
    $t = strtotime($dato);
    $maaneder = ['', 'januar', 'februar', 'marts', 'april', 'maj', 'juni', 'juli',
                 'august', 'september', 'oktober', 'november', 'december'];

    return $t ? (int)date('j', $t) . '. ' . $maaneder[(int)date('n', $t)] . ' ' . date('Y', $t) : $dato;
}

// ---------------------------------------------------------------------------
// Opslag
// ---------------------------------------------------------------------------

/** Husstanden, den loggede bruger hører til (ud fra users.address), eller null. */
function kontingent_husstand_for_bruger(PDO $pdo, int $userId): ?array
{
    $stmt = $pdo->prepare('SELECT address FROM users WHERE id = :id');
    $stmt->execute([':id' => $userId]);
    $adresse = trim((string)$stmt->fetchColumn());

    return $adresse !== '' ? admin_hus($pdo, $adresse) : null;
}

/** Husstandens aktive aftale, eller null. */
function kontingent_aktiv_aftale(PDO $pdo, string $husstand): ?array
{
    $stmt = $pdo->prepare(
        "SELECT * FROM kontingent_aftale WHERE husstand = :h AND status = 'aktiv'
          ORDER BY aktiv_at DESC LIMIT 1"
    );
    $stmt->execute([':h' => $husstand]);

    return $stmt->fetch() ?: null;
}

/** Husstandens betalinger, nyeste først. */
function kontingent_betalinger(PDO $pdo, string $husstand): array
{
    $stmt = $pdo->prepare('SELECT * FROM kontingent_betaling WHERE husstand = :h ORDER BY aar DESC, id DESC');
    $stmt->execute([':h' => $husstand]);

    return $stmt->fetchAll();
}

/** Er terminen betalt for husstanden (med kort eller via bank, alene eller som hele året)? */
function kontingent_betalt(PDO $pdo, string $husstand, int $aar, int $termin): bool
{
    $stmt = $pdo->prepare(
        "SELECT 1 FROM kontingent_betaling
          WHERE husstand = :h AND aar = :a AND status = 'betalt' AND termin IN (0, :t) LIMIT 1"
    );
    $stmt->execute([':h' => $husstand, ':a' => $aar, ':t' => $termin]);

    return (bool)$stmt->fetchColumn();
}

// ---------------------------------------------------------------------------
// Årets status pr. husstand (boksen på admin.php og på Ret-siden)
// ---------------------------------------------------------------------------

/**
 * Det, der skal til for at regne status for alle husstande: hvilke
 * terminer hver husstand har betalt i år, hvem har et aktivt kort, og
 * årets trækdage. Hentes én gang pr. forespørgsel.
 */
function kontingent_statusdata(PDO $pdo): array
{
    static $cache = null;

    if ($cache !== null) {
        return $cache;
    }

    $aar = (int)date('Y');
    $stmt = $pdo->prepare(
        "SELECT husstand, termin, metode, afgjort_at FROM kontingent_betaling
          WHERE aar = :aar AND status = 'betalt' ORDER BY id"
    );
    $stmt->execute([':aar' => $aar]);
    $betalt = [];

    foreach ($stmt->fetchAll() as $r) {
        $betalt[$r['husstand']][(int)$r['termin']] = $r;
    }

    return $cache = [
        'aar' => $aar,
        'betalt' => $betalt,
        'kort' => array_fill_keys(
            $pdo->query("SELECT husstand FROM kontingent_aftale WHERE status = 'aktiv'")->fetchAll(PDO::FETCH_COLUMN),
            true
        ),
        'terminer' => kontingent_termindage($pdo, $aar),
        'i_dag' => date('Y-m-d'),
    ];
}

/**
 * Husstandens kontingentstatus for i år som [klasse, tekst, forklaring]:
 *   ok    grøn   hele året betalt, eller alle terminer, der er forfaldet
 *               (i overgangsår: alle)
 *   kort  blå    kort tilmeldt, terminen ikke trukket endnu, under 14 dage over fristen
 *   nej   grå    ikke betalt, under 14 dage over fristen
 *   gul          ikke betalt, 14–20 dage over fristen
 *   roed         ikke betalt, 21 dage eller mere over fristen
 *
 * Fristen er den første ubetalte termins trækdato. $data kommer fra
 * kontingent_statusdata().
 */
function kontingent_status(array $data, string $husstand): array
{
    $aar = $data['aar'];
    $betalt = $data['betalt'][$husstand] ?? [];
    $kort = isset($data['kort'][$husstand]);
    $dato = static fn(string $d): string => date('d-m-Y', strtotime($d));
    $hvordan = static fn(array $b): string => ($b['metode'] === 'bank' ? 'via bank' : 'med kort')
        . ($b['afgjort_at'] ? ' ' . date('d-m-Y', strtotime((string)$b['afgjort_at'])) : '');

    if (isset($betalt[0])) {
        return ['ok', 'Betalt', 'Kontingent for hele ' . $aar . ' betalt ' . $hvordan($betalt[0])];
    }

    // Første termin, der ikke er betalt, og de terminer, der er.
    $aaben = null;
    $dele = [];

    foreach ($data['terminer'] as $t => $dag) {
        if (isset($betalt[$t])) {
            $dele[] = kontingent_termin_navn($t) . ' betalt ' . $hvordan($betalt[$t]);
        } elseif ($aaben === null) {
            $aaben = $t;
        }
    }

    if ($aaben === null) {
        return ['ok', 'Betalt', 'Kontingent ' . $aar . ': ' . implode(', ', $dele)];
    }

    // Overgangsår: alle regnes som betalt — kontingentet er opkrævet på
    // den gamle måde. Gul og rød bruges først fra KONTINGENT_FOERSTE_KORTAAR.
    if ($aar < KONTINGENT_FOERSTE_KORTAAR) {
        return ['ok', 'Betalt', $aar . ' er overgangsår og regnes som betalt'
            . ($kort ? '. Kort tilmeldt — første træk ' . KONTINGENT_FOERSTE_KORTAAR . '.' : '.')];
    }

    $fristDag = $data['terminer'][$aaben];
    $over = (int)floor((strtotime($data['i_dag']) - strtotime($fristDag)) / 86400);
    $navn = kontingent_termin_navn($aaben, $aar);
    $foer = $dele ? implode(', ', $dele) . '. ' : '';

    // Betalt alt, der er forfaldet — næste termin er ikke nået endnu.
    if ($over < 0 && $dele !== []) {
        return ['ok', 'Betalt', $foer . ucfirst($navn) . ($kort ? ' trækkes ' : ' forfalder ') . $dato($fristDag) . '.'];
    }

    $frist = $foer . 'Betalingsfrist for ' . $navn . ' ' . $dato($fristDag);

    if ($over >= KONTINGENT_ROED_DAGE) {
        return ['roed', 'Ikke betalt', $frist . ' — ' . $over . ' dage over'];
    }

    if ($over >= KONTINGENT_GUL_DAGE) {
        return ['gul', 'Ikke betalt', $frist . ' — ' . $over . ' dage over'];
    }

    return $kort
        ? ['kort', 'Kort tilmeldt', $foer . 'Kortet trækkes for ' . $navn . ' ' . $dato($fristDag) . ($over >= 0 ? ' (trækkes nu)' : '')]
        : ['nej', 'Ikke betalt', $frist . ($over >= 0 ? ' — ' . $over . ' dage over' : '')];
}

// ---------------------------------------------------------------------------
// Tilmelding
// ---------------------------------------------------------------------------

/**
 * Opretter en kortaftale hos QuickPay og returnerer adressen på
 * betalingsvinduet, hvor medlemmet skriver sit kort. Der trækkes intet nu.
 * $betingelser er versionen af de betingelser, medlemmet har accepteret
 * (BETINGELSER_VERSION i includes/betingelser.php).
 *
 * Returnerer ['ok' => bool, 'url' => string, 'fejl' => string].
 */
function kontingent_tilmeld(PDO $pdo, array $hus, array $bruger, string $base, string $betingelser): array
{
    $beloeb = kontingent_beloeb_hus($pdo, $hus['noegle']);

    if (!qp_klar()) {
        return ['ok' => false, 'url' => '', 'fejl' => 'Kortbetaling er ikke sat op endnu.'];
    }

    if ($beloeb <= 0) {
        return ['ok' => false, 'url' => '', 'fejl' => 'Bestyrelsen har ikke sat kontingentets størrelse endnu.'];
    }

    // Medlemmet har sat flueben i betingelserne (tjekket på kontingent.php).
    // Hvornår og hvilken version gemmes, så foreningen kan vise samtykket,
    // hvis et træk bliver bestridt.
    $pdo->prepare(
        'INSERT INTO kontingent_aftale (husstand, adresse, user_id, navn, mail, betingelser_at, betingelser_version)
         VALUES (:h, :a, :u, :n, :m, NOW(), :v)'
    )->execute([
        ':h' => $hus['noegle'], ':a' => $hus['adresse'], ':u' => (int)$bruger['id'],
        ':n' => (string)$bruger['display_name'], ':m' => (string)$bruger['username'],
        ':v' => $betingelser,
    ]);
    $id = (int)$pdo->lastInsertId();
    $ordre = kontingent_ordre_aftale($id);

    $sub = qp_kald('POST', '/subscriptions', [
        'order_id' => $ordre,
        'currency' => 'DKK',
        'description' => 'Kontingent Hesselbjerg Nord — ' . $hus['adresse'],
    ]);

    if (!$sub['ok'] || empty($sub['data']['id'])) {
        error_log('kontingent_tilmeld: ' . $sub['fejl']);

        return ['ok' => false, 'url' => '', 'fejl' => 'QuickPay kunne ikke oprette aftalen. Prøv igen om lidt.'];
    }

    $qpId = (int)$sub['data']['id'];
    $pdo->prepare('UPDATE kontingent_aftale SET qp_id = :q WHERE id = :id')->execute([':q' => $qpId, ':id' => $id]);

    $link = qp_kald('PUT', '/subscriptions/' . $qpId . '/link', [
        // Beløbet for ét træk (en termin) — det, kortet godkendes til.
        'amount' => kontingent_termin_beloeb($beloeb, 1),
        'language' => 'da',
        'continue_url' => $base . '/kontingent.php?retur=ok',
        'cancel_url' => $base . '/kontingent.php?retur=annulleret',
        'callback_url' => $base . '/kontingent-callback.php',
    ]);

    if (!$link['ok'] || empty($link['data']['url'])) {
        error_log('kontingent_tilmeld link: ' . $link['fejl']);

        return ['ok' => false, 'url' => '', 'fejl' => 'QuickPay kunne ikke åbne betalingsvinduet. Prøv igen om lidt.'];
    }

    return ['ok' => true, 'url' => (string)$link['data']['url'], 'fejl' => ''];
}

function kontingent_ordre_aftale(int $id): string
{
    return 'hbnA' . str_pad((string)$id, 6, '0', STR_PAD_LEFT);
}

function kontingent_ordre_betaling(int $id): string
{
    return 'hbnB' . str_pad((string)$id, 7, '0', STR_PAD_LEFT);
}

// ---------------------------------------------------------------------------
// Svar fra QuickPay (callback og opslag)
// ---------------------------------------------------------------------------

/**
 * Tager imod et abonnement fra QuickPay (callback eller GET). Er kortet
 * godkendt, bliver aftalen aktiv, og en tidligere aftale på husstanden
 * afløses og lukkes hos QuickPay.
 */
function kontingent_opdater_aftale(PDO $pdo, array $sub): void
{
    $qpId = (int)($sub['id'] ?? 0);
    $stmt = $pdo->prepare('SELECT * FROM kontingent_aftale WHERE qp_id = :q LIMIT 1');
    $stmt->execute([':q' => $qpId]);
    $aftale = $stmt->fetch();

    // Kortet er godkendt, når QuickPay melder accepted = true (state er så
    // 'active'). Begge tjekkes, hvis det ene felt skulle mangle.
    $godkendt = !empty($sub['accepted']) || ($sub['state'] ?? '') === 'active';

    if (!$aftale || $aftale['status'] !== 'oprettet' || !$godkendt) {
        // Kortet skiftes ikke her, men brugeren kan have tilføjet et nyt på
        // samme aftale. Opdatér kun teksten.
        if ($aftale && $aftale['status'] === 'aktiv' && qp_kort_tekst($sub) !== '') {
            $pdo->prepare('UPDATE kontingent_aftale SET kort = :k WHERE id = :id')
                ->execute([':k' => qp_kort_tekst($sub), ':id' => (int)$aftale['id']]);
        }

        return;
    }

    $pdo->prepare(
        "UPDATE kontingent_aftale
            SET status = 'aktiv', aktiv_at = NOW(), kort = :k, test = :t
          WHERE id = :id AND status = 'oprettet'"
    )->execute([
        ':k' => qp_kort_tekst($sub),
        ':t' => !empty($sub['test_mode']) ? 1 : 0,
        ':id' => (int)$aftale['id'],
    ]);

    // Andre aktive aftaler på husstanden (gammelt kort, tidligere ejer).
    $gamle = $pdo->prepare(
        "SELECT * FROM kontingent_aftale WHERE husstand = :h AND status = 'aktiv' AND id <> :id"
    );
    $gamle->execute([':h' => $aftale['husstand'], ':id' => (int)$aftale['id']]);

    foreach ($gamle->fetchAll() as $g) {
        kontingent_luk_aftale($pdo, $g, 'erstattet', 'ny tilmelding');
    }
}

/**
 * Tager imod en betaling fra QuickPay (callback eller GET) og afgør, om
 * den er betalt, afvist eller stadig i gang. Sender kvittering ved betaling.
 */
function kontingent_opdater_betaling(PDO $pdo, array $betaling): void
{
    $qpId = (int)($betaling['id'] ?? 0);
    $stmt = $pdo->prepare('SELECT * FROM kontingent_betaling WHERE qp_id = :q LIMIT 1');
    $stmt->execute([':q' => $qpId]);
    $raekke = $stmt->fetch();

    if (!$raekke) {
        // Kan være første callback, før vi nåede at gemme id'et: find på ordrenummeret.
        $ordre = (string)($betaling['order_id'] ?? '');

        if (!preg_match('/^hbnB0*(\d+)$/', $ordre, $m)) {
            return;
        }

        $stmt = $pdo->prepare('SELECT * FROM kontingent_betaling WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => (int)$m[1]]);
        $raekke = $stmt->fetch();

        if (!$raekke) {
            return;
        }

        $pdo->prepare('UPDATE kontingent_betaling SET qp_id = :q WHERE id = :id AND qp_id IS NULL')
            ->execute([':q' => $qpId, ':id' => (int)$raekke['id']]);
    }

    if ($raekke['status'] !== 'afventer') {
        return;
    }

    $op = qp_sidste_operation($betaling);
    $state = (string)($betaling['state'] ?? '');
    $godkendt = (string)($op['qp_status_code'] ?? '') === '20000';
    $iGang = !empty($op['pending']);

    if ($state === 'processed' || (!empty($betaling['accepted']) && ($op['type'] ?? '') === 'capture' && $godkendt && !$iGang)) {
        $pdo->prepare(
            "UPDATE kontingent_betaling SET status = 'betalt', afgjort_at = NOW(), test = :t
              WHERE id = :id AND status = 'afventer'"
        )->execute([':t' => !empty($betaling['test_mode']) ? 1 : 0, ':id' => (int)$raekke['id']]);

        kontingent_send_kvittering($pdo, (int)$raekke['id']);

        return;
    }

    if ($state === 'rejected' || ($op !== [] && !$iGang && !$godkendt)) {
        $fejl = trim((string)($op['aq_status_msg'] ?? '') ?: (string)($op['qp_status_msg'] ?? 'Afvist'));
        $pdo->prepare(
            "UPDATE kontingent_betaling SET status = 'afvist', afgjort_at = NOW(), fejl = :f
              WHERE id = :id AND status = 'afventer'"
        )->execute([':f' => mb_substr($fejl, 0, 255), ':id' => (int)$raekke['id']]);

        kontingent_maaske_skriv_om_afvist($pdo, $raekke);
    }
}

// ---------------------------------------------------------------------------
// Afmelding
// ---------------------------------------------------------------------------

/** Lukker en aftale hos QuickPay og hos os. $status er 'afmeldt' eller 'erstattet'. */
function kontingent_luk_aftale(PDO $pdo, array $aftale, string $status, string $hvem): bool
{
    if (!empty($aftale['qp_id'])) {
        $svar = qp_kald('POST', '/subscriptions/' . (int)$aftale['qp_id'] . '/cancel');

        // 404/409: findes ikke længere eller er allerede lukket hos QuickPay.
        if (!$svar['ok'] && !in_array($svar['status'], [404, 409], true)) {
            error_log('kontingent_luk_aftale: ' . $svar['fejl']);

            return false;
        }
    }

    $pdo->prepare(
        'UPDATE kontingent_aftale SET status = :s, afmeldt_at = NOW(), afmeldt_af = :h WHERE id = :id'
    )->execute([':s' => $status, ':h' => mb_substr($hvem, 0, 255), ':id' => (int)$aftale['id']]);

    return true;
}

// ---------------------------------------------------------------------------
// Det halvårlige træk
// ---------------------------------------------------------------------------

/**
 * Kører hver morgen:
 *   1. Slår betalinger op, der har ventet over 15 minutter på svar.
 *   2. For hver af årets terminer, hvis trækdag er nået: trækker terminens
 *      beløb på hver aktiv aftale, der var aktiv før trækdagen, og hvor
 *      husstanden ikke allerede har betalt terminen (eller hele året) eller
 *      har en betaling i gang for den.
 *
 * Returnerer en opsummering til loggen i GitHub Actions.
 */
function kontingent_koersel(PDO $pdo, string $base): array
{
    $ud = ['opdateret' => 0, 'trukket' => 0, 'fejl' => 0, 'aar' => null, 'besked' => ''];

    if (!qp_klar()) {
        $ud['besked'] = 'QuickPay er ikke sat op.';

        return $ud;
    }

    // 1. Svar, vi ikke har fået callback på.
    $venter = $pdo->query(
        "SELECT * FROM kontingent_betaling WHERE status = 'afventer' AND qp_id IS NOT NULL
            AND created_at < NOW() - INTERVAL 15 MINUTE"
    )->fetchAll();

    foreach ($venter as $b) {
        $svar = qp_kald('GET', '/payments/' . (int)$b['qp_id']);

        if ($svar['ok']) {
            kontingent_opdater_betaling($pdo, $svar['data']);
            $ud['opdateret']++;
        }
    }

    // 2. Terminer, hvis trækdag er nået i år.
    $aar = (int)date('Y');
    $ud['aar'] = $aar;
    $naaet = array_filter(kontingent_termindage($pdo, $aar), static fn(string $d): bool => $d <= date('Y-m-d'));

    if ($naaet === []) {
        $ud['besked'] = 'Første trækdag (' . kontingent_termindage($pdo, $aar)[1] . ') er ikke nået.';

        return $ud;
    }

    $aftaler = $pdo->query("SELECT * FROM kontingent_aftale WHERE status = 'aktiv' ORDER BY id")->fetchAll();

    foreach ($naaet as $termin => $traekdag) {
        foreach ($aftaler as $a) {
            // Tilmeldt efter trækdagen: først næste termin — medmindre
            // husstanden allerede var i gang med terminen (fx skiftede kort
            // efter et afvist træk).
            if ($a['aktiv_at'] >= $traekdag . ' 00:00:00' && !kontingent_har_forsoeg($pdo, $a['husstand'], $aar, $termin)) {
                continue;
            }

            if (!kontingent_skal_traekkes($pdo, $a, $aar, $termin)) {
                continue;
            }

            // Husstandens eget beløb, hvis bestyrelsen har sat et — ellers
            // foreningens. Er det 0 (ikke sat), trækkes der intet.
            $beloeb = kontingent_termin_beloeb(kontingent_beloeb_hus($pdo, $a['husstand']), $termin);

            if ($beloeb <= 0) {
                continue;
            }

            $svar = kontingent_traek($pdo, $a, $aar, $termin, $beloeb, $base);
            $svar ? $ud['trukket']++ : $ud['fejl']++;
        }
    }

    $ud['besked'] = 'Færdig.';

    return $ud;
}

/** Har husstanden et træk (uanset udfald) for terminen? */
function kontingent_har_forsoeg(PDO $pdo, string $husstand, int $aar, int $termin): bool
{
    $stmt = $pdo->prepare('SELECT 1 FROM kontingent_betaling WHERE husstand = :h AND aar = :a AND termin = :t LIMIT 1');
    $stmt->execute([':h' => $husstand, ':a' => $aar, ':t' => $termin]);

    return (bool)$stmt->fetchColumn();
}

/**
 * Skal aftalen trækkes for terminen nu? Nej, hvis husstanden har betalt
 * terminen eller hele året, har et træk i gang for den, eller hvis netop
 * dette kort er afvist KONTINGENT_FORSOEG gange for terminen (et nyt kort
 * starter forfra).
 */
function kontingent_skal_traekkes(PDO $pdo, array $aftale, int $aar, int $termin): bool
{
    $stmt = $pdo->prepare(
        "SELECT
            SUM(status IN ('betalt', 'afventer')) AS faerdig,
            SUM(status = 'afvist' AND aftale_id = :id AND termin = :t1) AS afvist,
            MAX(CASE WHEN status = 'afvist' AND aftale_id = :id2 AND termin = :t2 THEN afgjort_at END)
                > NOW() - INTERVAL " . KONTINGENT_PAUSE_DAGE . " DAY AS for_tidligt
           FROM kontingent_betaling WHERE husstand = :h AND aar = :a AND termin IN (0, :t3)"
    );
    $stmt->execute([
        ':id' => (int)$aftale['id'], ':id2' => (int)$aftale['id'], ':h' => $aftale['husstand'], ':a' => $aar,
        ':t1' => $termin, ':t2' => $termin, ':t3' => $termin,
    ]);
    $r = $stmt->fetch() ?: [];

    return (int)($r['faerdig'] ?? 0) === 0
        && (int)($r['afvist'] ?? 0) < KONTINGENT_FORSOEG
        && !(int)($r['for_tidligt'] ?? 0);
}

/** Trækker én termins kontingent på en aftale. Returnerer true, hvis QuickPay tog imod. */
function kontingent_traek(PDO $pdo, array $aftale, int $aar, int $termin, int $beloeb, string $base): bool
{
    $pdo->prepare(
        'INSERT INTO kontingent_betaling (aftale_id, husstand, adresse, aar, termin, beloeb, test)
         VALUES (:a, :h, :adr, :aar, :t, :b, :test)'
    )->execute([
        ':a' => (int)$aftale['id'], ':h' => $aftale['husstand'], ':adr' => $aftale['adresse'], ':aar' => $aar,
        ':t' => $termin, ':b' => $beloeb, ':test' => (int)$aftale['test'],
    ]);
    $id = (int)$pdo->lastInsertId();

    $svar = qp_kald('POST', '/subscriptions/' . (int)$aftale['qp_id'] . '/recurring', [
        'amount' => $beloeb,
        'order_id' => kontingent_ordre_betaling($id),
        'auto_capture' => true,
        // Ikke 'description': den er kun dokumenteret på /subscriptions, og
        // et ukendt felt kan give 400. Adressen står på selve abonnementet.
    ], ['QuickPay-Callback-Url: ' . $base . '/kontingent-callback.php']);

    if (!$svar['ok'] || empty($svar['data']['id'])) {
        $pdo->prepare(
            "UPDATE kontingent_betaling SET status = 'afvist', afgjort_at = NOW(), fejl = :f WHERE id = :id"
        )->execute([':f' => mb_substr($svar['fejl'], 0, 255), ':id' => $id]);

        kontingent_maaske_skriv_om_afvist($pdo, [
            'id' => $id, 'husstand' => $aftale['husstand'], 'aar' => $aar, 'termin' => $termin, 'aftale_id' => $aftale['id'],
        ]);

        return false;
    }

    $pdo->prepare('UPDATE kontingent_betaling SET qp_id = :q WHERE id = :id')
        ->execute([':q' => (int)$svar['data']['id'], ':id' => $id]);

    // Svaret kan allerede være afgjort.
    kontingent_opdater_betaling($pdo, $svar['data']);

    return true;
}

// ---------------------------------------------------------------------------
// Betaling via bank (registreret af kassereren)
// ---------------------------------------------------------------------------

/**
 * Registrerer, at husstanden har betalt via bank — for hele året ($termin
 * 0) eller én termin. Afvises, hvis det allerede er betalt, eller et
 * korttræk er i gang — så kunne husstanden ende med at betale to gange.
 *
 * Returnerer ['ok' => bool, 'fejl' => string].
 */
function kontingent_registrer_bank(PDO $pdo, array $hus, int $aar, int $termin, int $beloeb, string $hvem): array
{
    if ($beloeb <= 0) {
        return ['ok' => false, 'fejl' => 'Skriv det beløb, der er betalt.'];
    }

    if ($termin < 0 || $termin > KONTINGENT_TERMINER) {
        return ['ok' => false, 'fejl' => 'Vælg, hvad der er betalt for.'];
    }

    // Hele året støder mod alt i året; en termin mod sig selv og hele året.
    $stmt = $pdo->prepare(
        "SELECT status, metode, termin FROM kontingent_betaling
          WHERE husstand = :h AND aar = :a AND status IN ('betalt', 'afventer')
            AND (:t1 = 0 OR termin IN (0, :t2))
          ORDER BY status = 'betalt' DESC LIMIT 1"
    );
    $stmt->execute([':h' => $hus['noegle'], ':a' => $aar, ':t1' => $termin, ':t2' => $termin]);
    $findes = $stmt->fetch();

    if ($findes && $findes['status'] === 'betalt') {
        return ['ok' => false, 'fejl' => $hus['adresse'] . ' har allerede betalt for '
            . kontingent_termin_navn((int)$findes['termin'], $aar)
            . ($findes['metode'] === 'kort' ? ' med kort.' : ' (registreret før).')];
    }

    if ($findes) {
        return ['ok' => false, 'fejl' => 'Kortet for ' . $hus['adresse'] . ' er ved at blive trukket for '
            . kontingent_termin_navn((int)$findes['termin'], $aar) . '. Vent, til trækket er afgjort.'];
    }

    $pdo->prepare(
        "INSERT INTO kontingent_betaling
            (aftale_id, husstand, adresse, aar, termin, beloeb, metode, status, afgjort_at, registreret_af)
         VALUES (NULL, :h, :adr, :a, :t, :b, 'bank', 'betalt', NOW(), :hvem)"
    )->execute([
        ':h' => $hus['noegle'], ':adr' => $hus['adresse'], ':a' => $aar, ':t' => $termin, ':b' => $beloeb,
        ':hvem' => mb_substr($hvem, 0, 255),
    ]);

    return ['ok' => true, 'fejl' => ''];
}

/**
 * Fjerner en bankbetaling, der er registreret ved en fejl. Kortbetalinger
 * røres aldrig. Med $husstand kun, hvis betalingen hører til den husstand.
 */
function kontingent_slet_bank(PDO $pdo, int $id, ?string $husstand = null): ?array
{
    $stmt = $pdo->prepare("SELECT * FROM kontingent_betaling WHERE id = :id AND metode = 'bank'");
    $stmt->execute([':id' => $id]);
    $b = $stmt->fetch();

    if (!$b || ($husstand !== null && $b['husstand'] !== $husstand)) {
        return null;
    }

    $pdo->prepare("DELETE FROM kontingent_betaling WHERE id = :id AND metode = 'bank'")->execute([':id' => $id]);

    return $b;
}

// ---------------------------------------------------------------------------
// Mails
// ---------------------------------------------------------------------------

/** Kvittering til den, der tilmeldte kortet. Sendes kun én gang. */
function kontingent_send_kvittering(PDO $pdo, int $betalingId): void
{
    $stmt = $pdo->prepare(
        'SELECT b.*, a.navn, a.mail, a.adresse, a.kort FROM kontingent_betaling b
           JOIN kontingent_aftale a ON a.id = b.aftale_id
          WHERE b.id = :id AND b.kvittering_sendt = 0'
    );
    $stmt->execute([':id' => $betalingId]);
    $b = $stmt->fetch();

    if (!$b || $b['mail'] === '') {
        return;
    }

    require_once __DIR__ . '/mail.php';

    $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    $hilsen = $b['navn'] !== '' ? 'Kære ' . $b['navn'] : 'Kære medlem';
    $beloeb = kontingent_kr((int)$b['beloeb']);
    $kort = $b['kort'] !== '' ? ' på ' . $b['kort'] : '';
    $link = admin_base_url() . '/kontingent.php';
    $periode = kontingent_termin_navn((int)$b['termin'], (int)$b['aar']);
    $emne = 'Kvittering: kontingent ' . $periode . ' — ' . $b['adresse'];

    $tekst = $hilsen . "\n\n"
        . 'Tak! Vi har trukket kontingentet for ' . $periode . ' for ' . $b['adresse']
        . ': ' . $beloeb . $kort . ".\n\n"
        . 'Ordrenummer: ' . kontingent_ordre_betaling((int)$b['id']) . "\n\n"
        . "Du kan se dine betalinger og afmelde kortet her:\n" . $link . "\n\n"
        . "Venlig hilsen\nBestyrelsen\nGrundejerforeningen Hesselbjerg Nord";

    $html = mail_brev_html($emne, $hilsen, [
        'Tak! Vi har trukket kontingentet for <b>' . $e($periode) . '</b> for <b>' . $e($b['adresse']) . '</b>.',
        '<span style="display:block;background:#eef6ee;border:1px solid #b9dcbf;border-radius:10px;padding:14px 16px;">'
            . '<b style="font-size:20px;">' . $e($beloeb) . '</b><br>'
            . $e(ltrim($kort . ' · ordre ' . kontingent_ordre_betaling((int)$b['id']), ' ·')) . '</span>',
    ], 'Se dine betalinger', $link, []);

    $svar = mail_send([$b['mail']], $emne, $tekst, $html, ['logo' => MAIL_LOGO]);

    if (($svar['ok'] ?? 0) > 0) {
        $pdo->prepare('UPDATE kontingent_betaling SET kvittering_sendt = 1 WHERE id = :id')
            ->execute([':id' => $betalingId]);
    }
}

/** Efter sidste afviste forsøg: bed medlemmet om at skifte kort. */
function kontingent_maaske_skriv_om_afvist(PDO $pdo, array $betaling): void
{
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM kontingent_betaling WHERE aftale_id = :id AND aar = :a AND termin = :t AND status = 'afvist'"
    );
    $stmt->execute([':id' => (int)$betaling['aftale_id'], ':a' => (int)$betaling['aar'], ':t' => (int)$betaling['termin']]);

    if ((int)$stmt->fetchColumn() < KONTINGENT_FORSOEG) {
        return;
    }

    $stmt = $pdo->prepare('SELECT * FROM kontingent_aftale WHERE id = :id');
    $stmt->execute([':id' => (int)$betaling['aftale_id']]);
    $a = $stmt->fetch();

    if (!$a || $a['mail'] === '') {
        return;
    }

    require_once __DIR__ . '/mail.php';

    $hilsen = $a['navn'] !== '' ? 'Kære ' . $a['navn'] : 'Kære medlem';
    $link = admin_base_url() . '/kontingent.php';
    $periode = kontingent_termin_navn((int)$betaling['termin'], (int)$betaling['aar']);
    $emne = 'Kontingentet for ' . $periode . ' kunne ikke trækkes';
    $kort = $a['kort'] !== '' ? $a['kort'] : 'dit kort';

    $tekst = $hilsen . "\n\n"
        . 'Vi har forsøgt at trække kontingentet for ' . $periode . ' for ' . $a['adresse']
        . ' på ' . $kort . ', men betalingen blev afvist ' . KONTINGENT_FORSOEG . " gange.\n\n"
        . "Log ind og skift kort her, så trækker vi igen:\n" . $link . "\n\n"
        . "Venlig hilsen\nBestyrelsen\nGrundejerforeningen Hesselbjerg Nord";

    $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    $html = mail_brev_html($emne, $hilsen, [
        'Vi har forsøgt at trække kontingentet for <b>' . $e($periode) . '</b> for <b>'
            . $e($a['adresse']) . '</b> på ' . $e($kort) . ', men betalingen blev afvist '
            . KONTINGENT_FORSOEG . ' gange.',
        'Log ind og skift kort, så trækker vi igen.',
    ], 'Skift kort', $link, []);

    mail_send([$a['mail']], $emne, $tekst, $html, ['logo' => MAIL_LOGO]);
}
