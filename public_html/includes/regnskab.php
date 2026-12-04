<?php
/**
 * Regnskab — foreningens kassebog (regnskabsprotokollen, vedtægternes § 5).
 *
 * En enkel kassebog, ikke dobbelt bogholderi: hver postering er én bevægelse
 * på én beholdning (fx Bank) med ét beløb og én konto i kontoplanen
 * (fx 2000 Vejvedligeholdelse). Regnskabsåret er kalenderåret (§ 10).
 *
 *   beløb   i øre, med fortegn: + penge ind på beholdningen, − penge ud
 *   konto   indtægt, udgift eller overførsel (overførsler tæller ikke i
 *           resultatet; de flytter kun penge mellem to beholdninger og
 *           bogføres derfor altid som et par med modsat fortegn)
 *
 * Posteringer kommer tre steder fra:
 *   manuel      kassereren skriver dem og vedhæfter bilag
 *   kontingent  kortbetalinger fra QuickPay bogføres af sig selv på
 *               beholdningen "Clearhaus (kortbetalinger)" — se
 *               regnskab_synk_kontingent(). Når Clearhaus udbetaler til
 *               banken, bogføres banklinjen som en overførsel derfra.
 *   bank        linjer fra bankens CSV-udtræk, som kassereren konterer
 *
 * Bankbetalinger af kontingent, som kassereren registrerer på admin.php,
 * bogføres IKKE af sig selv — de kommer med bankudtrækket, og ellers ville
 * de stå der to gange.
 *
 * Reglerne for sporbarhed: intet slettes. En forkert postering annulleres
 * (står stadig, men tæller ikke), og alt, der ændres, skrives i
 * regnskab_log. Et år, der er godkendt på generalforsamlingen, lukkes, og
 * så kan intet med dato i det år ændres.
 *
 * Alle i bestyrelsen kan se regnskabet. Kun bogholdere (users.bogholder =
 * 1, typisk kassereren) kan bogføre og rette.
 */

require_once __DIR__ . '/kontingent.php';

/** Bilag: højst så stort, og kun disse typer (MIME fra finfo => endelse). */
const REGNSKAB_BILAG_MAX = 10 * 1024 * 1024;
const REGNSKAB_BILAG_TYPER = [
    'application/pdf' => 'pdf',
    'image/jpeg' => 'jpg',
    'image/png' => 'png',
    'image/webp' => 'webp',
    'image/heic' => 'heic',
    'image/heif' => 'heic',
];

/** Bankudtræk: højst så stor en fil og så mange linjer pr. import. */
const REGNSKAB_CSV_MAX = 2 * 1024 * 1024;
const REGNSKAB_CSV_MAX_LINJER = 5000;

// ---------------------------------------------------------------------------
// Små hjælpere
// ---------------------------------------------------------------------------

/** 123456 øre → "1.234,56" (uden "kr.", til tabeller). Negativ med minus. */
function regnskab_kr(int $oere): string
{
    return ($oere < 0 ? '−' : '') . number_format(abs($oere) / 100, 2, ',', '.');
}

/**
 * Et beløb, som et menneske eller en bank skriver det, i øre — eller null.
 * Tager imod "1.234,56", "-1234,56", "1 234,56 kr.", "1234.56", "−50" og
 * "(50,00)". Komma er decimaltegn, medmindre der kun er punktum med to
 * cifre efter (engelsk format).
 */
function regnskab_parse_beloeb(string $tekst): ?int
{
    $t = trim(str_replace(["\u{2212}", "\u{00A0}", ' ', 'kr.', 'kr', 'DKK'], ['-', '', '', '', '', ''], $tekst));

    if ($t === '') {
        return null;
    }

    $negativ = false;

    if (preg_match('/^\((.*)\)$/', $t, $m)) {
        $negativ = true;
        $t = $m[1];
    }

    if (str_starts_with($t, '-')) {
        $negativ = !$negativ;
        $t = substr($t, 1);
    } elseif (str_starts_with($t, '+')) {
        $t = substr($t, 1);
    }

    if (str_ends_with($t, '-')) {
        $negativ = !$negativ;
        $t = substr($t, 0, -1);
    }

    if (preg_match('/^\d{1,3}(\.\d{3})*(,\d{1,2})?$/', $t) || preg_match('/^\d+(,\d{1,2})?$/', $t)) {
        $t = str_replace(['.', ','], ['', '.'], $t);   // dansk: 1.234,56
    } elseif (preg_match('/^\d{1,3}(,\d{3})*(\.\d{1,2})?$/', $t) || preg_match('/^\d+\.\d{1,2}$/', $t)) {
        $t = str_replace(',', '', $t);                  // engelsk: 1,234.56
    } else {
        return null;
    }

    $oere = (int)round((float)$t * 100);

    return $negativ ? -$oere : $oere;
}

/** En dato fra en bank eller en formular som "ÅÅÅÅ-MM-DD" — eller null. */
function regnskab_parse_dato(string $tekst): ?string
{
    $t = trim($tekst);

    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $t, $m)) {
        [$a, $mm, $d] = [(int)$m[1], (int)$m[2], (int)$m[3]];
    } elseif (preg_match('/^(\d{1,2})[.\-\/](\d{1,2})[.\-\/](\d{2}|\d{4})$/', $t, $m)) {
        [$d, $mm, $a] = [(int)$m[1], (int)$m[2], (int)$m[3]];
        $a += $a < 100 ? 2000 : 0;
    } else {
        return null;
    }

    return checkdate($mm, $d, $a) ? sprintf('%04d-%02d-%02d', $a, $mm, $d) : null;
}

/** "2027-03-01" → "01-03-2027" */
function regnskab_dato(?string $dato): string
{
    return $dato ? date('d-m-Y', strtotime($dato)) : '';
}

function regnskab_indstilling(PDO $pdo, string $noegle, string $standard = ''): string
{
    return kontingent_indstilling($pdo, $noegle, $standard);
}

function regnskab_gem_indstilling(PDO $pdo, string $noegle, string $vaerdi, string $hvem): void
{
    kontingent_gem_indstilling($pdo, $noegle, $vaerdi, $hvem);
}

/** Første år, regnskabet føres her. Posteringer før det afvises. */
function regnskab_startaar(PDO $pdo): int
{
    return (int)regnskab_indstilling($pdo, 'regnskab_startaar', date('Y'));
}

/** Seneste lukkede år (0 = intet lukket). */
function regnskab_lukket_til(PDO $pdo): int
{
    return (int)regnskab_indstilling($pdo, 'regnskab_lukket_til', '0');
}

/** Må der bogføres med denne dato? Returnerer en fejltekst, eller '' hvis ja. */
function regnskab_dato_aaben(PDO $pdo, string $dato): string
{
    $aar = (int)substr($dato, 0, 4);

    if ($aar < regnskab_startaar($pdo)) {
        return 'Regnskabet her starter i ' . regnskab_startaar($pdo) . '. Datoen ligger før.';
    }

    if ($aar <= regnskab_lukket_til($pdo)) {
        return $aar . ' er lukket (godkendt på generalforsamlingen) og kan ikke ændres.';
    }

    return '';
}

// ---------------------------------------------------------------------------
// Adgang
// ---------------------------------------------------------------------------

