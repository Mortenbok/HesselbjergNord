<?php
/**
 * Adgang for ejendomsmæglere.
 *
 * Bestyrelsen skriver mæglerens mail på admin.php, og mægleren får et
 * personligt link, der virker i MAEGLER_TIMER timer. Linket logger ind på
 * maegler.php — en side med foreningens dokumenter, lavet til at sælge et
 * hus i området efter. Mægleren kommer IKKE ind i medlemsområdet: auth_check()
 * kender kun medlemmernes logins, og mægleren har sin egen cookie.
 *
 * Mæglerens login er en cookie for sig (MAEGLER_COOKIE) og ikke en
 * PHP-session. En session ryddes af serveren efter ca. 24 minutter uden
 * klik, og så ville mægleren stå uden adgang med et brugt link. Cookien
 * udløber præcis, når adgangen gør, og holder også, hvis browseren lukkes.
 *
 * Linket er kort og pænt: https://hesselbjergnord.dk/maegler/K7M2-P9QX-4HTW-8RNC
 * (se maegler/index.php). Koden bruger samme tegn som foreningens andre
 * koder — uden I, O, 0 og 1, der forveksles.
 *
 * Sikkerhed:
 *   - Koden er 16 tilfældige tegn ud af 32 = 80 bit. Kun en SHA-256-hash
 *     gemmes.
 *   - Linket virker kun første gang, der klikkes på det. Derefter er
 *     mægleren logget ind i den browser, til adgangen udløber.
 *   - Cookien er et nyt, tilfældigt tal (ikke linkets kode); kun dets
 *     hash gemmes (session_hash). HttpOnly, SameSite=Lax og Secure på https.
 *   - Udløbet tjekkes mod databasens ur ved hver sidevisning og download,
 *     så en åben fane holder op med at virke efter 48 timer.
 *   - Et nyt link til samme mail lukker det gamle; bestyrelsen kan også
 *     lukke et link før tid.
 */

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/beboer.php';

/** Hvor længe et link virker. */
const MAEGLER_TIMER = 48;

/** Navnet på mæglerens cookie. Adskilt fra medlemmernes session med vilje. */
const MAEGLER_COOKIE = 'hbn_maegler';

