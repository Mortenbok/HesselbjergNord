<?php
/**
 * Beboerkartoteket — foreningens register over, hvem der bor hvor.
 *
 * Kartoteket fyldes to steder fra:
 *   1. Bestyrelsen lægger regnearket op én gang på beboer-import.php.
 *   2. Derefter skriver ny-beboer.php nye beboere direkte herind.
 *
 * Når en ny beboer har udfyldt formularen, får vedkommende en mail med et
 * link. Linket fører til beboer-oplysninger.php, hvor resten af oplysningerne
 * udfyldes — hjemmeadresse, postnummer og by. Det er derfor kun det
 * allermest nødvendige, der skal skrives på selve tilmeldingssiden.
 *
 * INDEHOLDER PERSONOPLYSNINGER. Tabellen må kun ses af bestyrelsen, og
 * regnearket må ikke lægges i git — depotet er offentligt.
 */

require_once __DIR__ . '/adresser.php';
require_once __DIR__ . '/sms.php';   // beboer_modtagere() bruger sms_msisdn()

/** Hvor længe et link fra bekræftelsesmailen virker. */
const BEBOER_TOKEN_DAGE = 30;

/** Hvor længe QR-linket på et printet telefonbrev virker. */
const BEBOER_TLF_DAGE = 180;

/** Tegn i QR-linkets kode — uden dem, der kan forveksles (0/o, 1/l/i). */
const BEBOER_TLF_TEGN = 'abcdefghjkmnpqrstuvwxyz23456789';

/**
 * Kartotekets felter — ét sted, som både importen, listen og rettesiden
 * retter sig efter.
 *
 * Nøglen er kolonnen i databasen, 'ark' er overskriften i regnearket, og
 * 'navn' er det, der står på skærmen. Kommer der en kolonne til i arket,
 * skal den tilføjes her OG i CREATE TABLE i includes/db.php.
 */
const BEBOER_FELTER = [
    'forhold' => ['ark' => 'Forhold', 'navn' => 'Forhold', 'type' => 'valg'],
    'sommerhusadresse' => ['ark' => 'Sommerhusadresse', 'navn' => 'Sommerhusadresse', 'type' => 'tekst'],
    'vej' => ['ark' => 'Vej', 'navn' => 'Vej', 'type' => 'tekst'],
    'nr' => ['ark' => 'Nr', 'navn' => 'Nr.', 'type' => 'kort'],
    'bestyrelse' => ['ark' => 'Bestyrelse', 'navn' => 'I bestyrelsen', 'type' => 'ja-nej'],
    'kontaktperson' => ['ark' => 'Kontaktperson', 'navn' => 'Kontaktperson', 'type' => 'tekst'],
    'hjemmeadresse' => ['ark' => 'Hjemmeadresse', 'navn' => 'Hjemmeadresse', 'type' => 'tekst'],
    'sted' => ['ark' => 'Sted', 'navn' => 'Sted', 'type' => 'tekst'],
    'postnr' => ['ark' => 'Postnr', 'navn' => 'Postnr.', 'type' => 'kort'],
    'by' => ['ark' => 'By', 'navn' => 'By', 'type' => 'tekst'],
    'land' => ['ark' => 'Land', 'navn' => 'Land', 'type' => 'tekst'],
    'mail' => ['ark' => 'Mail', 'navn' => 'Mail', 'type' => 'mail'],
    'mail2' => ['ark' => 'Mail 2', 'navn' => 'Mail 2', 'type' => 'mail'],
    'telefon' => ['ark' => 'Telefon', 'navn' => 'Telefon', 'type' => 'kort'],
    'telefon2' => ['ark' => 'Telefon 2', 'navn' => 'Telefon 2', 'type' => 'kort'],
    'rolle' => ['ark' => 'Rolle', 'navn' => 'Rolle i bestyrelsen', 'type' => 'tekst'],
];

/** Kolonnen 'by' er et reserveret ord i MySQL og skal i backticks. */
function beboer_kolonne(string $felt): string
{
    return $felt === 'by' ? '`by`' : $felt;
}

/** Felterne, som de skrives i en SELECT/INSERT. */
function beboer_kolonner(): array
{
    return array_map('beboer_kolonne', array_keys(BEBOER_FELTER));
}

/**
 * Hvilken rolle hører mailadressen til ifølge beboerkartoteket?
 *
 * Returnerer 'bestyrelse', 'medlem' — eller null, hvis mailen slet ikke står
 * i kartoteket. Null betyder "ingen mening", ikke "menigt medlem": så skal
 * en eksisterende rolle have lov at blive stående.
 *
 * Både mail og mail2 tæller, og står den samme adresse på flere rækker —
 * en som ejer, en som medejer — vinder den med bestyrelsesflaget.
 */