/** Er brugeren i bestyrelsen? Så må vedkommende se regnskabet. */
function regnskab_kan_se(?array $user): bool
{
    return is_array($user) && ($user['role'] ?? '') === 'bestyrelse';
}

/** Må brugeren bogføre? Bestyrelse + markeret som bogholder. */
function regnskab_kan_rette(PDO $pdo, ?array $user): bool
{
    static $svar = [];

    if (!regnskab_kan_se($user)) {
        return false;
    }

    $id = (int)$user['id'];

    if (!isset($svar[$id])) {
        $stmt = $pdo->prepare("SELECT bogholder FROM users WHERE id = :id AND role = 'bestyrelse' AND is_active = 1");
        $stmt->execute([':id' => $id]);
        $svar[$id] = (int)$stmt->fetchColumn() === 1;
    }

    return $svar[$id];
}

/** Er der slet ingen bogholder endnu? Så må den første i bestyrelsen tage rollen. */
function regnskab_ingen_bogholder(PDO $pdo): bool
{
    return (int)$pdo->query("SELECT COUNT(*) FROM users WHERE bogholder = 1 AND role = 'bestyrelse' AND is_active = 1")
        ->fetchColumn() === 0;
}

/** Bestyrelsens logins med bogholder-markering — til Indstillinger. */
function regnskab_bestyrelse(PDO $pdo): array
{
    return $pdo->query(
        "SELECT id, display_name, username, bogholder FROM users
          WHERE role = 'bestyrelse' AND is_active = 1 ORDER BY display_name"
    )->fetchAll();
}

// ---------------------------------------------------------------------------
// Log
// ---------------------------------------------------------------------------

/** Skriver én linje i regnskabets log. $detaljer gemmes som JSON. */
function regnskab_log(PDO $pdo, ?int $postId, string $hvem, string $handling, array $detaljer = []): void
{
    $pdo->prepare(
        'INSERT INTO regnskab_log (post_id, hvem, handling, detaljer) VALUES (:p, :h, :a, :d)'
    )->execute([
        ':p' => $postId, ':h' => mb_substr($hvem, 0, 255), ':a' => mb_substr($handling, 0, 40),
        ':d' => json_encode($detaljer, JSON_UNESCAPED_UNICODE),
    ]);
}

function regnskab_log_liste(PDO $pdo, int $antal = 60): array
{
    return $pdo->query('SELECT * FROM regnskab_log ORDER BY id DESC LIMIT ' . max(1, $antal))->fetchAll();
}

// ---------------------------------------------------------------------------
// Kontoplan og beholdninger
// ---------------------------------------------------------------------------

/** Kontiene sorteret efter nummer, nøglet på id. $kunAktive udelader lukkede. */
function regnskab_konti(PDO $pdo, bool $kunAktive = false): array
{
    $ud = [];

    foreach ($pdo->query('SELECT * FROM regnskab_konto' . ($kunAktive ? ' WHERE aktiv = 1' : '') . ' ORDER BY nr') as $k) {
        $ud[(int)$k['id']] = $k;
    }

    return $ud;
}

function regnskab_beholdninger(PDO $pdo, bool $kunAktive = false): array
{
    $ud = [];

    foreach ($pdo->query('SELECT * FROM regnskab_beholdning' . ($kunAktive ? ' WHERE aktiv = 1' : '') . ' ORDER BY sortering, id') as $b) {
        $ud[(int)$b['id']] = $b;
    }

    return $ud;
}

/** Kontoen med en bestemt rolle ('kontingent', 'gebyr', 'overfoersel', 'renter'), eller null. */
function regnskab_konto_rolle(PDO $pdo, string $rolle): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM regnskab_konto WHERE rolle = :r ORDER BY aktiv DESC, nr LIMIT 1');
    $stmt->execute([':r' => $rolle]);

    return $stmt->fetch() ?: null;
}

/** Beholdningen med en bestemt rolle ('bank' eller 'kort'), eller null. */
function regnskab_beholdning_rolle(PDO $pdo, string $rolle): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM regnskab_beholdning WHERE rolle = :r ORDER BY aktiv DESC, id LIMIT 1');
    $stmt->execute([':r' => $rolle]);

    return $stmt->fetch() ?: null;
}

/**
 * Valgmulighederne i "Konto"-feltet: alle aktive indtægts- og udgiftskonti
 * ("k:ID") og én overførsel pr. anden beholdning ("o:ID"). Til en
 * formular på beholdningen $fraBeholdning.
 *
 * Returnerer [['vaerdi' => 'k:3', 'tekst' => '2000 Vejvedligeholdelse', 'type' => 'udgift'], …]
 */
function regnskab_kontovalg(PDO $pdo, ?int $fraBeholdning = null): array
{
    $ud = [];

    foreach (regnskab_konti($pdo, true) as $id => $k) {
        if ($k['type'] !== 'overfoersel') {
            $ud[] = ['vaerdi' => 'k:' . $id, 'tekst' => $k['nr'] . ' ' . $k['navn'], 'type' => $k['type']];
        }
    }

    foreach (regnskab_beholdninger($pdo, true) as $id => $b) {
        if ($id !== $fraBeholdning) {
            $ud[] = ['vaerdi' => 'o:' . $id, 'tekst' => 'Overførsel ↔ ' . $b['navn'], 'type' => 'overfoersel'];
        }
    }

    return $ud;
}

/**
 * Tolker et kontovalg ("k:ID" / "o:ID"). Returnerer
 * ['konto' => array, 'modbeholdning' => ?int] eller null, hvis ugyldigt.
 */
function regnskab_tolk_kontovalg(PDO $pdo, string $valg, int $beholdningId): ?array
{
    if (preg_match('/^k:(\d+)$/', $valg, $m)) {
        $konto = regnskab_konti($pdo, true)[(int)$m[1]] ?? null;

        return $konto && $konto['type'] !== 'overfoersel' ? ['konto' => $konto, 'modbeholdning' => null] : null;
    }

    if (preg_match('/^o:(\d+)$/', $valg, $m)) {
        $mod = (int)$m[1];
        $konto = regnskab_konto_rolle($pdo, 'overfoersel');

        if ($konto === null || $mod === $beholdningId || !isset(regnskab_beholdninger($pdo, true)[$mod])) {
            return null;
        }

        return ['konto' => $konto, 'modbeholdning' => $mod];
    }

    return null;
}

/** Opretter en konto. Returnerer en fejltekst eller ''. */
function regnskab_opret_konto(PDO $pdo, int $nr, string $navn, string $type, string $hvem): string
{
    $navn = trim($navn);

    if ($nr < 1 || $nr > 99999 || $navn === '' || !in_array($type, ['indtaegt', 'udgift'], true)) {
        return 'Skriv et kontonummer (1–99999), et navn og vælg indtægt eller udgift.';
    }

    $stmt = $pdo->prepare('SELECT 1 FROM regnskab_konto WHERE nr = :nr');
    $stmt->execute([':nr' => $nr]);

    if ($stmt->fetchColumn()) {
        return 'Kontonummer ' . $nr . ' findes allerede.';
    }

    $pdo->prepare('INSERT INTO regnskab_konto (nr, navn, type) VALUES (:nr, :n, :t)')
        ->execute([':nr' => $nr, ':n' => mb_substr($navn, 0, 100), ':t' => $type]);
    regnskab_log($pdo, null, $hvem, 'konto-opret', ['nr' => $nr, 'navn' => $navn, 'type' => $type]);

    return '';
}