/** Sætter (eller sletter, med $vaerdi = '') mæglerens cookie. */
function maegler_cookie(string $vaerdi, int $udloeber): void
{
    if (headers_sent()) {
        return;
    }

    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

    setcookie(MAEGLER_COOKIE, $vaerdi, [
        'expires' => $vaerdi === '' ? time() - 3600 : $udloeber,
        'path' => '/',
        'secure' => $https,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

/** Tegn i koden — de samme som adgangskoderne (includes/adgang.php). */
const MAEGLER_TEGN = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

/** Antal tegn i koden. 32^16 = 2^80 — kan ikke gættes på 48 timer. */
const MAEGLER_LAENGDE = 16;

/** En ny, tilfældig kode. */
function maegler_ny_kode(): string
{
    $kode = '';

    for ($i = 0; $i < MAEGLER_LAENGDE; $i++) {
        $kode .= MAEGLER_TEGN[random_int(0, strlen(MAEGLER_TEGN) - 1)];
    }

    return $kode;
}

/** Koden, som den står i linket: K7M2-P9QX-4HTW-8RNC. */
function maegler_kode_paent(string $kode): string
{
    return implode('-', str_split($kode, 4));
}

/**
 * Tager imod koden, som den måtte være skrevet — med eller uden
 * bindestreger, små bogstaver. Tom streng, hvis den ikke kan være en kode.
 */
function maegler_rens_kode(string $input): string
{
    $kode = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $input) ?? '');

    if (strlen($kode) !== MAEGLER_LAENGDE || strspn($kode, MAEGLER_TEGN) !== MAEGLER_LAENGDE) {
        return '';
    }

    return $kode;
}

/** Hele linket til en kode. */
function maegler_link(string $base, string $kode): string
{
    return rtrim($base, '/') . '/maegler/' . maegler_kode_paent($kode);
}

/**
 * Mægleradgangen, den besøgende er logget ind med — eller null, hvis der
 * ingen er, eller den er udløbet eller lukket. Slås op én gang pr. request.
 */
function maegler_aktiv(): ?array
{
    static $cache = false;

    if ($cache !== false) {
        return $cache;
    }

    $cookie = (string)($_COOKIE[MAEGLER_COOKIE] ?? '');

    if (!preg_match('/^[a-f0-9]{64}$/', $cookie)) {
        return $cache = null;
    }

    global $pdo;

    if (!isset($pdo)) {
        require_once __DIR__ . '/db.php';
    }

    $stmt = $pdo->prepare(
        'SELECT * FROM maegleradgang
          WHERE session_hash = :h AND lukket_at IS NULL AND udloeber_at > NOW() LIMIT 1'
    );
    $stmt->execute([':h' => hash('sha256', $cookie)]);
    $row = $stmt->fetch();

    if (!$row) {
        // Udløbet, lukket eller erstattet af et nyt link: ryd cookien.
        maegler_cookie('', 0);

        return $cache = null;
    }

    return $cache = $row;
}

/** Må den besøgende hente foreningens dokumenter? Medlem eller mægler. */
function maegler_eller_medlem(): bool
{
    return auth_check() || maegler_aktiv() !== null;
}

/**
 * Logger ind med koden fra linket. Linket virker kun første gang, der
 * klikkes på det; bagefter er mægleren logget ind i den browser, til
 * adgangen udløber.
 *
 * Returnerer 'ok', 'brugt' (linket er åbnet før), 'udloebet' (udløbet
 * eller lukket) eller 'ukendt'.
 */
function maegler_log_ind(PDO $pdo, string $token): string
{
    $token = maegler_rens_kode($token);

    if ($token === '') {
        return 'ukendt';
    }

    $stmt = $pdo->prepare(
        'SELECT id, lukket_at, udloeber_at > NOW() AS gyldig
           FROM maegleradgang WHERE token_hash = :h LIMIT 1'
    );
    $stmt->execute([':h' => hash('sha256', $token)]);
    $row = $stmt->fetch();

    if (!$row) {
        return 'ukendt';
    }

    if ($row['lukket_at'] !== null || !(int)$row['gyldig']) {
        return 'udloebet';
    }

    // Linket brændes i samme UPDATE, som giver adgang — så kan to klik
    // samtidig ikke begge komme igennem. Cookiens hash gemmes samtidig.
    $cookie = bin2hex(random_bytes(32));
    $braend = $pdo->prepare(
        'UPDATE maegleradgang
            SET antal_brug = antal_brug + 1, sidst_brugt_at = NOW(), foerste_brug_at = NOW(),
                session_hash = :s
          WHERE id = :id AND foerste_brug_at IS NULL AND lukket_at IS NULL AND udloeber_at > NOW()'
    );
    $braend->execute([':s' => hash('sha256', $cookie), ':id' => (int)$row['id']]);

    if ($braend->rowCount() !== 1) {
        return 'brugt';
    }

    // Udløbet regnes af databasen, så PHP's og MySQL's tidszoner ikke
    // kan komme til at give cookien forkert levetid.
    $udloeber = (int)$pdo->query(
        'SELECT UNIX_TIMESTAMP(udloeber_at) FROM maegleradgang WHERE id = ' . (int)$row['id']
    )->fetchColumn();

    maegler_cookie($cookie, $udloeber);

    return 'ok';
}

/**
 * Logger mægleren ud. Cookien slettes, og dens hash fjernes, så en kopi
 * af cookien heller ikke virker. Et medlemslogin i samme browser røres ikke.
 */
function maegler_log_ud(PDO $pdo): void
{
    $cookie = (string)($_COOKIE[MAEGLER_COOKIE] ?? '');

    if (preg_match('/^[a-f0-9]{64}$/', $cookie)) {
        $pdo->prepare('UPDATE maegleradgang SET session_hash = NULL WHERE session_hash = :h')
            ->execute([':h' => hash('sha256', $cookie)]);
    }

    maegler_cookie('', 0);
}

/** Noterer en sidevisning, så bestyrelsen kan se, at linket bliver brugt. */
function maegler_noter_visning(PDO $pdo, int $id): void
{
    $pdo->prepare('UPDATE maegleradgang SET sidst_brugt_at = NOW() WHERE id = :id')
        ->execute([':id' => $id]);
}

/**
 * Opretter et nyt link og sender det. Andre åbne links til samme mail
 * lukkes, så der kun er ét i omløb pr. mægler.
 *
 * Gemmes først, når mailen er sendt. Returnerer ['ok', 'fejl', 'udloeber'].
 */
function maegler_send(PDO $pdo, array $felter, string $base, array $afsender): array
{
    $mail = beboer_mail((string)($felter['mail'] ?? ''));
    $navn = mb_substr(trim((string)($felter['navn'] ?? '')), 0, 255);
    $firma = mb_substr(trim((string)($felter['firma'] ?? '')), 0, 255);
    $ejendom = mb_substr(trim((string)($felter['ejendom'] ?? '')), 0, 255);

    if ($mail === '') {
        return ['ok' => false, 'fejl' => 'Skriv en gyldig mailadresse til mægleren.', 'udloeber' => ''];
    }

    $token = maegler_ny_kode();
    $pdo->beginTransaction();

    try {
        $pdo->prepare(
            'UPDATE maegleradgang SET lukket_at = NOW()
              WHERE mail = :m AND lukket_at IS NULL AND udloeber_at > NOW()'
        )->execute([':m' => $mail]);

        $pdo->prepare(
            'INSERT INTO maegleradgang
                (mail, navn, firma, ejendom, token_hash, udloeber_at, oprettet_af, oprettet_navn)
             VALUES (:m, :n, :f, :e, :h, NOW() + INTERVAL ' . MAEGLER_TIMER . ' HOUR, :af, :afn)'
        )->execute([
            ':m' => $mail, ':n' => $navn, ':f' => $firma, ':e' => $ejendom,
            ':h' => hash('sha256', $token),
            ':af' => (int)($afsender['id'] ?? 0) ?: null,
            ':afn' => (string)($afsender['display_name'] ?? ''),
        ]);

        $id = (int)$pdo->lastInsertId();
        $udloeber = (string)$pdo->query('SELECT udloeber_at FROM maegleradgang WHERE id = ' . $id)->fetchColumn();
        $link = maegler_link($base, $token);

        if (!maegler_send_mail($mail, $navn, $ejendom, $link, $udloeber)) {
            $pdo->rollBack();

            return ['ok' => false, 'fejl' => 'Mailen til ' . $mail . ' kunne ikke sendes. Intet er ændret.', 'udloeber' => ''];
        }

        $pdo->commit();
    } catch (Throwable $t) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log('maegler_send: ' . $t->getMessage());

        return ['ok' => false, 'fejl' => 'Noget gik galt. Intet er ændret.', 'udloeber' => ''];
    }

    return ['ok' => true, 'fejl' => '', 'udloeber' => $udloeber, 'mail' => $mail];
}