function beboer_rolle_for_mail(PDO $pdo, string $mail): ?string
{
    $mail = mb_strtolower(trim($mail));

    if ($mail === '') {
        return null;
    }

    // To pladsholdere til den samme værdi. db.php slår PDO's egen
    // efterligning fra (ATTR_EMULATE_PREPARES = false), og så kan MySQL ikke
    // genbruge et navngivet felt to steder i samme sætning.
    $stmt = $pdo->prepare(
        'SELECT bestyrelse FROM beboerkartotek
          WHERE mail = :mail1 OR mail2 = :mail2
          ORDER BY bestyrelse DESC
          LIMIT 1'
    );
    $stmt->execute([':mail1' => $mail, ':mail2' => $mail]);
    $raekke = $stmt->fetch();

    if (!$raekke) {
        return null;
    }

    return (int)$raekke['bestyrelse'] === 1 ? 'bestyrelse' : 'medlem';
}

/** Hvor mange aktive bestyrelseslogins findes der? */
function beboer_antal_bestyrelse(PDO $pdo, int $undtagenId = 0): int
{
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM users
          WHERE role = 'bestyrelse' AND is_active = 1 AND id <> :id"
    );
    $stmt->execute([':id' => $undtagenId]);

    return (int)$stmt->fetchColumn();
}

/** Kun bestyrelsen må se og rette i kartoteket. */
function beboer_can_manage(?array $user): bool
{
    return is_array($user) && ($user['role'] ?? '') === 'bestyrelse';
}