// ---------------------------------------------------------------------------
// Posteringer
// ---------------------------------------------------------------------------

/** Næste bilagsnummer i året. Kaldes inde i en transaktion. */
function regnskab_naeste_bilag(PDO $pdo, int $aar): int
{
    $stmt = $pdo->prepare('SELECT COALESCE(MAX(bilag_nr), 0) + 1 FROM regnskab_post WHERE aar = :a FOR UPDATE');
    $stmt->execute([':a' => $aar]);

    return (int)$stmt->fetchColumn();
}

/**
 * Bogfører én bevægelse — eller to, hvis det er en overførsel.
 *
 * $p: dato (ÅÅÅÅ-MM-DD), tekst, beloeb (øre, med fortegn set fra
 * beholdningen), konto_id, beholdning_id, modbeholdning (ved overførsel),
 * kilde ('manuel'|'kontingent'|'bank'), kilde_ref (unik, eller null).
 *
 * Returnerer ['ok' => bool, 'id' => int, 'fejl' => string]. Kører i sin
 * egen transaktion, medmindre der allerede er en i gang.
 */
function regnskab_bogfoer(PDO $pdo, array $p, string $hvem): array
{
    $dato = (string)($p['dato'] ?? '');
    $tekst = trim((string)($p['tekst'] ?? ''));
    $beloeb = (int)($p['beloeb'] ?? 0);
    $mod = isset($p['modbeholdning']) ? (int)$p['modbeholdning'] : null;

    if (regnskab_parse_dato($dato) !== $dato) {
        return ['ok' => false, 'id' => 0, 'fejl' => 'Datoen er ikke gyldig.'];
    }

    if ($fejl = regnskab_dato_aaben($pdo, $dato)) {
        return ['ok' => false, 'id' => 0, 'fejl' => $fejl];
    }

    if ($tekst === '') {
        return ['ok' => false, 'id' => 0, 'fejl' => 'Skriv en tekst, så man kan se, hvad posteringen er.'];
    }

    if ($beloeb === 0) {
        return ['ok' => false, 'id' => 0, 'fejl' => 'Beløbet må ikke være 0.'];
    }

    $egen = !$pdo->inTransaction();

    if ($egen) {
        $pdo->beginTransaction();
    }

    try {
        $aar = (int)substr($dato, 0, 4);
        $nr = regnskab_naeste_bilag($pdo, $aar);
        $ins = $pdo->prepare(
            'INSERT INTO regnskab_post
                (aar, bilag_nr, dato, tekst, beloeb, konto_id, beholdning_id, kilde, kilde_ref, oprettet_af)
             VALUES (:aar, :nr, :d, :t, :b, :k, :bh, :kilde, :ref, :hvem)'
        );
        $ins->execute([
            ':aar' => $aar, ':nr' => $nr, ':d' => $dato, ':t' => mb_substr($tekst, 0, 255), ':b' => $beloeb,
            ':k' => (int)$p['konto_id'], ':bh' => (int)$p['beholdning_id'], ':kilde' => $p['kilde'] ?? 'manuel',
            ':ref' => $p['kilde_ref'] ?? null, ':hvem' => mb_substr($hvem, 0, 255),
        ]);
        $id = (int)$pdo->lastInsertId();

        if ($mod !== null) {
            // Modposten på den anden beholdning: samme bilag, modsat fortegn.
            $ins->execute([
                ':aar' => $aar, ':nr' => $nr, ':d' => $dato, ':t' => mb_substr($tekst, 0, 255), ':b' => -$beloeb,
                ':k' => (int)$p['konto_id'], ':bh' => $mod, ':kilde' => $p['kilde'] ?? 'manuel',
                ':ref' => null, ':hvem' => mb_substr($hvem, 0, 255),
            ]);
            $modId = (int)$pdo->lastInsertId();
            $pdo->prepare('UPDATE regnskab_post SET modpost_id = :m WHERE id = :id')->execute([':m' => $modId, ':id' => $id]);
            $pdo->prepare('UPDATE regnskab_post SET modpost_id = :m WHERE id = :id')->execute([':m' => $id, ':id' => $modId]);
        }

        regnskab_log($pdo, $id, $hvem, 'bogfoer', [
            'bilag' => $aar . '-' . $nr, 'dato' => $dato, 'tekst' => $tekst, 'beloeb' => $beloeb,
            'konto' => (int)$p['konto_id'], 'beholdning' => (int)$p['beholdning_id'], 'mod' => $mod,
            'kilde' => $p['kilde'] ?? 'manuel',
        ]);

        if ($egen) {
            $pdo->commit();
        }

        return ['ok' => true, 'id' => $id, 'fejl' => ''];
    } catch (Throwable $t) {
        if ($egen && $pdo->inTransaction()) {
            $pdo->rollBack();
        }

        if ($t instanceof PDOException && ($t->errorInfo[1] ?? 0) === 1062) {
            return ['ok' => false, 'id' => 0, 'fejl' => 'Posten er allerede bogført.'];
        }

        throw $t;
    }
}

function regnskab_post(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM regnskab_post WHERE id = :id');
    $stmt->execute([':id' => $id]);

    return $stmt->fetch() ?: null;
}

/**
 * Retter en postering. Tekst og konto kan altid rettes i et åbent år. Dato,
 * beløb og beholdning kun på manuelle posteringer — banklinjer og
 * kortbetalinger er, hvad de er. Overførsler rettes ikke; de annulleres og
 * bogføres igen.
 */
function regnskab_ret(PDO $pdo, int $id, array $ny, string $hvem): string
{
    $post = regnskab_post($pdo, $id);

    if ($post === null || $post['annulleret_at'] !== null) {
        return 'Posteringen findes ikke eller er annulleret.';
    }

    if ($fejl = regnskab_dato_aaben($pdo, (string)$post['dato'])) {
        return $fejl;
    }

    if ($post['modpost_id'] !== null) {
        return 'En overførsel kan ikke rettes. Annullér den, og bogfør den igen.';
    }

    $felter = ['tekst' => trim((string)($ny['tekst'] ?? $post['tekst']))];

    if ($felter['tekst'] === '') {
        return 'Skriv en tekst.';
    }

    $konto = regnskab_konti($pdo)[(int)($ny['konto_id'] ?? $post['konto_id'])] ?? null;

    if ($konto === null || $konto['type'] === 'overfoersel') {
        return 'Vælg en indtægts- eller udgiftskonto.';
    }

    $felter['konto_id'] = (int)$konto['id'];

    if ($post['kilde'] === 'manuel') {
        $dato = (string)($ny['dato'] ?? $post['dato']);
        $beloeb = (int)($ny['beloeb'] ?? $post['beloeb']);

        if (regnskab_parse_dato($dato) !== $dato || ($fejl = regnskab_dato_aaben($pdo, $dato))) {
            return $fejl ?: 'Datoen er ikke gyldig.';
        }

        if ((int)substr($dato, 0, 4) !== (int)$post['aar']) {
            return 'En postering kan ikke flyttes til et andet år. Annullér den, og bogfør den igen.';
        }

        if ($beloeb === 0) {
            return 'Beløbet må ikke være 0.';
        }

        $felter += ['dato' => $dato, 'beloeb' => $beloeb, 'beholdning_id' => (int)($ny['beholdning_id'] ?? $post['beholdning_id'])];
    }

    $foer = array_intersect_key($post, $felter);
    $sets = implode(', ', array_map(static fn($f) => $f . ' = :' . $f, array_keys($felter)));
    $params = [];

    foreach ($felter as $f => $v) {
        $params[':' . $f] = $f === 'tekst' ? mb_substr($v, 0, 255) : $v;
    }

    $pdo->prepare("UPDATE regnskab_post SET $sets, aendret_af = :hvem, aendret_at = NOW() WHERE id = :id AND annulleret_at IS NULL")
        ->execute($params + [':hvem' => mb_substr($hvem, 0, 255), ':id' => $id]);
    regnskab_log($pdo, $id, $hvem, 'ret', ['foer' => $foer, 'efter' => $felter]);

    return '';
}