/** Lukker et link før tid. */
function maegler_luk(PDO $pdo, int $id): void
{
    $pdo->prepare('UPDATE maegleradgang SET lukket_at = NOW() WHERE id = :id AND lukket_at IS NULL')
        ->execute([':id' => $id]);
}

/** De seneste links til listen på admin.php. Aktive først. */
function maegler_liste(PDO $pdo, int $antal = 15): array
{
    return $pdo->query(
        'SELECT *, (lukket_at IS NULL AND udloeber_at > NOW()) AS aktiv
           FROM maegleradgang
          ORDER BY aktiv DESC, created_at DESC
          LIMIT ' . max(1, $antal)
    )->fetchAll();
}

/** "fredag 5. december kl. 14.30" — til mail og side. */
function maegler_tid(string $datetime): string
{
    $t = strtotime($datetime);

    if ($t === false) {
        return $datetime;
    }

    $dage = ['søndag', 'mandag', 'tirsdag', 'onsdag', 'torsdag', 'fredag', 'lørdag'];
    $maaneder = ['', 'januar', 'februar', 'marts', 'april', 'maj', 'juni', 'juli',
                 'august', 'september', 'oktober', 'november', 'december'];

    return $dage[(int)date('w', $t)] . ' ' . (int)date('j', $t) . '. '
        . $maaneder[(int)date('n', $t)] . ' kl. ' . date('H.i', $t);
}