/** Kort for htmlspecialchars. */
function beboer_e(?string $v): string
{
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

/** Et nyt, uglemmeligt token til bekræftelseslinket. */
function beboer_nyt_token(): string
{
    return bin2hex(random_bytes(16));
}

/** Slår en beboer op på token fra mailen. */
function beboer_find_token(PDO $pdo, string $token): ?array
{
    $token = preg_replace('/[^a-f0-9]/i', '', $token) ?? '';

    if (strlen($token) !== 32) {
        return null;
    }

    $stmt = $pdo->prepare(
        'SELECT * FROM beboerkartotek
          WHERE token = :t AND token_udloeb > NOW()
          LIMIT 1'
    );
    $stmt->execute([':t' => $token]);
    $r = $stmt->fetch();

    return $r ?: null;
}

/**
 * Opretter en ny beboer fra tilmeldingsformularen.
 *
 * Returnerer ['ok' => bool, 'fejl' => string, 'id' => int, 'token' => string].
 */
function beboer_opret(PDO $pdo, array $data): array
{
    $stmt = $pdo->prepare(
        'INSERT INTO beboerkartotek
            (forhold, sommerhusadresse, vej, nr, kontaktperson, mail, telefon,
             flyttet_ind, noter, kilde, status, token, token_udloeb, created_at)
         VALUES
            (:forhold, :adresse, :vej, :nr, :navn, :mail, :telefon,
             :flyttet_ind, :noter, :kilde, :status, :token, :udloeb, NOW())'
    );

    $token = beboer_nyt_token();

    $stmt->execute([
        ':forhold' => 'ejer',
        ':adresse' => $data['adresse'],
        ':vej' => $data['vej'],
        ':nr' => $data['nr'],
        ':navn' => $data['navn'],
        ':mail' => mb_strtolower($data['mail']),
        ':telefon' => $data['telefon'],
        ':flyttet_ind' => $data['flyttet_ind'] !== '' ? $data['flyttet_ind'] : null,
        ':noter' => $data['noter'],
        ':kilde' => 'ny-beboer',
        ':status' => 'afventer_oplysninger',
        ':token' => $token,
        ':udloeb' => date('Y-m-d H:i:s', strtotime('+' . BEBOER_TOKEN_DAGE . ' days')),
    ]);

    return ['ok' => true, 'fejl' => '', 'id' => (int)$pdo->lastInsertId(), 'token' => $token];
}

/** Gemmer de oplysninger, beboeren selv udfylder bagefter. */
function beboer_gem_oplysninger(PDO $pdo, int $id, array $data): void
{
    $stmt = $pdo->prepare(
        'UPDATE beboerkartotek
            SET hjemmeadresse = :hjem, postnr = :postnr, `by` = :by, land = :land,
                mail2 = :mail2, telefon2 = :telefon2,
                status = :status, bekraeftet_at = NOW(), token = NULL, token_udloeb = NULL
          WHERE id = :id'
    );

    $stmt->execute([
        ':hjem' => $data['hjemmeadresse'],
        ':postnr' => $data['postnr'],
        ':by' => $data['by'],
        ':land' => $data['land'],
        ':mail2' => mb_strtolower($data['mail2']),
        ':telefon2' => $data['telefon2'],
        ':status' => 'aktiv',
        ':id' => $id,
    ]);
}

/**
 * Personer uden telefonnummer — dem, der skal have et QR-brev. Sorteret
 * efter sommerhusadresse.
 */
function beboer_uden_telefon(PDO $pdo): array
{
    $raekker = $pdo->query(
        "SELECT * FROM beboerkartotek
          WHERE TRIM(telefon) = '' AND TRIM(telefon2) = ''"
    )->fetchAll();

    usort($raekker, static fn($a, $b) => strnatcasecmp($a['sommerhusadresse'], $b['sommerhusadresse'])
        ?: ($a['forhold'] === 'ejer' ? 0 : 1) <=> ($b['forhold'] === 'ejer' ? 0 : 1));

    return $raekker;
}

/**
 * Personens kode til QR-linket. En gyldig kode genbruges, så et brev, der
 * printes igen, har samme kode som det første. Ellers laves en ny, og den
 * virker i BEBOER_TLF_DAGE dage. 16 tegn af 31 mulige — umulig at gætte.
 */
function beboer_tlf_kode(PDO $pdo, array $p): string
{
    if (!empty($p['tlf_kode']) && $p['tlf_kode_udloeb'] !== null && strtotime($p['tlf_kode_udloeb']) > time() + 30 * 86400) {
        return (string)$p['tlf_kode'];
    }

    $kode = '';

    for ($i = 0; $i < 16; $i++) {
        $kode .= BEBOER_TLF_TEGN[random_int(0, strlen(BEBOER_TLF_TEGN) - 1)];
    }

    $pdo->prepare('UPDATE beboerkartotek SET tlf_kode = :k, tlf_kode_udloeb = :u WHERE id = :id')
        ->execute([':k' => $kode, ':u' => date('Y-m-d H:i:s', strtotime('+' . BEBOER_TLF_DAGE . ' days')), ':id' => (int)$p['id']]);

    return $kode;
}

/** Personen bag koden fra QR-linket, eller null, hvis koden er forkert eller udløbet. */
function beboer_find_tlf_kode(PDO $pdo, string $kode): ?array
{
    $kode = strtolower(preg_replace('/[^A-Za-z0-9]/', '', $kode) ?? '');

    if (strlen($kode) !== 16) {
        return null;
    }

    $stmt = $pdo->prepare('SELECT * FROM beboerkartotek WHERE tlf_kode = :k AND tlf_kode_udloeb > NOW() LIMIT 1');
    $stmt->execute([':k' => $kode]);
    $r = $stmt->fetch();

    return $r ?: null;
}

/** Adressen på det link, beboeren får i mailen. */
function beboer_link(string $token): string
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

    $base = ($https ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? 'hesselbjergnord.dk');
    $base .= rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\');

    return $base . '/beboer-oplysninger.php?t=' . $token;
}

/**
 * Sender bekræftelsesmailen.
 *
 * Returnerer true, hvis mailen kom af sted. Slår den fejl, må tilmeldingen
 * IKKE gå tabt — beboeren får linket på skærmen i stedet.
 */
function beboer_send_bekraeftelse(string $navn, string $mail, string $adresse, string $token): bool
{
    $link = beboer_link($token);

    $emne = 'Velkommen til Grundejerforeningen Hesselbjerg Nord';

    $tekst = "Hej " . $navn . "\n\n"
        . "Tak for din tilmelding. Vi har noteret dig på " . $adresse . ".\n\n"
        . "Der mangler kun ét skridt: vi skal bruge din hjemmeadresse, så vi kan "
        . "sende indkaldelsen til generalforsamlingen og opkrævningen af kontingent "
        . "det rigtige sted hen.\n\n"
        . "Udfyld resten her:\n"
        . $link . "\n\n"
        . "Linket virker i " . BEBOER_TOKEN_DAGE . " dage. Har du spørgsmål, så svar "
        . "blot på denne mail.\n\n"
        . "Venlig hilsen\n"
        . "Bestyrelsen\n"
        . "Grundejerforeningen Hesselbjerg Nord";

    $svar = mail_send([$mail], $emne, $tekst);

    return ($svar['ok'] ?? 0) > 0;
}