/**
 * Annullerer en postering (og dens modpost). Den bliver stående, men tæller
 * ikke. En banklinje bliver ubehandlet igen, så den kan bogføres rigtigt.
 * Kortbetalinger af kontingent kan ikke annulleres — de er sket.
 */
function regnskab_annuller(PDO $pdo, int $id, string $hvem): string
{
    $post = regnskab_post($pdo, $id);

    if ($post === null || $post['annulleret_at'] !== null) {
        return 'Posteringen findes ikke eller er allerede annulleret.';
    }

    if ($fejl = regnskab_dato_aaben($pdo, (string)$post['dato'])) {
        return $fejl;
    }

    if ($post['kilde'] === 'kontingent') {
        return 'En kortbetaling af kontingent kan ikke annulleres. Ret konto eller tekst i stedet.';
    }

    $pdo->beginTransaction();

    try {
        $ids = array_filter([(int)$post['id'], $post['modpost_id'] !== null ? (int)$post['modpost_id'] : 0]);
        $in = implode(',', $ids);
        // kilde_ref frigives ("bank:12" → "bank:12/annulleret-34"), så banklinjen
        // kan bogføres igen uden at ramme den unikke nøgle.
        $pdo->prepare("UPDATE regnskab_post SET annulleret_at = NOW(), annulleret_af = :h,
                              kilde_ref = IF(kilde_ref IS NULL, NULL, CONCAT(kilde_ref, '/annulleret-', id))
                        WHERE id IN ($in) AND annulleret_at IS NULL")
            ->execute([':h' => mb_substr($hvem, 0, 255)]);
        $pdo->exec("UPDATE regnskab_bank SET status = 'ny', post_id = NULL, behandlet_af = '', behandlet_at = NULL
                     WHERE post_id IN ($in)");
        regnskab_log($pdo, (int)$post['id'], $hvem, 'annuller', ['bilag' => $post['aar'] . '-' . $post['bilag_nr'],
            'tekst' => $post['tekst'], 'beloeb' => (int)$post['beloeb']]);
        $pdo->commit();
    } catch (Throwable $t) {
        $pdo->rollBack();
        throw $t;
    }

    return '';
}

/**
 * Posteringerne i et år med konto- og beholdningsnavn og antal bilag.
 * $filter: konto_id, beholdning_id, soeg, annullerede (bool).
 */
function regnskab_poster(PDO $pdo, int $aar, array $filter = []): array
{
    $hvor = ['p.aar = :aar'];
    $params = [':aar' => $aar];

    if (!empty($filter['konto_id'])) {
        $hvor[] = 'p.konto_id = :k';
        $params[':k'] = (int)$filter['konto_id'];
    }

    if (!empty($filter['beholdning_id'])) {
        $hvor[] = 'p.beholdning_id = :bh';
        $params[':bh'] = (int)$filter['beholdning_id'];
    }

    if (($filter['soeg'] ?? '') !== '') {
        $hvor[] = '(p.tekst LIKE :s OR CONCAT(p.aar, "-", p.bilag_nr) = :s2)';
        $params[':s'] = '%' . str_replace(['%', '_'], ['\%', '\_'], (string)$filter['soeg']) . '%';
        $params[':s2'] = (string)$filter['soeg'];
    }

    if (empty($filter['annullerede'])) {
        $hvor[] = 'p.annulleret_at IS NULL';
    }

    $stmt = $pdo->prepare(
        'SELECT p.*, k.nr AS konto_nr, k.navn AS konto_navn, k.type AS konto_type, b.navn AS beholdning_navn,
                (SELECT COUNT(*) FROM regnskab_bilag f WHERE f.post_id = p.id) AS bilag_antal
           FROM regnskab_post p
           JOIN regnskab_konto k ON k.id = p.konto_id
           JOIN regnskab_beholdning b ON b.id = p.beholdning_id
          WHERE ' . implode(' AND ', $hvor) . '
          ORDER BY p.dato, p.bilag_nr, p.id'
    );
    $stmt->execute($params);

    return $stmt->fetchAll();
}

// ---------------------------------------------------------------------------
// Saldi, resultat og årsregnskab
// ---------------------------------------------------------------------------

/**
 * Saldo pr. beholdning ved udgangen af en dato (inkl.). Startsaldoen er
 * saldoen 1. januar i startåret.
 */
function regnskab_saldi(PDO $pdo, string $tilDato): array
{
    $ud = [];

    foreach (regnskab_beholdninger($pdo) as $id => $b) {
        $ud[$id] = (int)$b['startsaldo'];
    }

    $stmt = $pdo->prepare(
        'SELECT beholdning_id, SUM(beloeb) AS s FROM regnskab_post
          WHERE annulleret_at IS NULL AND dato <= :d AND aar >= :start GROUP BY beholdning_id'
    );
    $stmt->execute([':d' => $tilDato, ':start' => regnskab_startaar($pdo)]);

    foreach ($stmt->fetchAll() as $r) {
        $ud[(int)$r['beholdning_id']] = ($ud[(int)$r['beholdning_id']] ?? 0) + (int)$r['s'];
    }

    return $ud;
}

/** Sum pr. konto i et år (øre, med fortegn: indtægter +, udgifter −). Kun ikke-annullerede. */
function regnskab_sum_pr_konto(PDO $pdo, int $aar): array
{
    $stmt = $pdo->prepare(
        'SELECT konto_id, SUM(beloeb) AS s FROM regnskab_post WHERE aar = :a AND annulleret_at IS NULL GROUP BY konto_id'
    );
    $stmt->execute([':a' => $aar]);
    $ud = [];

    foreach ($stmt->fetchAll() as $r) {
        $ud[(int)$r['konto_id']] = (int)$r['s'];
    }

    return $ud;
}

/** Budget pr. konto (øre, positive tal for både indtægter og udgifter). */
function regnskab_budget(PDO $pdo, int $aar): array
{
    $stmt = $pdo->prepare('SELECT konto_id, beloeb FROM regnskab_budget WHERE aar = :a');
    $stmt->execute([':a' => $aar]);
    $ud = [];

    foreach ($stmt->fetchAll() as $r) {
        $ud[(int)$r['konto_id']] = (int)$r['beloeb'];
    }

    return $ud;
}

/** Gemmer årets budget. $beloeb: konto_id => øre (positivt). Tomme felter fjernes. */
function regnskab_gem_budget(PDO $pdo, int $aar, array $beloeb, string $hvem): void
{
    $pdo->beginTransaction();

    try {
        $slet = $pdo->prepare('DELETE FROM regnskab_budget WHERE aar = :a AND konto_id = :k');
        $gem = $pdo->prepare(
            'INSERT INTO regnskab_budget (aar, konto_id, beloeb, updated_by) VALUES (:a, :k, :b, :h)
             ON DUPLICATE KEY UPDATE beloeb = VALUES(beloeb), updated_by = VALUES(updated_by)'
        );

        foreach ($beloeb as $k => $b) {
            $b === null
                ? $slet->execute([':a' => $aar, ':k' => (int)$k])
                : $gem->execute([':a' => $aar, ':k' => (int)$k, ':b' => abs((int)$b), ':h' => mb_substr($hvem, 0, 255)]);
        }

        regnskab_log($pdo, null, $hvem, 'budget', ['aar' => $aar]);
        $pdo->commit();
    } catch (Throwable $t) {
        $pdo->rollBack();
        throw $t;
    }
}

/**
 * Alt til årsregnskabet for et år:
 *   konti      [id => konto + 'faktisk', 'budget', 'sidste_aar'] (positive tal
 *              for begge typer; et negativt tal betyder modsat retning)
 *   indtaegter, udgifter, resultat (faktisk), budget_resultat, sidste_resultat
 *   primo, ultimo   [beholdning_id => øre]
 */
function regnskab_aarsregnskab(PDO $pdo, int $aar): array
{
    $faktisk = regnskab_konto_tal($pdo, $aar);
    $sidste = regnskab_konto_tal($pdo, $aar - 1);
    $budget = regnskab_budget($pdo, $aar);
    $konti = [];
    $sum = ['indtaegter' => 0, 'udgifter' => 0, 'b_ind' => 0, 'b_ud' => 0, 's_ind' => 0, 's_ud' => 0];

    foreach (regnskab_konti($pdo) as $id => $k) {
        if ($k['type'] === 'overfoersel') {
            continue;
        }

        $k['faktisk'] = $faktisk[$id] ?? 0;
        $k['sidste_aar'] = $sidste[$id] ?? 0;
        $k['budget'] = $budget[$id] ?? null;

        if (!$k['aktiv'] && $k['faktisk'] === 0 && $k['sidste_aar'] === 0 && $k['budget'] === null) {
            continue;
        }

        $konti[$id] = $k;
        $i = $k['type'] === 'indtaegt';
        $sum[$i ? 'indtaegter' : 'udgifter'] += $k['faktisk'];
        $sum[$i ? 'b_ind' : 'b_ud'] += (int)$k['budget'];
        $sum[$i ? 's_ind' : 's_ud'] += $k['sidste_aar'];
    }

    return [
        'aar' => $aar,
        'konti' => $konti,
        'indtaegter' => $sum['indtaegter'],
        'udgifter' => $sum['udgifter'],
        'resultat' => $sum['indtaegter'] - $sum['udgifter'],
        'budget_indtaegter' => $sum['b_ind'],
        'budget_udgifter' => $sum['b_ud'],
        'budget_resultat' => $sum['b_ind'] - $sum['b_ud'],
        'sidste_indtaegter' => $sum['s_ind'],
        'sidste_udgifter' => $sum['s_ud'],
        'sidste_resultat' => $sum['s_ind'] - $sum['s_ud'],
        'primo' => regnskab_saldi($pdo, ($aar - 1) . '-12-31'),
        'ultimo' => regnskab_saldi($pdo, $aar . '-12-31'),
        'historik' => regnskab_historik($pdo, $aar),
    ];
}

/**
 * Tallene pr. konto, som de står i årsregnskabet (udgifter positive; et
 * negativt tal betyder modsat retning, fx en tilbagebetaling). År før
 * startåret kommer fra det reviderede regnskab, resten fra kassebogen.
 */
function regnskab_konto_tal(PDO $pdo, int $aar): array
{
    if ($aar < regnskab_startaar($pdo)) {
        $stmt = $pdo->prepare('SELECT konto_id, beloeb FROM regnskab_historik WHERE aar = :a');
        $stmt->execute([':a' => $aar]);

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    $konti = regnskab_konti($pdo);
    $ud = [];

    foreach (regnskab_sum_pr_konto($pdo, $aar) as $id => $s) {
        $ud[$id] = (($konti[$id]['type'] ?? '') === 'udgift' ? -1 : 1) * $s;
    }

    return $ud;
}

/**
 * Et godkendt år fra før kassebogen: ['aar', 'note', 'aktiver' => [[tekst, øre]],
 * 'gaeld' => [[tekst, øre]], 'formue_primo' => øre] — eller null.
 */
function regnskab_historik(PDO $pdo, int $aar): ?array
{
    if ($aar >= regnskab_startaar($pdo)) {
        return null;
    }

    $stmt = $pdo->prepare('SELECT * FROM regnskab_historik_aar WHERE aar = :a');
    $stmt->execute([':a' => $aar]);
    $r = $stmt->fetch();

    if (!$r) {
        return null;
    }

    $s = json_decode((string)$r['status'], true) ?: [];

    return [
        'aar' => $aar,
        'note' => (string)$r['note'],
        'aktiver' => (array)($s['aktiver'] ?? []),
        'gaeld' => (array)($s['gaeld'] ?? []),
        'formue_primo' => (int)($s['formue_primo'] ?? 0),
    ];
}

/** År med et godkendt regnskab fra før kassebogen. */
function regnskab_historik_aar(PDO $pdo): array
{
    return array_map('intval', $pdo->query('SELECT aar FROM regnskab_historik_aar ORDER BY aar')->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Afstemning mod banken: den seneste saldo fra bankudtrækket på eller før
 * $tilDato for hver beholdning, sammenlignet med regnskabets saldo samme
 * dag. Returnerer [beholdning_id => ['dato', 'bank', 'regnskab', 'forskel']].
 */
function regnskab_afstemning(PDO $pdo, string $tilDato): array
{
    $ud = [];
    $stmt = $pdo->prepare(
        'SELECT dato, saldo FROM regnskab_bank WHERE beholdning_id = :b AND saldo IS NOT NULL AND dato <= :d
          ORDER BY dato DESC, id DESC LIMIT 1'
    );

    foreach (regnskab_beholdninger($pdo) as $id => $b) {
        $stmt->execute([':b' => $id, ':d' => $tilDato]);
        $r = $stmt->fetch();

        if ($r) {
            $regnskab = regnskab_saldi($pdo, (string)$r['dato'])[$id] ?? 0;
            $ud[$id] = ['dato' => $r['dato'], 'bank' => (int)$r['saldo'], 'regnskab' => $regnskab,
                        'forskel' => (int)$r['saldo'] - $regnskab];
        }
    }

    return $ud;
}

/** År med posteringer (plus startåret, i år og godkendte år fra før kassebogen). Nyeste først. */
function regnskab_aar(PDO $pdo): array
{
    $start = regnskab_startaar($pdo);
    $aar = array_map('intval', $pdo->query('SELECT DISTINCT aar FROM regnskab_post')->fetchAll(PDO::FETCH_COLUMN));
    $aar[] = (int)date('Y');
    $aar[] = $start;
    $aar = array_filter($aar, static fn($a) => $a >= $start);
    $aar = array_values(array_unique(array_merge($aar, array_filter(regnskab_historik_aar($pdo), static fn($a) => $a < $start))));
    rsort($aar);

    return $aar;
}

// ---------------------------------------------------------------------------
// Kontingent fra QuickPay
// ---------------------------------------------------------------------------

/**
 * Bogfører kortbetalinger af kontingent, der ikke er bogført endnu, som
 * indtægt på beholdningen med rollen 'kort' (Clearhaus). Kører hver gang
 * regnskabet åbnes; kilde_ref er unik, så intet kommer med to gange.
 * Testbetalinger og betalinger i lukkede år springes over.
 *
 * Returnerer antal nye posteringer.
 */
function regnskab_synk_kontingent(PDO $pdo, string $hvem = 'automatisk'): int
{
    $konto = regnskab_konto_rolle($pdo, 'kontingent');
    $kort = regnskab_beholdning_rolle($pdo, 'kort');

    if ($konto === null || $kort === null) {
        return 0;
    }

    $stmt = $pdo->prepare(
        "SELECT b.* FROM kontingent_betaling b
          WHERE b.status = 'betalt' AND b.metode = 'kort' AND b.test = 0 AND b.afgjort_at IS NOT NULL
            AND YEAR(b.afgjort_at) >= :start AND YEAR(b.afgjort_at) > :lukket
            AND NOT EXISTS (SELECT 1 FROM regnskab_post p WHERE p.kilde_ref = CONCAT('kontingent:', b.id))
          ORDER BY b.afgjort_at, b.id"
    );
    $stmt->execute([':start' => regnskab_startaar($pdo), ':lukket' => regnskab_lukket_til($pdo)]);
    $antal = 0;

    foreach ($stmt->fetchAll() as $b) {
        $svar = regnskab_bogfoer($pdo, [
            'dato' => date('Y-m-d', strtotime((string)$b['afgjort_at'])),
            'tekst' => 'Kontingent ' . $b['aar'] . ' — ' . $b['husstand'] . ' (kort, ' . kontingent_ordre_betaling((int)$b['id']) . ')',
            'beloeb' => (int)$b['beloeb'],
            'konto_id' => (int)$konto['id'],
            'beholdning_id' => (int)$kort['id'],
            'kilde' => 'kontingent',
            'kilde_ref' => 'kontingent:' . (int)$b['id'],
        ], $hvem);
        $antal += $svar['ok'] ? 1 : 0;
    }

    return $antal;
}

// ---------------------------------------------------------------------------
// Bilag
// ---------------------------------------------------------------------------

/** Mappen, bilagene ligger i. Spærret udefra af uploads/.htaccess. */
function regnskab_bilag_dir(): string
{
    return dirname(__DIR__) . '/uploads/bilag';
}

/**
 * Lægger en uploadet fil på en postering. $fil er ét element fra $_FILES.
 * Returnerer en fejltekst eller ''.
 */
function regnskab_gem_bilag(PDO $pdo, int $postId, array $fil, string $hvem): string
{
    $post = regnskab_post($pdo, $postId);

    if ($post === null) {
        return 'Posteringen findes ikke.';
    }

    if ($fejl = regnskab_dato_aaben($pdo, (string)$post['dato'])) {
        return $fejl;
    }

    if (($fil['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$fil['tmp_name'])) {
        return ($fil['error'] ?? 0) === UPLOAD_ERR_INI_SIZE || ($fil['error'] ?? 0) === UPLOAD_ERR_FORM_SIZE
            ? 'Filen er for stor.' : 'Filen kom ikke med. Prøv igen.';
    }

    if ($fil['size'] <= 0 || $fil['size'] > REGNSKAB_BILAG_MAX) {
        return 'Et bilag må højst fylde ' . (REGNSKAB_BILAG_MAX / 1024 / 1024) . ' MB.';
    }

    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = (string)finfo_file($finfo, $fil['tmp_name']);
    finfo_close($finfo);

    if (!isset(REGNSKAB_BILAG_TYPER[$mime])) {
        return 'Bilag skal være PDF eller et billede (JPG, PNG, WebP, HEIC).';
    }

    $dir = regnskab_bilag_dir();

    if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
        return 'Mappen til bilag kunne ikke oprettes.';
    }

    $navn = bin2hex(random_bytes(16)) . '.' . REGNSKAB_BILAG_TYPER[$mime];

    if (!move_uploaded_file($fil['tmp_name'], $dir . '/' . $navn)) {
        return 'Filen kunne ikke gemmes.';
    }

    $original = mb_substr(basename((string)$fil['name']), 0, 255);
    $pdo->prepare(
        'INSERT INTO regnskab_bilag (post_id, file_name, original_name, mime_type, stoerrelse, uploaded_by)
         VALUES (:p, :f, :o, :m, :s, :h)'
    )->execute([':p' => $postId, ':f' => $navn, ':o' => $original, ':m' => $mime, ':s' => (int)$fil['size'],
                ':h' => mb_substr($hvem, 0, 255)]);
    regnskab_log($pdo, $postId, $hvem, 'bilag', ['fil' => $original]);

    return '';
}

/** Bilagene på en postering. */
function regnskab_bilag_liste(PDO $pdo, int $postId): array
{
    $stmt = $pdo->prepare('SELECT * FROM regnskab_bilag WHERE post_id = :p ORDER BY id');
    $stmt->execute([':p' => $postId]);

    return $stmt->fetchAll();
}

/** Fjerner et bilag (fx den forkerte fil). Kun i et åbent år. Returnerer fejltekst eller ''. */
function regnskab_fjern_bilag(PDO $pdo, int $bilagId, string $hvem): string
{
    $stmt = $pdo->prepare('SELECT f.*, p.dato FROM regnskab_bilag f JOIN regnskab_post p ON p.id = f.post_id WHERE f.id = :id');
    $stmt->execute([':id' => $bilagId]);
    $f = $stmt->fetch();

    if (!$f) {
        return 'Bilaget findes ikke.';
    }

    if ($fejl = regnskab_dato_aaben($pdo, (string)$f['dato'])) {
        return $fejl;
    }

    $pdo->prepare('DELETE FROM regnskab_bilag WHERE id = :id')->execute([':id' => $bilagId]);
    @unlink(regnskab_bilag_dir() . '/' . basename((string)$f['file_name']));
    regnskab_log($pdo, (int)$f['post_id'], $hvem, 'bilag-fjern', ['fil' => $f['original_name']]);

    return '';
}

// ---------------------------------------------------------------------------
// Bankudtræk (CSV)
// ---------------------------------------------------------------------------

/**
 * Læser en CSV-fil fra banken til rækker. Klarer UTF-8 og Windows-1252,
 * semikolon, komma og tabulator samt felter i anførselstegn.
 * Returnerer ['raekker' => [[...], ...], 'fejl' => string].
 */
function regnskab_laes_csv(string $indhold): array
{
    if (strlen($indhold) > REGNSKAB_CSV_MAX) {
        return ['raekker' => [], 'fejl' => 'Filen er for stor (højst 2 MB). Hent et kortere tidsrum fra banken.'];
    }

    $indhold = preg_replace('/^\xEF\xBB\xBF/', '', $indhold);

    if (!mb_check_encoding($indhold, 'UTF-8')) {
        $indhold = mb_convert_encoding($indhold, 'UTF-8', 'Windows-1252');
    }

    $indhold = str_replace(["\r\n", "\r"], "\n", $indhold);
    $foerste = strtok($indhold, "\n") ?: '';
    $tegn = [';' => substr_count($foerste, ';'), "\t" => substr_count($foerste, "\t"), ',' => substr_count($foerste, ',')];
    arsort($tegn);
    $skille = (string)array_key_first($tegn);

    $fh = fopen('php://memory', 'r+');
    fwrite($fh, $indhold);
    rewind($fh);
    $raekker = [];

    while (($r = fgetcsv($fh, 0, $skille, '"', '')) !== false) {
        if ($r === [null] || implode('', array_map('trim', $r)) === '') {
            continue;
        }

        $raekker[] = array_map(static fn($v) => trim((string)$v), $r);

        if (count($raekker) > REGNSKAB_CSV_MAX_LINJER) {
            fclose($fh);

            return ['raekker' => [], 'fejl' => 'Filen har over ' . REGNSKAB_CSV_MAX_LINJER . ' linjer. Hent et kortere tidsrum.'];
        }
    }

    fclose($fh);

    if (count($raekker) < 1) {
        return ['raekker' => [], 'fejl' => 'Filen er tom eller ikke en CSV-fil.'];
    }

    return ['raekker' => $raekker, 'fejl' => ''];
}

/** Er første række overskrifter? (Ingen af felterne er en dato eller et beløb.) */
function regnskab_csv_har_overskrift(array $raekker): bool
{
    foreach ($raekker[0] ?? [] as $v) {
        if (regnskab_parse_dato($v) !== null || (regnskab_parse_beloeb($v) !== null && preg_match('/\d/', $v))) {
            return false;
        }
    }

    return true;
}

/**
 * Gætter, hvilke kolonner der er dato, tekst, beløb og saldo — ud fra
 * overskrifterne, ellers ud fra indholdet. Returnerer
 * ['dato' => i, 'tekst' => i, 'tekst2' => ?i, 'beloeb' => i, 'saldo' => ?i].
 */
function regnskab_gaet_kolonner(array $raekker): array
{
    $ud = ['dato' => null, 'tekst' => null, 'tekst2' => null, 'beloeb' => null, 'saldo' => null];
    $hoved = regnskab_csv_har_overskrift($raekker) ? array_map('mb_strtolower', $raekker[0]) : [];

    foreach ($hoved as $i => $h) {
        if ($ud['dato'] === null && preg_match('/bogf.*dato|^dato$|^date$|posteringsdato|transaktionsdato/u', $h)) {
            $ud['dato'] = $i;
        } elseif ($ud['beloeb'] === null && preg_match('/bel(ø|o)b|amount/u', $h)) {
            $ud['beloeb'] = $i;
        } elseif ($ud['saldo'] === null && preg_match('/saldo|balance/u', $h)) {
            $ud['saldo'] = $i;
        } elseif ($ud['tekst'] === null && preg_match('/tekst|beskrivelse|text|description|posteringstekst/u', $h)) {
            $ud['tekst'] = $i;
        } elseif ($ud['tekst2'] === null && preg_match('/^navn$|modtager|afsender|meddelelse|name/u', $h)) {
            $ud['tekst2'] = $i;
        }
    }

    // Uden overskrifter (eller hvis noget mangler): kig på første datarække.
    $data = $raekker[$hoved ? 1 : 0] ?? [];

    foreach ($data as $i => $v) {
        if ($ud['dato'] === null && regnskab_parse_dato($v) !== null) {
            $ud['dato'] = $i;
        }
    }

    foreach ($data as $i => $v) {
        if (in_array($i, [$ud['dato'], $ud['saldo']], true) || !preg_match('/\d/', $v)) {
            continue;
        }

        if (regnskab_parse_beloeb($v) !== null) {
            if ($ud['beloeb'] === null) {
                $ud['beloeb'] = $i;
            } elseif ($ud['saldo'] === null && $i !== $ud['beloeb']) {
                $ud['saldo'] = $i;
            }
        }
    }

    foreach ($data as $i => $v) {
        if ($ud['tekst'] === null && !in_array($i, [$ud['dato'], $ud['beloeb'], $ud['saldo']], true) && preg_match('/\pL/u', $v)) {
            $ud['tekst'] = $i;
        }
    }

    if ($ud['tekst2'] === $ud['tekst']) {
        $ud['tekst2'] = null;
    }

    return $ud;
}

/**
 * Lægger bankens linjer ind som ubehandlede banklinjer. Linjer, der er
 * importeret før (samme dato, tekst, beløb, saldo og nummer blandt ens
 * linjer), springes over — så det gør ikke noget, at to udtræk overlapper.
 *
 * Returnerer ['nye' => int, 'kendte' => int, 'fejl' => [linjenr => tekst]].
 */
function regnskab_importer_bank(PDO $pdo, array $raekker, array $kol, bool $overskrift, int $beholdningId, string $hvem): array
{
    $ud = ['nye' => 0, 'kendte' => 0, 'fejl' => []];
    $set = [];
    $ins = $pdo->prepare(
        'INSERT IGNORE INTO regnskab_bank (beholdning_id, dato, tekst, beloeb, saldo, hash, importeret_af)
         VALUES (:bh, :d, :t, :b, :s, :h, :hvem)'
    );

    $pdo->beginTransaction();

    try {
        foreach ($raekker as $nr => $r) {
            if ($overskrift && $nr === 0) {
                continue;
            }

            $dato = regnskab_parse_dato((string)($r[$kol['dato']] ?? ''));
            $beloeb = regnskab_parse_beloeb((string)($r[$kol['beloeb']] ?? ''));
            $tekst = trim(implode(' · ', array_filter([
                (string)($r[$kol['tekst']] ?? ''),
                $kol['tekst2'] !== null ? (string)($r[$kol['tekst2']] ?? '') : '',
            ], static fn($v) => trim($v) !== '')));
            $saldo = $kol['saldo'] !== null ? regnskab_parse_beloeb((string)($r[$kol['saldo']] ?? '')) : null;

            if ($dato === null || $beloeb === null) {
                // Nogle banker har en sumlinje eller en tom linje til sidst.
                $ud['fejl'][$nr + 1] = 'Kunne ikke læse dato eller beløb: ' . mb_substr(implode(' | ', $r), 0, 120);
                continue;
            }

            $noegle = $dato . '|' . $beloeb . '|' . ($saldo ?? '') . '|' . mb_strtolower($tekst);
            $set[$noegle] = ($set[$noegle] ?? 0) + 1;
            $ins->execute([
                ':bh' => $beholdningId, ':d' => $dato, ':t' => mb_substr($tekst !== '' ? $tekst : '(uden tekst)', 0, 255),
                ':b' => $beloeb, ':s' => $saldo, ':h' => hash('sha256', $beholdningId . '|' . $noegle . '|' . $set[$noegle]),
                ':hvem' => mb_substr($hvem, 0, 255),
            ]);
            $ins->rowCount() > 0 ? $ud['nye']++ : $ud['kendte']++;
        }

        regnskab_log($pdo, null, $hvem, 'bankimport', ['nye' => $ud['nye'], 'kendte' => $ud['kendte'], 'fejl' => count($ud['fejl'])]);
        $pdo->commit();
    } catch (Throwable $t) {
        $pdo->rollBack();
        throw $t;
    }

    return $ud;
}

/** Ubehandlede banklinjer, ældste først. */
function regnskab_bank_nye(PDO $pdo): array
{
    return $pdo->query(
        "SELECT r.*, b.navn AS beholdning_navn FROM regnskab_bank r
           JOIN regnskab_beholdning b ON b.id = r.beholdning_id
          WHERE r.status = 'ny' ORDER BY r.dato, r.id"
    )->fetchAll();
}

/** Teksten gjort sammenlignelig: små bogstaver, uden tal og dobbelte mellemrum. */
function regnskab_tekst_noegle(string $tekst): string
{
    return trim(preg_replace('/\s+/', ' ', preg_replace('/[\d.,:\/\-]+/', ' ', mb_strtolower($tekst))));
}

/**
 * Forslag til konto for en banklinje ("k:ID"/"o:ID" eller ''): samme konto
 * som sidst, en linje med samme tekst blev bogført — ellers ud fra kendte
 * ord (Clearhaus, QuickPay, rente, gebyr) eller kontingentets beløb.
 */
function regnskab_forslag(PDO $pdo, array $linje): string
{
    static $tidligere = null;

    if ($tidligere === null) {
        $tidligere = [];
        $rows = $pdo->query(
            "SELECT r.tekst, p.konto_id, k.type, m.beholdning_id AS mod_beholdning
               FROM regnskab_bank r
               JOIN regnskab_post p ON p.id = r.post_id AND p.annulleret_at IS NULL
               JOIN regnskab_konto k ON k.id = p.konto_id
               LEFT JOIN regnskab_post m ON m.id = p.modpost_id
              WHERE r.status = 'bogfoert' ORDER BY r.behandlet_at"
        )->fetchAll();

        foreach ($rows as $r) {
            $tidligere[regnskab_tekst_noegle((string)$r['tekst'])] = $r['type'] === 'overfoersel'
                ? 'o:' . (int)$r['mod_beholdning'] : 'k:' . (int)$r['konto_id'];
        }
    }

    $noegle = regnskab_tekst_noegle((string)$linje['tekst']);

    if ($noegle !== '' && isset($tidligere[$noegle])) {
        return $tidligere[$noegle];
    }

    $t = mb_strtolower((string)$linje['tekst']);
    $kort = regnskab_beholdning_rolle($pdo, 'kort');

    if ($kort && (int)$kort['id'] !== (int)$linje['beholdning_id'] && str_contains($t, 'clearhaus')) {
        return 'o:' . (int)$kort['id'];
    }

    foreach (['gebyr' => ['quickpay', 'gebyr', 'kortgebyr'], 'renter' => ['rente']] as $rolle => $ord) {
        foreach ($ord as $o) {
            if (str_contains($t, $o) && ($k = regnskab_konto_rolle($pdo, $rolle))) {
                return 'k:' . (int)$k['id'];
            }
        }
    }

    $kontingent = kontingent_beloeb($pdo);

    if ($kontingent > 0 && (int)$linje['beloeb'] === $kontingent && ($k = regnskab_konto_rolle($pdo, 'kontingent'))) {
        return 'k:' . (int)$k['id'];
    }

    return '';
}

/**
 * Bogfører eller springer en banklinje over. $valg er kontovalget
 * ("k:ID"/"o:ID") ved bogføring. Returnerer fejltekst eller ''.
 */
function regnskab_behandl_bank(PDO $pdo, int $linjeId, string $handling, string $valg, string $tekst, string $hvem): string
{
    $stmt = $pdo->prepare("SELECT * FROM regnskab_bank WHERE id = :id AND status = 'ny'");
    $stmt->execute([':id' => $linjeId]);
    $linje = $stmt->fetch();

    if (!$linje) {
        return 'Banklinjen er allerede behandlet.';
    }

    if ($handling === 'spring') {
        $pdo->prepare("UPDATE regnskab_bank SET status = 'sprunget', behandlet_af = :h, behandlet_at = NOW()
                        WHERE id = :id AND status = 'ny'")->execute([':h' => mb_substr($hvem, 0, 255), ':id' => $linjeId]);
        regnskab_log($pdo, null, $hvem, 'bank-spring', ['dato' => $linje['dato'], 'tekst' => $linje['tekst'],
            'beloeb' => (int)$linje['beloeb']]);

        return '';
    }

    $tolket = regnskab_tolk_kontovalg($pdo, $valg, (int)$linje['beholdning_id']);

    if ($tolket === null) {
        return 'Vælg en konto til linjen ' . regnskab_dato($linje['dato']) . ' ' . $linje['tekst'] . '.';
    }

    $pdo->beginTransaction();

    try {
        // Lås linjen, så to faner ikke bogfører den samme.
        $laas = $pdo->prepare("SELECT id FROM regnskab_bank WHERE id = :id AND status = 'ny' FOR UPDATE");
        $laas->execute([':id' => $linjeId]);

        if (!$laas->fetchColumn()) {
            $pdo->rollBack();

            return 'Banklinjen er allerede behandlet.';
        }

        $svar = regnskab_bogfoer($pdo, [
            'dato' => $linje['dato'],
            'tekst' => trim($tekst) !== '' ? trim($tekst) : $linje['tekst'],
            'beloeb' => (int)$linje['beloeb'],
            'konto_id' => (int)$tolket['konto']['id'],
            'beholdning_id' => (int)$linje['beholdning_id'],
            'modbeholdning' => $tolket['modbeholdning'],
            'kilde' => 'bank',
            'kilde_ref' => 'bank:' . (int)$linje['id'],
        ], $hvem);

        if (!$svar['ok']) {
            $pdo->rollBack();

            return $svar['fejl'] . ' (' . regnskab_dato($linje['dato']) . ' ' . $linje['tekst'] . ')';
        }

        $pdo->prepare("UPDATE regnskab_bank SET status = 'bogfoert', post_id = :p, behandlet_af = :h, behandlet_at = NOW()
                        WHERE id = :id")->execute([':p' => $svar['id'], ':h' => mb_substr($hvem, 0, 255), ':id' => $linjeId]);
        $pdo->commit();
    } catch (Throwable $t) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $t;
    }

    return '';
}

// ---------------------------------------------------------------------------
// Udtræk
// ---------------------------------------------------------------------------

/** Årets posteringer som CSV (semikolon, dansk talformat, UTF-8 med BOM) — til revisor og sikkerhedskopi. */
function regnskab_csv(PDO $pdo, int $aar): string
{
    $fh = fopen('php://memory', 'r+');
    fwrite($fh, "\xEF\xBB\xBF");
    fputcsv($fh, ['Bilag', 'Dato', 'Tekst', 'Konto', 'Kontonavn', 'Beholdning', 'Beløb', 'Kilde', 'Bilagsfiler', 'Annulleret'], ';', '"', '');

    foreach (regnskab_poster($pdo, $aar, ['annullerede' => true]) as $p) {
        fputcsv($fh, [
            $p['aar'] . '-' . $p['bilag_nr'], regnskab_dato($p['dato']), $p['tekst'], $p['konto_nr'], $p['konto_navn'],
            $p['beholdning_navn'], number_format((int)$p['beloeb'] / 100, 2, ',', ''), $p['kilde'], (int)$p['bilag_antal'],
            $p['annulleret_at'] !== null ? regnskab_dato($p['annulleret_at']) : '',
        ], ';', '"', '');
    }

    rewind($fh);
    $csv = (string)stream_get_contents($fh);
    fclose($fh);

    return $csv;
}