/** Sender linket. Returnerer true, hvis mailen gik af. */
function maegler_send_mail(string $mail, string $navn, string $ejendom, string $link, string $udloeber): bool
{
    [$emne, $tekst, $html] = maegler_mail_indhold($navn, $ejendom, $link, $udloeber);
    $svar = mail_send([$mail], $emne, $tekst, $html, ['logo' => MAIL_LOGO]);

    return ($svar['ok'] ?? 0) > 0;
}

/** Mailens emne, tekst og HTML — adskilt fra afsendelsen, så den kan ses først. */
function maegler_mail_indhold(string $navn, string $ejendom, string $link, string $udloeber): array
{
    require_once __DIR__ . '/mail.php';

    $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    $hilsen = $navn !== '' ? 'Kære ' . $navn : 'Kære ejendomsmægler';
    $til = maegler_tid($udloeber);
    $om = $ejendom !== '' ? ' i forbindelse med salget af ' . $ejendom : '';

    $emne = 'Mægleradgang til Grundejerforeningen Hesselbjerg Nord';

    $tekst = $hilsen . "\n\n"
        . 'Her er din personlige adgang til Grundejerforeningen Hesselbjerg Nords '
        . 'materiale for ejendomsmæglere' . $om . ".\n\n"
        . "VIGTIGT: LINKET VIRKER KUN ÉN GANG\n"
        . "Det holder op med at virke, første gang du klikker på det. Åbn det "
        . "derfor på den computer eller telefon, hvor du vil læse materialet. "
        . "Du er derefter logget ind i den browser til " . $til . " — også selvom "
        . "du lukker den imellem.\n\n"
        . "Åbn dette link:\n" . $link . "\n\n"
        . "Skal du bruge materialet på en anden computer, eller skal en kollega "
        . "også se det, så skriv til os, så sender vi et nyt link. Linket er "
        . "personligt, så send det ikke videre.\n\n"
        . "Du finder vedtægter, regnskaber, budgetter, referater og dagsordener "
        . "fra generalforsamlingerne, som du kan hente og give videre til køber.\n\n"
        . "Har du brug for mere tid eller andre oplysninger, så skriv til "
        . "bestyrelsen@hesselbjergnord.dk.\n\n"
        . "Venlig hilsen\nBestyrelsen\nGrundejerforeningen Hesselbjerg Nord";

    $html = mail_brev_html(
        $emne,
        $hilsen,
        ['Her er din personlige adgang til Grundejerforeningen Hesselbjerg Nords materiale for '
            . 'ejendomsmæglere' . ($ejendom !== '' ? ' i forbindelse med salget af <b>' . $e($ejendom) . '</b>' : '') . '.',
         // Advarslen står i en farvet boks lige over knappen, så den ikke
         // kan overses.
         '<span style="display:block;background:#fff4e0;border:1px solid #f0c27a;border-left:5px solid #e39a2d;'
            . 'border-radius:10px;padding:14px 16px;color:#5a3d10;">'
            . '<b style="display:block;font-size:17px;margin-bottom:4px;">Linket virker kun én gang</b>'
            . 'Det holder op med at virke, første gang du klikker på det. Åbn det derfor på den '
            . 'computer eller telefon, hvor du vil læse materialet. Du er derefter logget ind i '
            . 'den browser til <b>' . $e($til) . '</b> — også selvom du lukker den imellem.</span>'],
        'Se foreningens materiale',
        $link,
        [
            'Skal du bruge materialet på en anden computer, eller skal en kollega også se det, '
                . 'så skriv til os, så sender vi et nyt link. Linket er personligt, så send det ikke videre.',
            'Du finder vedtægter, regnskaber, budgetter, referater og dagsordener fra '
                . 'generalforsamlingerne, som du kan hente og give videre til køber.',
            'Har du brug for mere tid eller andre oplysninger, så skriv til '
                . '<a href="mailto:bestyrelsen@hesselbjergnord.dk" style="color:#2f7fb8;">'
                . 'bestyrelsen@hesselbjergnord.dk</a>.',
        ]
    );

    return [$emne, $tekst, $html];
}
