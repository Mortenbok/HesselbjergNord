<?php
/**
 * Databaseforbindelse + automatisk oprettelse af tabeller.
 *
 * Skemaet vedligeholdes i ../database/schema.sql. Tabellerne oprettes også
 * herfra, så siden virker på et frisk hostingmiljø uden manuel import.
 */

// Adgangen til databasen står i includes/config.local.php, som ikke er i
// git — depotet er offentligt. Se config.local.example.php.
$dbConfig = is_readable(__DIR__ . '/config.local.php') ? (array)require __DIR__ . '/config.local.php' : [];

if (($dbConfig['db_pass'] ?? '') === '') {
    error_log('db.php: db_pass mangler i includes/config.local.php');
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Siden kan ikke få forbindelse til databasen lige nu.');
}

$host = (string)($dbConfig['db_host'] ?? 'mysql37.unoeuro.com');
$port = (int)($dbConfig['db_port'] ?? 3306);
$dbname = (string)($dbConfig['db_name'] ?? 'hesselbjergnord_dk_db');
$username = (string)($dbConfig['db_user'] ?? 'hesselbjergnord_dk');
$password = (string)$dbConfig['db_pass'];
unset($dbConfig);

$options = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
];

try {
    $pdo = new PDO(
        'mysql:host=' . $host . ';port=' . $port . ';dbname=' . $dbname . ';charset=utf8mb4',
        $username,
        $password,
        $options
    );

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS users (
            id INT NOT NULL AUTO_INCREMENT,
            username VARCHAR(64) NOT NULL,
            display_name VARCHAR(255) NOT NULL,
            password_hash VARCHAR(255) NOT NULL,
            role ENUM('bestyrelse', 'medlem') NOT NULL DEFAULT 'medlem',
            address VARCHAR(255) NOT NULL DEFAULT '',
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            last_login_at DATETIME NULL DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uniq_users_username (username)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS member_photos (
            id INT NOT NULL AUTO_INCREMENT,
            user_id INT NULL DEFAULT NULL,
            member_name VARCHAR(255) NOT NULL DEFAULT 'Medlem',
            file_name VARCHAR(255) NOT NULL,
            original_name VARCHAR(255) NOT NULL,
            mime_type VARCHAR(64) NOT NULL DEFAULT 'image/jpeg',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uniq_member_photos_file (file_name),
            KEY idx_member_photos_user (user_id),
            KEY idx_member_photos_created (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS documents (
            id INT NOT NULL AUTO_INCREMENT,
            category ENUM('dagsorden', 'referat', 'regnskab', 'bestyrelse') NOT NULL,
            doc_year SMALLINT NOT NULL,
            title VARCHAR(255) NOT NULL,
            file_name VARCHAR(255) NOT NULL,
            original_name VARCHAR(255) NOT NULL,
            mime_type VARCHAR(128) NOT NULL DEFAULT 'application/pdf',
            file_size INT NOT NULL DEFAULT 0,
            uploaded_by INT NULL DEFAULT NULL,
            uploader_name VARCHAR(255) NOT NULL DEFAULT 'Bestyrelsen',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uniq_documents_file (file_name),
            KEY idx_documents_category (category, doc_year),
            KEY idx_documents_user (uploaded_by)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");


    // Arkivet havde før to mapper (generalforsamling, regnskab) på hver sin
    // side. Nu er der tre mapper på én side: dagsorden, referat, regnskab.
    //
    // ENUM'en udvides FØRST med både de gamle og de nye værdier. Skiftede den
    // direkte til de nye, ville eksisterende rækker med 'generalforsamling'
    // blive ugyldige midt i omlægningen. Derefter flyttes de rækker over i
    // 'referat', og til sidst strammes ENUM'en til de tre mapper.
    $docCategory = $pdo->query("SHOW COLUMNS FROM documents LIKE 'category'")->fetch();

    if ($docCategory && strpos($docCategory['Type'], "'generalforsamling'") !== false) {
        $pdo->exec("ALTER TABLE documents MODIFY category
            ENUM('generalforsamling', 'regnskab', 'dagsorden', 'referat') NOT NULL");

        $pdo->exec("UPDATE documents SET category = 'referat' WHERE category = 'generalforsamling'");

        $pdo->exec("ALTER TABLE documents MODIFY category
            ENUM('dagsorden', 'referat', 'regnskab') NOT NULL");
        $docCategory = $pdo->query("SHOW COLUMNS FROM documents LIKE 'category'")->fetch();
    }

    // Mappen "Bestyrelsesmøder" (kun for medlemmer) — ENUM'en udvides, rækkerne røres ikke.
    if ($docCategory && strpos($docCategory['Type'], "'bestyrelse'") === false) {
        $pdo->exec("ALTER TABLE documents MODIFY category
            ENUM('dagsorden', 'referat', 'regnskab', 'bestyrelse') NOT NULL");
    }

    // Brugere hører til en adresse, så et adgangskort kan se, om kontoen
    // tilhører den husstand, kortet er delt ud til.
    $userCols = $pdo->query('SHOW COLUMNS FROM users')->fetchAll(PDO::FETCH_COLUMN, 0);

    if (!in_array('address', $userCols, true)) {
        $pdo->exec("ALTER TABLE users ADD COLUMN address VARCHAR(255) NOT NULL DEFAULT '' AFTER role");
        $pdo->exec('ALTER TABLE users ADD KEY idx_users_address (address)');
    }

    // ---------------------------------------------------------------------
    // adgangskort — ét kort pr. husstand, uddelt som postkort med QR-kode
    // ---------------------------------------------------------------------
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS adgangskort (
            id INT NOT NULL AUTO_INCREMENT,
            adresse VARCHAR(255) NOT NULL,
            kode CHAR(8) NOT NULL,
            spaerret TINYINT(1) NOT NULL DEFAULT 0,
            antal_brug INT NOT NULL DEFAULT 0,
            sidst_brugt DATETIME NULL DEFAULT NULL,
            sendt_at DATETIME NULL DEFAULT NULL,
            sendt_antal INT NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uniq_adgangskort_kode (kode),
            UNIQUE KEY uniq_adgangskort_adresse (adresse)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // Første gang laves ét kort pr. husstand fra listen i husstande.php.
    // Derefter styres koderne kun fra admin.php — her røres de ikke.
    if ((int)$pdo->query('SELECT COUNT(*) FROM adgangskort')->fetchColumn() === 0) {
        require_once __DIR__ . '/husstande.php';
        require_once __DIR__ . '/adgang.php';

        $saet = $pdo->prepare('INSERT INTO adgangskort (adresse, kode) VALUES (:a, :k)');
        $brugte = [];

        foreach (HBN_HUSSTANDE as $adresse) {
            // Koden skal være unik; gentag indtil der er fundet en ledig.
            do {
                $kode = adgang_ny_kode();
            } while (isset($brugte[$kode]));

            $brugte[$kode] = true;
            $saet->execute([':a' => $adresse, ':k' => $kode]);
        }
    }

    // Kortene kan sendes ud på mail, og det skal kunne ses hvornår —
    // ellers kan en udsendelse til 200 husstande ikke genoptages, hvis
    // den bliver afbrudt undervejs.
    $akCols = $pdo->query('SHOW COLUMNS FROM adgangskort')->fetchAll(PDO::FETCH_COLUMN, 0);

    if (!in_array('sendt_at', $akCols, true)) {
        $pdo->exec('ALTER TABLE adgangskort
            ADD COLUMN sendt_at DATETIME NULL DEFAULT NULL AFTER sidst_brugt,
            ADD COLUMN sendt_antal INT NOT NULL DEFAULT 0 AFTER sendt_at');
    }

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS aarshjul (
            id INT NOT NULL AUTO_INCREMENT,
            kategori ENUM('bestyrelsen', 'generalforsamling', 'socialt', 'andet') NOT NULL,
            titel VARCHAR(200) NOT NULL,
            tidspunkt VARCHAR(120) NOT NULL DEFAULT '',
            maaned TINYINT NULL DEFAULT NULL,
            beregning VARCHAR(40) NOT NULL DEFAULT '',
            beskrivelse TEXT NOT NULL,
            sortering SMALLINT NOT NULL DEFAULT 0,
            updated_at DATETIME NULL DEFAULT NULL,
            updated_by VARCHAR(255) NOT NULL DEFAULT '',
            PRIMARY KEY (id),
            KEY idx_aarshjul_sort (sortering)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // "Andet" kom til efter, at tabellen var oprettet. Udvidelsen er ren
    // tilføjelse: ingen eksisterende rækker bliver ugyldige af den.
    $aarshjulKategori = $pdo->query("SHOW COLUMNS FROM aarshjul LIKE 'kategori'")->fetch();

    if ($aarshjulKategori && strpos($aarshjulKategori['Type'], "'andet'") === false) {
        $pdo->exec("ALTER TABLE aarshjul MODIFY kategori
            ENUM('bestyrelsen', 'generalforsamling', 'socialt', 'andet') NOT NULL");
    }

    // Årshjulet fyldes ud én gang med det, bestyrelsen oplyste. Derefter
    // rettes det kun fra aarshjul.php — her rives intet over.
    if ((int)$pdo->query('SELECT COUNT(*) FROM aarshjul')->fetchColumn() === 0) {
        $start = [
            ['bestyrelsen', 'Bestyrelsesmøde', 'Medio oktober', 10, '', '', 10],
            ['bestyrelsen', 'Bestyrelsesmøde', 'Marts/april', 3, '', '', 20],
            ['bestyrelsen', 'Bestyrelsesmøde', 'September — inden generalforsamlingen', 9, '', '', 30],
            ['bestyrelsen', 'Møder efter behov', 'Efter behov', null, '',
                'Holdes enten fysisk eller på Teams.', 40],

            ['generalforsamling', 'Generalforsamling', 'Sidste lørdag i august', 8,
                'sidste_loerdag_august',
                "Indkaldes mindst 14 dage før via mail og på Facebook.\n"
                . 'Bestyrelsen plejer at indkalde tre uger før.', 50],
            ['generalforsamling', 'Frist for forslag', '15. juni', 6, '',
                'Forslag, der ønskes behandlet på generalforsamlingen, skal være '
                . 'formanden i hænde senest 15. juni. Det står i § 6 i vedtægterne.', 60],
            ['generalforsamling', 'Påmindelse om forslagsfristen', 'April/maj', 4, '',
                'Bestyrelsen plejer at minde om fristen, når referatet sendes ud.', 70],

            ['socialt', 'Arbejdsdag', 'Lørdagen inden palmesøndag', null,
                'loerdag_foer_palmesoendag',
                'Holdes efter behov. Datoen følger påsken og flytter sig derfor '
                . 'fra år til år.', 80],
            ['socialt', 'Grillaften', 'Uge 29 eller 30', 7, '',
                'Indkaldes nogle få dage før, alt efter vejrudsigten.', 90],
        ];

        $saet = $pdo->prepare(
            'INSERT INTO aarshjul
                (kategori, titel, tidspunkt, maaned, beregning, beskrivelse, sortering)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );

        foreach ($start as $post) {
            $saet->execute($post);
        }
    }

    // ---------------------------------------------------------------------
    // beboerkartotek — hvem bor hvor
    // ---------------------------------------------------------------------
    // Fyldes først med bestyrelsens regneark (beboer-import.php) og derefter
    // af ny-beboer.php. INDEHOLDER PERSONOPLYSNINGER — kun bestyrelsen.
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS beboerkartotek (
            id INT NOT NULL AUTO_INCREMENT,
            forhold ENUM('ejer', 'medejer') NOT NULL DEFAULT 'ejer',
            sommerhusadresse VARCHAR(255) NOT NULL,
            vej VARCHAR(100) NOT NULL DEFAULT '',
            nr VARCHAR(10) NOT NULL DEFAULT '',
            bestyrelse TINYINT(1) NOT NULL DEFAULT 0,
            kontaktperson VARCHAR(255) NOT NULL,
            hjemmeadresse VARCHAR(255) NOT NULL DEFAULT '',
            sted VARCHAR(100) NOT NULL DEFAULT '',
            postnr VARCHAR(12) NOT NULL DEFAULT '',
            `by` VARCHAR(100) NOT NULL DEFAULT '',
            land VARCHAR(80) NOT NULL DEFAULT '',
            mail VARCHAR(255) NOT NULL DEFAULT '',
            mail2 VARCHAR(255) NOT NULL DEFAULT '',
            telefon VARCHAR(32) NOT NULL DEFAULT '',
            telefon2 VARCHAR(32) NOT NULL DEFAULT '',
            rolle VARCHAR(60) NOT NULL DEFAULT '',
            bfe VARCHAR(12) NOT NULL DEFAULT '',
            flyttet_ind DATE NULL DEFAULT NULL,
            noter TEXT NULL DEFAULT NULL,
            kilde ENUM('kartotek', 'ny-beboer') NOT NULL DEFAULT 'kartotek',
            status ENUM('aktiv', 'afventer_oplysninger') NOT NULL DEFAULT 'aktiv',
            token CHAR(32) NULL DEFAULT NULL,
            token_udloeb DATETIME NULL DEFAULT NULL,
            bekraeftet_at DATETIME NULL DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uniq_beboer_token (token),
            KEY idx_beboer_adresse (sommerhusadresse),
            KEY idx_beboer_mail (mail),
            KEY idx_beboer_status (status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // Kartoteket skal have præcis de kolonner, regnearket har. Tabellen kan
    // være oprettet efter en ældre udgave af arket, så den rettes til her.
    // Kolonnerne flyttes med ALTER og ikke ved at droppe tabellen — en
    // DROP ville tage alle rækker med sig, også dem beboerne selv har
    // oprettet gennem Ny beboer.
    $bk = $pdo->query('SHOW COLUMNS FROM beboerkartotek')->fetchAll(PDO::FETCH_COLUMN, 0);

    if (in_array('type', $bk, true) && !in_array('forhold', $bk, true)) {
        $pdo->exec("ALTER TABLE beboerkartotek
            CHANGE `type` forhold ENUM('ejer', 'medejer') NOT NULL DEFAULT 'ejer'");
    }

    if (!in_array('sted', $bk, true)) {
        $pdo->exec("ALTER TABLE beboerkartotek
            ADD COLUMN sted VARCHAR(100) NOT NULL DEFAULT '' AFTER hjemmeadresse");
    }

    // BFE-nummeret (Bestemt Fast Ejendom) bruges til at slå ejeren op på
    // nyt.ois.dk. Det står ikke i regnearket og udfyldes i hånden.
    // Hver person — ejer som medejer — har sin egen adgangskode, så en ny
    // kode til én ikke lukker de andre ude. Se admin_send_kode().
    if (!in_array('kode', $bk, true)) {
        $pdo->exec("ALTER TABLE beboerkartotek
            ADD COLUMN kode CHAR(8) NULL DEFAULT NULL AFTER bekraeftet_at,
            ADD COLUMN kode_sendt_at DATETIME NULL DEFAULT NULL AFTER kode,
            ADD COLUMN kode_sendt_antal INT NOT NULL DEFAULT 0 AFTER kode_sendt_at,
            ADD UNIQUE KEY uniq_beboer_kode (kode)");
    }

    // Koden kan kun bruges én gang. Når loginnet er oprettet, får rækken
    // et tidsstempel her, og koden afvises derefter. Koden bliver stående,
    // så den ikke kan blive udstedt til en anden.
    if (!in_array('kode_brugt_at', $bk, true)) {
        $pdo->exec("ALTER TABLE beboerkartotek
            ADD COLUMN kode_brugt_at DATETIME NULL DEFAULT NULL AFTER kode_sendt_antal");
    }

    // Personlige QR-links til dem, der mangler et telefonnummer. Koden står
    // på et printet brev og bruges én gang på telefon.php. Se
    // beboer_tlf_kode() i includes/beboer.php.
    if (!in_array('tlf_kode', $bk, true)) {
        $pdo->exec("ALTER TABLE beboerkartotek
            ADD COLUMN tlf_kode VARCHAR(16) NULL DEFAULT NULL AFTER kode_brugt_at,
            ADD COLUMN tlf_kode_udloeb DATETIME NULL DEFAULT NULL AFTER tlf_kode,
            ADD UNIQUE KEY uniq_beboer_tlf_kode (tlf_kode)");
    }

    if (!in_array('bfe', $bk, true)) {
        $pdo->exec("ALTER TABLE beboerkartotek
            ADD COLUMN bfe VARCHAR(12) NOT NULL DEFAULT '' AFTER rolle");
    }

    // Kolonner fra en tidligere udgave af arket, som ikke er der længere.
    foreach (['navn_i_arket', 'valgt_ud_fra', 'nr2'] as $vaek) {
        if (in_array($vaek, $bk, true)) {
            $pdo->exec('ALTER TABLE beboerkartotek DROP COLUMN ' . $vaek);
        }
    }

    // maegleradgang — personlige links til ejendomsmæglere, der virker i
    // 48 timer. Kun en hash af linkets kode gemmes. Se includes/maegler.php.
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS maegleradgang (
            id INT NOT NULL AUTO_INCREMENT,
            mail VARCHAR(255) NOT NULL,
            navn VARCHAR(255) NOT NULL DEFAULT '',
            firma VARCHAR(255) NOT NULL DEFAULT '',
            ejendom VARCHAR(255) NOT NULL DEFAULT '',
            token_hash CHAR(64) NOT NULL,
            udloeber_at DATETIME NOT NULL,
            lukket_at DATETIME NULL DEFAULT NULL,
            oprettet_af INT NULL DEFAULT NULL,
            oprettet_navn VARCHAR(255) NOT NULL DEFAULT '',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            foerste_brug_at DATETIME NULL DEFAULT NULL,
            sidst_brugt_at DATETIME NULL DEFAULT NULL,
            antal_brug INT NOT NULL DEFAULT 0,
            session_hash CHAR(64) NULL DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uniq_maegler_token (token_hash),
            UNIQUE KEY uniq_maegler_session (session_hash),
            KEY idx_maegler_mail (mail),
            KEY idx_maegler_udloeb (udloeber_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // Mæglerens login ligger i sin egen cookie; her gemmes dens hash.
    // Tabellen kan være oprettet, før kolonnen kom til.
    $mk = $pdo->query('SHOW COLUMNS FROM maegleradgang')->fetchAll(PDO::FETCH_COLUMN, 0);

    if (!in_array('session_hash', $mk, true)) {
        $pdo->exec('ALTER TABLE maegleradgang
            ADD COLUMN session_hash CHAR(64) NULL DEFAULT NULL AFTER antal_brug,
            ADD UNIQUE KEY uniq_maegler_session (session_hash)');
    }

    // indstillinger — små værdier, bestyrelsen retter på admin.php
    // (fx kontingentets størrelse og trækdatoen). Se includes/kontingent.php.
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS indstillinger (
            noegle VARCHAR(64) NOT NULL,
            vaerdi VARCHAR(255) NOT NULL DEFAULT '',
            updated_at DATETIME NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
            updated_by VARCHAR(255) NOT NULL DEFAULT '',
            PRIMARY KEY (noegle)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // kontingent_husstand — en husstands eget kontingent, hvis det ikke er
    // foreningens (indstillingen kontingent_beloeb). Ingen række = foreningens.
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS kontingent_husstand (
            husstand VARCHAR(120) NOT NULL,
            adresse VARCHAR(255) NOT NULL DEFAULT '',
            beloeb INT NOT NULL,
            updated_by VARCHAR(255) NOT NULL DEFAULT '',
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (husstand)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // kontingent_aftale — en husstands kortaftale hos QuickPay (abonnement).
    // Én aktiv pr. husstand (husstand = admin_noegle() af adressen).
    // Kortnummeret ligger kun hos QuickPay; her står kun "Visa •••• 0008".
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS kontingent_aftale (
            id INT NOT NULL AUTO_INCREMENT,
            husstand VARCHAR(120) NOT NULL,
            adresse VARCHAR(255) NOT NULL,
            user_id INT NULL DEFAULT NULL,
            navn VARCHAR(255) NOT NULL DEFAULT '',
            mail VARCHAR(255) NOT NULL DEFAULT '',
            qp_id BIGINT NULL DEFAULT NULL,
            status ENUM('oprettet', 'aktiv', 'afmeldt', 'erstattet') NOT NULL DEFAULT 'oprettet',
            kort VARCHAR(64) NOT NULL DEFAULT '',
            test TINYINT(1) NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            aktiv_at DATETIME NULL DEFAULT NULL,
            afmeldt_at DATETIME NULL DEFAULT NULL,
            afmeldt_af VARCHAR(255) NOT NULL DEFAULT '',
            PRIMARY KEY (id),
            UNIQUE KEY uniq_kaftale_qp (qp_id),
            KEY idx_kaftale_husstand (husstand, status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // Hvornår medlemmet accepterede betingelserne for kortbetaling, og
    // hvilken version (indløseren kræver samtykke til automatisk træk).
    $ka = $pdo->query('SHOW COLUMNS FROM kontingent_aftale')->fetchAll(PDO::FETCH_COLUMN, 0);

    if (!in_array('betingelser_at', $ka, true)) {
        $pdo->exec("ALTER TABLE kontingent_aftale
            ADD COLUMN betingelser_at DATETIME NULL DEFAULT NULL AFTER afmeldt_af,
            ADD COLUMN betingelser_version VARCHAR(20) NOT NULL DEFAULT '' AFTER betingelser_at");
    }

    // kontingent_betaling — ét forsøg på at trække et års kontingent.
    // Et afvist forsøg bliver stående; et nyt forsøg får en ny række.
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS kontingent_betaling (
            id INT NOT NULL AUTO_INCREMENT,
            aftale_id INT NOT NULL,
            husstand VARCHAR(120) NOT NULL,
            aar SMALLINT NOT NULL,
            beloeb INT NOT NULL,
            qp_id BIGINT NULL DEFAULT NULL,
            status ENUM('afventer', 'betalt', 'afvist') NOT NULL DEFAULT 'afventer',
            fejl VARCHAR(255) NOT NULL DEFAULT '',
            test TINYINT(1) NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            afgjort_at DATETIME NULL DEFAULT NULL,
            kvittering_sendt TINYINT(1) NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            UNIQUE KEY uniq_kbetaling_qp (qp_id),
            KEY idx_kbetaling_aar (husstand, aar, status),
            KEY idx_kbetaling_aftale (aftale_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // Kassereren kan registrere en betaling via bank. Den har ingen
    // kortaftale (aftale_id er tom), men stopper årets korttræk for
    // husstanden ligesom en kortbetaling.
    $kb = $pdo->query('SHOW COLUMNS FROM kontingent_betaling')->fetchAll(PDO::FETCH_COLUMN, 0);

    if (!in_array('metode', $kb, true)) {
        $pdo->exec("ALTER TABLE kontingent_betaling
            MODIFY aftale_id INT NULL DEFAULT NULL,
            ADD COLUMN metode ENUM('kort', 'bank') NOT NULL DEFAULT 'kort' AFTER beloeb,
            ADD COLUMN adresse VARCHAR(255) NOT NULL DEFAULT '' AFTER husstand,
            ADD COLUMN registreret_af VARCHAR(255) NOT NULL DEFAULT '' AFTER kvittering_sendt");
    }

    // Kontingentet trækkes halvårligt: termin 1 og 2 i året. En
    // bankbetaling for hele året har termin 0.
    if (!in_array('termin', $kb, true)) {
        $pdo->exec("ALTER TABLE kontingent_betaling
            ADD COLUMN termin TINYINT NOT NULL DEFAULT 1 AFTER aar,
            DROP INDEX idx_kbetaling_aar,
            ADD KEY idx_kbetaling_aar (husstand, aar, termin, status)");
    }

    // ---- Regnskab (bogfoering.php, includes/regnskab.php) ----

    // Hvem i bestyrelsen må bogføre (typisk kassereren). Resten kan se.
    $uc = $pdo->query('SHOW COLUMNS FROM users')->fetchAll(PDO::FETCH_COLUMN, 0);

    if (!in_array('bogholder', $uc, true)) {
        $pdo->exec('ALTER TABLE users ADD COLUMN bogholder TINYINT(1) NOT NULL DEFAULT 0 AFTER role');
    }

    // regnskab_beholdning — hvor pengene står: Bank og Clearhaus (kortbetalinger,
    // der endnu ikke er udbetalt). rolle bruges af den automatiske bogføring.
    // startsaldo er saldoen 1. januar i regnskabets startår (øre).
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS regnskab_beholdning (
            id INT NOT NULL AUTO_INCREMENT,
            navn VARCHAR(100) NOT NULL,
            rolle ENUM('bank', 'kort', 'andet') NOT NULL DEFAULT 'andet',
            startsaldo BIGINT NOT NULL DEFAULT 0,
            sortering INT NOT NULL DEFAULT 0,
            aktiv TINYINT(1) NOT NULL DEFAULT 1,
            PRIMARY KEY (id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    if ((int)$pdo->query('SELECT COUNT(*) FROM regnskab_beholdning')->fetchColumn() === 0) {
        $pdo->exec("INSERT INTO regnskab_beholdning (navn, rolle, sortering) VALUES
            ('Bank', 'bank', 1), ('Clearhaus (kortbetalinger)', 'kort', 2)");
    }

    // regnskab_konto — kontoplanen. rolle markerer de konti, programmet selv
    // bruger (kontingent fra QuickPay, gebyrer, renter, overførsler).
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS regnskab_konto (
            id INT NOT NULL AUTO_INCREMENT,
            nr INT NOT NULL,
            navn VARCHAR(100) NOT NULL,
            type ENUM('indtaegt', 'udgift', 'overfoersel') NOT NULL,
            rolle VARCHAR(20) NOT NULL DEFAULT '',
            aktiv TINYINT(1) NOT NULL DEFAULT 1,
            PRIMARY KEY (id),
            UNIQUE KEY uniq_rkonto_nr (nr)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    if ((int)$pdo->query('SELECT COUNT(*) FROM regnskab_konto')->fetchColumn() === 0) {
        $pdo->exec("INSERT INTO regnskab_konto (nr, navn, type, rolle) VALUES
            (1000, 'Kontingent', 'indtaegt', 'kontingent'),
            (1100, 'Renteindtægter', 'indtaegt', 'renter'),
            (1900, 'Andre indtægter', 'indtaegt', ''),
            (2000, 'Vejvedligeholdelse', 'udgift', ''),
            (2100, 'Fællesarealer og grønne områder', 'udgift', ''),
            (2200, 'Forsikringer', 'udgift', ''),
            (2300, 'Generalforsamling og møder', 'udgift', ''),
            (2400, 'Hjemmeside, SMS og IT', 'udgift', ''),
            (2500, 'Gebyrer (bank og kortbetaling)', 'udgift', 'gebyr'),
            (2600, 'Kontor, porto og tryk', 'udgift', ''),
            (2700, 'Hjertestarter', 'udgift', ''),
            (2900, 'Andre udgifter', 'udgift', ''),
            (9000, 'Overførsel mellem beholdninger', 'overfoersel', 'overfoersel')");
    }

    // regnskab_post — kassebogen. Én række pr. bevægelse på én beholdning;
    // en overførsel er to rækker (modpost_id peger på hinanden). Beløb i øre
    // med fortegn: + ind, − ud. Intet slettes: en fejl annulleres.
    // kilde_ref er unik, så en kortbetaling eller banklinje aldrig bogføres to gange.
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS regnskab_post (
            id INT NOT NULL AUTO_INCREMENT,
            aar SMALLINT NOT NULL,
            bilag_nr INT NOT NULL,
            dato DATE NOT NULL,
            tekst VARCHAR(255) NOT NULL,
            beloeb BIGINT NOT NULL,
            konto_id INT NOT NULL,
            beholdning_id INT NOT NULL,
            kilde ENUM('manuel', 'kontingent', 'bank') NOT NULL DEFAULT 'manuel',
            kilde_ref VARCHAR(64) NULL DEFAULT NULL,
            modpost_id INT NULL DEFAULT NULL,
            oprettet_af VARCHAR(255) NOT NULL DEFAULT '',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            aendret_af VARCHAR(255) NOT NULL DEFAULT '',
            aendret_at DATETIME NULL DEFAULT NULL,
            annulleret_at DATETIME NULL DEFAULT NULL,
            annulleret_af VARCHAR(255) NOT NULL DEFAULT '',
            PRIMARY KEY (id),
            UNIQUE KEY uniq_rpost_kilde (kilde_ref),
            KEY idx_rpost_aar (aar, bilag_nr),
            KEY idx_rpost_dato (dato),
            KEY idx_rpost_konto (konto_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // regnskab_bilag — kvitteringer og fakturaer. Filerne ligger i uploads/bilag/.
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS regnskab_bilag (
            id INT NOT NULL AUTO_INCREMENT,
            post_id INT NOT NULL,
            file_name VARCHAR(255) NOT NULL,
            original_name VARCHAR(255) NOT NULL DEFAULT '',
            mime_type VARCHAR(64) NOT NULL,
            stoerrelse INT NOT NULL DEFAULT 0,
            uploaded_by VARCHAR(255) NOT NULL DEFAULT '',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_rbilag_post (post_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // regnskab_budget — ikke i brug (budgettet blev taget ud af regnskabet igen).
    // Tabellen bliver stående, for databasen sletter aldrig noget.
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS regnskab_budget (
            aar SMALLINT NOT NULL,
            konto_id INT NOT NULL,
            beloeb BIGINT NOT NULL,
            updated_by VARCHAR(255) NOT NULL DEFAULT '',
            updated_at DATETIME NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (aar, konto_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // regnskab_bank — linjer fra bankens CSV-udtræk, før og efter de er
    // konteret. hash gør, at et overlappende udtræk ikke giver dubletter.
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS regnskab_bank (
            id INT NOT NULL AUTO_INCREMENT,
            beholdning_id INT NOT NULL,
            dato DATE NOT NULL,
            tekst VARCHAR(255) NOT NULL,
            beloeb BIGINT NOT NULL,
            saldo BIGINT NULL DEFAULT NULL,
            hash CHAR(64) NOT NULL,
            status ENUM('ny', 'bogfoert', 'sprunget') NOT NULL DEFAULT 'ny',
            post_id INT NULL DEFAULT NULL,
            importeret_af VARCHAR(255) NOT NULL DEFAULT '',
            importeret_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            behandlet_af VARCHAR(255) NOT NULL DEFAULT '',
            behandlet_at DATETIME NULL DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uniq_rbank_hash (hash),
            KEY idx_rbank_status (status, dato),
            KEY idx_rbank_post (post_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // regnskab_log — hvem gjorde hvad hvornår. Til revisor og til at kunne
    // se, hvad der er rettet.
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS regnskab_log (
            id INT NOT NULL AUTO_INCREMENT,
            post_id INT NULL DEFAULT NULL,
            hvem VARCHAR(255) NOT NULL DEFAULT '',
            handling VARCHAR(40) NOT NULL,
            detaljer TEXT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_rlog_post (post_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // regnskab_historik_aar + regnskab_historik — godkendte årsregnskaber fra
    // før kassebogen her (år før startåret), skrevet af fra det reviderede
    // regnskab. Bruges som "sidste år" og kan vises som årsregnskab.
    // status er JSON: {"aktiver": [[tekst, øre], …], "gaeld": [[tekst, øre], …],
    // "formue_primo": øre}. beloeb pr. konto er som i regnskabet (udgifter positive).
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS regnskab_historik_aar (
            aar SMALLINT NOT NULL,
            status TEXT NULL,
            note VARCHAR(255) NOT NULL DEFAULT '',
            indlaest_af VARCHAR(255) NOT NULL DEFAULT '',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (aar)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS regnskab_historik (
            aar SMALLINT NOT NULL,
            konto_id INT NOT NULL,
            beloeb BIGINT NOT NULL,
            PRIMARY KEY (aar, konto_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // ejertjek — ejernavnene fra OIS, hentet én gang om måneden af
    // ejertjek.php. Én række pr. husstand; se includes/ejertjek.php.
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS ejertjek (
            noegle VARCHAR(120) NOT NULL,
            adresse VARCHAR(255) NOT NULL DEFAULT '',
            bfe VARCHAR(12) NOT NULL DEFAULT '',
            ois_navne TEXT NULL,
            fejl VARCHAR(255) NOT NULL DEFAULT '',
            tjekket_at DATETIME NOT NULL,
            PRIMARY KEY (noegle)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // navne_at — hvornår navnene sidst blev hentet. Fejler et opslag,
    // bliver navnene stående, og så er tjekket_at ikke længere deres dato.
    $ejCols = $pdo->query('SHOW COLUMNS FROM ejertjek')->fetchAll(PDO::FETCH_COLUMN, 0);

    if (!in_array('navne_at', $ejCols, true)) {
        $pdo->exec('ALTER TABLE ejertjek ADD COLUMN navne_at DATETIME NULL AFTER tjekket_at');
        $pdo->exec("UPDATE ejertjek SET navne_at = tjekket_at WHERE ois_navne IS NOT NULL AND ois_navne <> '[]'");
    }

    // ejertjek_historik — en række, hver gang ejernavnene hos OIS skifter.
    // Vises under Ret (beboer-ret.php).
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS ejertjek_historik (
            id INT NOT NULL AUTO_INCREMENT,
            noegle VARCHAR(120) NOT NULL,
            adresse VARCHAR(255) NOT NULL DEFAULT '',
            bfe VARCHAR(12) NOT NULL DEFAULT '',
            ois_navne TEXT NULL,
            set_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            KEY idx_noegle (noegle, set_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS residents (
            id INT NOT NULL AUTO_INCREMENT,
            name VARCHAR(255) NOT NULL,
            address VARCHAR(255) NOT NULL,
            email VARCHAR(255) NOT NULL,
            phone VARCHAR(32) NOT NULL DEFAULT '',
            moved_in DATE NULL DEFAULT NULL,
            note TEXT NULL DEFAULT NULL,
            consent TINYINT(1) NOT NULL DEFAULT 0,
            status ENUM('ny', 'behandlet') NOT NULL DEFAULT 'ny',
            handled_by INT NULL DEFAULT NULL,
            handled_at DATETIME NULL DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_residents_status (status, created_at),
            KEY idx_residents_created (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS messages (
            id INT NOT NULL AUTO_INCREMENT,
            body TEXT NOT NULL,
            sender_name VARCHAR(32) NOT NULL DEFAULT 'Hesselbjerg',
            sent_by INT NULL DEFAULT NULL,
            sent_by_name VARCHAR(255) NOT NULL DEFAULT '',
            recipient_count INT NOT NULL DEFAULT 0,
            parts SMALLINT NOT NULL DEFAULT 1,
            status ENUM('sender', 'sendt', 'fejl') NOT NULL DEFAULT 'sendt',
            error VARCHAR(255) NOT NULL DEFAULT '',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_messages_created (created_at),
            KEY idx_messages_user (sent_by)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS message_recipients (
            id INT NOT NULL AUTO_INCREMENT,
            message_id INT NOT NULL,
            beboer_id INT NULL DEFAULT NULL,
            name VARCHAR(255) NOT NULL DEFAULT '',
            msisdn VARCHAR(16) NOT NULL DEFAULT '',
            email VARCHAR(255) NOT NULL DEFAULT '',
            sendt_at DATETIME NULL DEFAULT NULL,
            fejl VARCHAR(255) NOT NULL DEFAULT '',
            PRIMARY KEY (id),
            KEY idx_msgrcpt_message (message_id),
            KEY idx_msgrcpt_koe (message_id, sendt_at),
            CONSTRAINT fk_msgrcpt_message
                FOREIGN KEY (message_id) REFERENCES messages (id)
                ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // messages kan stamme fra en version, der kun kunne sende SMS.
    $msgCols = $pdo->query('SHOW COLUMNS FROM messages')->fetchAll(PDO::FETCH_COLUMN, 0);

    if (!in_array('channel', $msgCols, true)) {
        $pdo->exec("ALTER TABLE messages ADD COLUMN channel ENUM('sms', 'email') NOT NULL DEFAULT 'sms' AFTER body");
    }

    if (!in_array('subject', $msgCols, true)) {
        $pdo->exec("ALTER TABLE messages ADD COLUMN subject VARCHAR(255) NOT NULL DEFAULT '' AFTER channel");
    }

    if (!in_array('ok_count', $msgCols, true)) {
        $pdo->exec('ALTER TABLE messages ADD COLUMN ok_count INT NOT NULL DEFAULT 0 AFTER recipient_count');
    }

    $rcptCols = $pdo->query('SHOW COLUMNS FROM message_recipients')->fetchAll(PDO::FETCH_COLUMN, 0);

    if (!in_array('email', $rcptCols, true)) {
        $pdo->exec("ALTER TABLE message_recipients ADD COLUMN email VARCHAR(255) NOT NULL DEFAULT '' AFTER msisdn");
        $pdo->exec("ALTER TABLE message_recipients MODIFY msisdn VARCHAR(16) NOT NULL DEFAULT ''");
    }

    // En udsendelse til hele foreningen kan ikke nå at blive sendt i ét
    // kald: hver mail får sin egen SMTP-forbindelse, og 200 af dem rammer
    // serverens tidsgrænse. Derfor lægges modtagerne i kø, og siden sender
    // et hold ad gangen. sendt_at viser, hvem der har fået beskeden, så en
    // afbrudt udsendelse kan tages op igen uden at nogen får den to gange.
    if (!in_array('sendt_at', $rcptCols, true)) {
        $pdo->exec('ALTER TABLE message_recipients
            ADD COLUMN sendt_at DATETIME NULL DEFAULT NULL AFTER email');
        $pdo->exec("ALTER TABLE message_recipients
            ADD COLUMN fejl VARCHAR(255) NOT NULL DEFAULT '' AFTER sendt_at");
        $pdo->exec('ALTER TABLE message_recipients
            ADD KEY idx_msgrcpt_koe (message_id, sendt_at)');
    }

    // Kolonnen hed resident_id, dengang modtagerne kom fra residents-tabellen.
    // Nu kommer de fra beboerkartoteket.
    if (in_array('resident_id', $rcptCols, true) && !in_array('beboer_id', $rcptCols, true)) {
        $pdo->exec('ALTER TABLE message_recipients
            CHANGE resident_id beboer_id INT NULL DEFAULT NULL');
    }

    // 'sender' er en udsendelse, der er lagt i kø, men ikke sendt færdig.
    $status = $pdo->query("SHOW COLUMNS FROM messages LIKE 'status'")->fetch();

    if ($status && strpos((string)$status['Type'], "'sender'") === false) {
        $pdo->exec("ALTER TABLE messages
            MODIFY status ENUM('sender', 'sendt', 'fejl') NOT NULL DEFAULT 'sendt'");
    }
    // Tabellen kan stamme fra en tidligere version uden disse kolonner.
    $existing = $pdo->query('SHOW COLUMNS FROM member_photos')->fetchAll(PDO::FETCH_COLUMN, 0);

    if (!in_array('user_id', $existing, true)) {
        $pdo->exec('ALTER TABLE member_photos ADD COLUMN user_id INT NULL DEFAULT NULL AFTER id');
        $pdo->exec('ALTER TABLE member_photos ADD KEY idx_member_photos_user (user_id)');
    }

    if (!in_array('mime_type', $existing, true)) {
        $pdo->exec("ALTER TABLE member_photos ADD COLUMN mime_type VARCHAR(64) NOT NULL DEFAULT 'image/jpeg' AFTER original_name");
    }
} catch (PDOException $e) {
    error_log('Hesselbjerg Nord DB-fejl: ' . $e->getMessage());
    http_response_code(503);
    die('Databaseforbindelsen kunne ikke oprettes. Prøv igen senere.');
}