/**
 * Renser en mailadresse og siger fra, hvis den ikke kan bruges.
 *
 * Returnerer adressen med små bogstaver, eller tom streng hvis den ikke
 * er en gyldig adresse.
 *
 * Regneark efterlader tegn, man ikke kan se: Google Sheets og Word sætter
 * gerne et HÅRDT mellemrum (U+00A0) ind, og kopierer man fra en mail,
 * følger der nogle gange et nul-bredde-tegn med. De ligner ingenting på
 * skærmen, men gør adressen ugyldig — og så blev beboeren hidtil sprunget
 * stille over, uden at nogen kunne se hvorfor.
 */
function beboer_mail(string $raa): string
{
    // Alle slags mellemrum — også de usynlige — bliver til ingenting.
    $ren = preg_replace('/[\p{Z}\x{200B}-\x{200D}\x{FEFF}\s]+/u', '', $raa) ?? '';
    $ren = mb_strtolower($ren);

    return filter_var($ren, FILTER_VALIDATE_EMAIL) ? $ren : '';
}

/**
 * Kan rækken nås på den kanal?
 *
 * Returnerer en liste med det, der er galt — tom liste betyder, at alt er
 * i orden. Bruges af admin.php til at mærke de rækker, der ikke
 * kan modtage noget.
 */
function beboer_problemer(array $raekke): array
{
    $ud = [];

    foreach (['mail' => 'Mail', 'mail2' => 'Mail 2'] as $felt => $navn) {
        $raa = trim((string)($raekke[$felt] ?? ''));

        if ($raa !== '' && beboer_mail($raa) === '') {
            $ud[] = $navn . ' kan ikke bruges';
        }
    }

    foreach (['telefon' => 'Telefon', 'telefon2' => 'Telefon 2'] as $felt => $navn) {
        $raa = trim((string)($raekke[$felt] ?? ''));

        if ($raa !== '' && sms_msisdn($raa) === null) {
            $ud[] = $navn . ' kan ikke bruges til SMS';
        }
    }

    return $ud;
}

/**
 * Modtagere til en udsendelse, hentet i beboerkartoteket.
 *
 * Det er kartoteket, der er foreningens register — den gamle
 * residents-tabel bliver ikke længere fyldt. Både mail og mail2 tæller,
 * og det samme gør telefon og telefon2: står der to voksne på adressen,
 * skal de begge kunne nås.
 *
 * Nøglen er selve kontaktoplysningen, så den samme mailadresse kun får
 * beskeden én gang, også selv om den står på flere rækker. Ejeren står
 * først, så det er ejerens navn, der bruges i hilsenen.
 *
 * $kanal er 'mail' eller 'sms'. $kunBestyrelse begrænser til de rækker,
 * der har bestyrelsesflaget.
 */
function beboer_modtagere(PDO $pdo, string $kanal, bool $kunBestyrelse = false): array
{
    $sql = 'SELECT id, kontaktperson, sommerhusadresse, mail, mail2, telefon, telefon2
              FROM beboerkartotek';

    if ($kunBestyrelse) {
        $sql .= ' WHERE bestyrelse = 1';
    }

    $sql .= ' ORDER BY forhold, id';

    $felter = $kanal === 'sms' ? ['telefon', 'telefon2'] : ['mail', 'mail2'];
    $ud = [];

    foreach ($pdo->query($sql)->fetchAll() as $r) {
        foreach ($felter as $felt) {
            $raa = trim((string)$r[$felt]);

            if ($raa === '') {
                continue;
            }

            if ($kanal === 'sms') {
                $noegle = sms_msisdn($raa);

                if ($noegle === null) {
                    continue;
                }

                $mail = '';
                $msisdn = $noegle;
            } else {
                $noegle = beboer_mail($raa);

                if ($noegle === '') {
                    continue;
                }

                $mail = $noegle;
                $msisdn = '';
            }

            // Først fundne vinder: rækkefølgen sætter ejeren forrest.
            if (isset($ud[$noegle])) {
                continue;
            }

            $ud[$noegle] = [
                'beboer_id' => (int)$r['id'],
                'navn' => trim((string)$r['kontaktperson']),
                'adresse' => trim((string)$r['sommerhusadresse']),
                'email' => $mail,
                'msisdn' => $msisdn,
            ];
        }
    }

    return array_values($ud);
}

/** Hvor mange kan nås på hver kanal? Til tallene på siden. */
function beboer_antal_modtagere(PDO $pdo, bool $kunBestyrelse = false): array
{
    return [
        'mail' => count(beboer_modtagere($pdo, 'mail', $kunBestyrelse)),
        'sms' => count(beboer_modtagere($pdo, 'sms', $kunBestyrelse)),
    ];
}
