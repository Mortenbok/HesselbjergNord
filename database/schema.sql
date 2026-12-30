-- Hesselbjerg Nord — databaseskema
--
-- Importer denne fil i phpMyAdmin (eller via CLI):
--   mysql -h mysql37.unoeuro.com -u hesselbjergnord_dk -p hesselbjergnord_dk_db < database/schema.sql
--
-- Bemærk: includes/db.php opretter de samme tabeller automatisk ved første
-- sidevisning, så importen er kun nødvendig, hvis du vil oprette dem manuelt.
--
-- Denne fil ligger med vilje UDEN FOR public_html, så den ikke kan hentes
-- ned fra hjemmesiden.

-- ---------------------------------------------------------------------------
-- users — logins til medlems-/bestyrelsesområdet
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS users (
  id INT NOT NULL AUTO_INCREMENT,
  username VARCHAR(64) NOT NULL,
  display_name VARCHAR(255) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  role ENUM('bestyrelse', 'medlem') NOT NULL DEFAULT 'medlem',
  bogholder TINYINT(1) NOT NULL DEFAULT 0,
  address VARCHAR(255) NOT NULL DEFAULT '',
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_login_at DATETIME NULL DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uniq_users_username (username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- member_photos — medlemmernes uploadede billeder
-- ---------------------------------------------------------------------------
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
  KEY idx_member_photos_created (created_at),
  CONSTRAINT fk_member_photos_user
    FOREIGN KEY (user_id) REFERENCES users (id)
    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- documents — dokumentarkivet bag login (generalforsamling.php)
-- Mapperne er dagsorden, referat og regnskab. Regnskab havde før sin egen
-- side; includes/db.php flytter gamle generalforsamling-rækker til referat.
-- ---------------------------------------------------------------------------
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
  KEY idx_documents_user (uploaded_by),
  CONSTRAINT fk_documents_user
    FOREIGN KEY (uploaded_by) REFERENCES users (id)
    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Opret den første bruger
-- ---------------------------------------------------------------------------
-- Adgangskoder gemmes ALDRIG i klartekst. Åbn https://hesselbjergnord.dk/setup.php
-- én gang for at oprette den første bruger — siden låser sig selv bagefter.
--
-- Alternativt: generér en hash i PHP og indsæt den manuelt:
--   php -r "echo password_hash('din-kode-her', PASSWORD_DEFAULT), PHP_EOL;"
--
-- INSERT INTO users (username, display_name, password_hash, role)
-- VALUES ('bestyrelsen', 'Bestyrelsen', '$2y$10$INDSÆT_HASH_HER', 'bestyrelse');

-- ---------------------------------------------------------------------------
-- adgangskort — ét postkort med QR-kode pr. husstand
-- ---------------------------------------------------------------------------
-- Kortet hører til adressen, ikke til personen. At kortet er afleveret i
-- postkassen er beviset for, at modtageren hører til adressen — derfor skal
-- bestyrelsen ikke godkende nogen i hånden.
--
-- Koden brænder ikke ved brug: begge ejere kan oprette hver deres login, og
-- et glemt kodeord klares ved at scanne igen. Skifter huset ejer, får kortet
-- en ny kode fra admin.php: den gamle dør, og logins på adressen lukkes.
--
-- includes/db.php laver ét kort pr. adresse i includes/husstande.php, første
-- gang tabellen er tom.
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- aarshjul — indholdet på aarshjul.php (Årshjul / Aktiviteter)
-- ---------------------------------------------------------------------------
-- Siden er offentlig, men bestyrelsen retter den i browseren. Derfor ligger
-- teksterne her og ikke i HTML. includes/db.php fylder tabellen ud med
-- bestyrelsens oplysninger, første gang den er tom.
--
-- beregning: tom = datoen skrives i hånden i tidspunkt.
--   sidste_loerdag_august      generalforsamlingen
--   loerdag_foer_palmesoendag  arbejdsdagen (følger påsken)
-- Begge regnes ud for det år, siden vises i, og skal aldrig rettes.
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- beboerkartotek — hvem bor hvor
-- ---------------------------------------------------------------------------
-- Fyldes først med bestyrelsens regneark via beboer-import.php (filen
-- uploades; den må IKKE ligge i git, da depotet er offentligt), og derefter
-- af ny-beboer.php, når nye beboere tilmelder sig.
--
-- Tilmeldingen spørger kun om det nødvendige. Beboeren får en mail med et
-- link (token), og udfylder hjemmeadressen på beboer-oplysninger.php.
-- Når det er gjort, ryddes token, og status bliver aktiv.
--
-- INDEHOLDER PERSONOPLYSNINGER. Kun bestyrelsen må se tabellen.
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
  -- Personens egen adgangskode (se includes/admin.php, admin_send_kode).
  kode CHAR(8) NULL DEFAULT NULL,
  kode_sendt_at DATETIME NULL DEFAULT NULL,
  kode_sendt_antal INT NOT NULL DEFAULT 0,
  -- Koden virker kun én gang: sættes, når loginnet er oprettet.
  kode_brugt_at DATETIME NULL DEFAULT NULL,
  -- Personligt QR-link på et printet brev til dem uden telefonnummer
  -- (telefon-breve.php / telefon.php). Ryddes, når nummeret er gemt.
  tlf_kode VARCHAR(16) NULL DEFAULT NULL,
  tlf_kode_udloeb DATETIME NULL DEFAULT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uniq_beboer_token (token),
  UNIQUE KEY uniq_beboer_kode (kode),
  UNIQUE KEY uniq_beboer_tlf_kode (tlf_kode),
  KEY idx_beboer_adresse (sommerhusadresse),
  KEY idx_beboer_mail (mail),
  KEY idx_beboer_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- ejertjek — ejernavnene fra OIS pr. husstand
-- ---------------------------------------------------------------------------
-- Hentes én gang om måneden af ejertjek.php (startet af GitHub Actions,
-- .github/workflows/ejertjek.yml). admin.php sammenligner navnene med
-- kartoteket og farver Ejer-knappen grøn eller rød.
--
-- noegle er husstandens adressenøgle fra admin_noegle(). fejl er tom, når
-- opslaget lykkedes.
CREATE TABLE IF NOT EXISTS ejertjek (
  noegle VARCHAR(120) NOT NULL,
  adresse VARCHAR(255) NOT NULL DEFAULT '',
  bfe VARCHAR(12) NOT NULL DEFAULT '',
  ois_navne TEXT NULL,
  fejl VARCHAR(255) NOT NULL DEFAULT '',
  tjekket_at DATETIME NOT NULL,
  navne_at DATETIME NULL,
  PRIMARY KEY (noegle)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ejertjek_historik — en række, hver gang ejernavnene hos OIS skifter
CREATE TABLE IF NOT EXISTS ejertjek_historik (
  id INT NOT NULL AUTO_INCREMENT,
  noegle VARCHAR(120) NOT NULL,
  adresse VARCHAR(255) NOT NULL DEFAULT '',
  bfe VARCHAR(12) NOT NULL DEFAULT '',
  ois_navne TEXT NULL,
  set_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_noegle (noegle, set_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- residents — tilmeldinger fra "Ny beboer"-formularen
-- ---------------------------------------------------------------------------
-- Formularen er offentlig, så alle kan sende oplysninger ind. Selve listen
-- kan kun ses af bestyrelsen på beboere.php.
--
-- Bemærk: her ligger personoplysninger om navngivne mennesker. Slet rækker,
-- når de er skrevet ind i medlemslisten — se GDPR-noten i beboere.php.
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- maegleradgang — personlige links til ejendomsmæglere
-- ---------------------------------------------------------------------------
-- Bestyrelsen sender linket fra admin.php. Det virker i 48 timer og giver
-- kun adgang til maegler.php og foreningens dokumenter — ikke til
-- medlemsområdet. Kun en SHA-256-hash af linkets kode gemmes, så et udtræk
-- af tabellen ikke kan bruges til at komme ind. Et nyt link til samme mail
-- lukker det gamle. Se public_html/includes/maegler.php.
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
  -- Hash af mæglerens login-cookie (sættes, når linket åbnes).
  session_hash CHAR(64) NULL DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uniq_maegler_token (token_hash),
  UNIQUE KEY uniq_maegler_session (session_hash),
  KEY idx_maegler_mail (mail),
  KEY idx_maegler_udloeb (udloeber_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Kontingent med kort via QuickPay — se public_html/includes/kontingent.php
-- ---------------------------------------------------------------------------
-- indstillinger: små værdier, bestyrelsen retter på admin.php
--   kontingent_beloeb     årets kontingent i øre
--   kontingent_traekdato  "MM-DD", dagen kortene trækkes hvert år
CREATE TABLE IF NOT EXISTS indstillinger (
  noegle VARCHAR(64) NOT NULL,
  vaerdi VARCHAR(255) NOT NULL DEFAULT '',
  updated_at DATETIME NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  updated_by VARCHAR(255) NOT NULL DEFAULT '',
  PRIMARY KEY (noegle)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- kontingent_husstand: en husstands eget kontingent (øre), hvis det ikke er
-- foreningens. Ingen række = foreningens beløb (indstillingen kontingent_beloeb).
CREATE TABLE IF NOT EXISTS kontingent_husstand (
  husstand VARCHAR(120) NOT NULL,
  adresse VARCHAR(255) NOT NULL DEFAULT '',
  beloeb INT NOT NULL,
  updated_by VARCHAR(255) NOT NULL DEFAULT '',
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (husstand)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- kontingent_aftale: en husstands kortaftale (QuickPay-abonnement). Én
-- aktiv pr. husstand. Kortnummeret ligger kun hos QuickPay.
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
  betingelser_at DATETIME NULL DEFAULT NULL,
  betingelser_version VARCHAR(20) NOT NULL DEFAULT '',
  PRIMARY KEY (id),
  UNIQUE KEY uniq_kaftale_qp (qp_id),
  KEY idx_kaftale_husstand (husstand, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- kontingent_betaling: ét forsøg på at trække en termins kontingent
-- (halvårligt: termin 1 og 2; termin 0 = hele året, kun via bank). Afviste
-- forsøg bliver stående; et nyt forsøg får en ny række. metode = 'bank' er
-- en betaling, kassereren har registreret i hånden (ingen kortaftale); den
-- stopper korttrækket for terminen (eller året) ligesom en kortbetaling.
CREATE TABLE IF NOT EXISTS kontingent_betaling (
  id INT NOT NULL AUTO_INCREMENT,
  aftale_id INT NULL DEFAULT NULL,
  husstand VARCHAR(120) NOT NULL,
  adresse VARCHAR(255) NOT NULL DEFAULT '',
  aar SMALLINT NOT NULL,
  termin TINYINT NOT NULL DEFAULT 1,
  beloeb INT NOT NULL,
  metode ENUM('kort', 'bank') NOT NULL DEFAULT 'kort',
  qp_id BIGINT NULL DEFAULT NULL,
  status ENUM('afventer', 'betalt', 'afvist') NOT NULL DEFAULT 'afventer',
  fejl VARCHAR(255) NOT NULL DEFAULT '',
  test TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  afgjort_at DATETIME NULL DEFAULT NULL,
  kvittering_sendt TINYINT(1) NOT NULL DEFAULT 0,
  registreret_af VARCHAR(255) NOT NULL DEFAULT '',
  PRIMARY KEY (id),
  UNIQUE KEY uniq_kbetaling_qp (qp_id),
  KEY idx_kbetaling_aar (husstand, aar, termin, status),
  KEY idx_kbetaling_aftale (aftale_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Regnskab — kassebogen på bogfoering.php, se public_html/includes/regnskab.php
-- ---------------------------------------------------------------------------
-- users.bogholder = 1: må bogføre. Resten af bestyrelsen kan kun se.
-- Indstillinger (tabellen indstillinger): regnskab_startaar, regnskab_lukket_til
-- (sidste lukkede år) og regnskab_csv_kolonner (bankens CSV-opsætning).

-- regnskab_beholdning: hvor pengene står (Bank, Clearhaus = kortbetalinger,
-- der endnu ikke er udbetalt). startsaldo = saldoen 1. januar i startåret (øre).
CREATE TABLE IF NOT EXISTS regnskab_beholdning (
  id INT NOT NULL AUTO_INCREMENT,
  navn VARCHAR(100) NOT NULL,
  rolle ENUM('bank', 'kort', 'andet') NOT NULL DEFAULT 'andet',
  startsaldo BIGINT NOT NULL DEFAULT 0,
  sortering INT NOT NULL DEFAULT 0,
  aktiv TINYINT(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO regnskab_beholdning (navn, rolle, sortering) VALUES
  ('Bank', 'bank', 1), ('Clearhaus (kortbetalinger)', 'kort', 2);

-- regnskab_konto: kontoplanen. rolle markerer konti, programmet selv bruger.
CREATE TABLE IF NOT EXISTS regnskab_konto (
  id INT NOT NULL AUTO_INCREMENT,
  nr INT NOT NULL,
  navn VARCHAR(100) NOT NULL,
  type ENUM('indtaegt', 'udgift', 'overfoersel') NOT NULL,
  rolle VARCHAR(20) NOT NULL DEFAULT '',
  aktiv TINYINT(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (id),
  UNIQUE KEY uniq_rkonto_nr (nr)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO regnskab_konto (nr, navn, type, rolle) VALUES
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
  (9000, 'Overførsel mellem beholdninger', 'overfoersel', 'overfoersel');

-- regnskab_post: kassebogen. Beløb i øre med fortegn (+ ind, − ud). En
-- overførsel er to rækker, der peger på hinanden (modpost_id). Intet slettes —
-- en fejl annulleres. kilde_ref er unik, så intet bogføres to gange.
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- regnskab_bilag: kvitteringer og fakturaer. Filerne ligger i uploads/bilag/.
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- regnskab_budget: ikke i brug (budgettet blev taget ud af regnskabet igen).
CREATE TABLE IF NOT EXISTS regnskab_budget (
  aar SMALLINT NOT NULL,
  konto_id INT NOT NULL,
  beloeb BIGINT NOT NULL,
  updated_by VARCHAR(255) NOT NULL DEFAULT '',
  updated_at DATETIME NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (aar, konto_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- regnskab_bank: linjer fra bankens CSV-udtræk. hash forhindrer dubletter.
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- regnskab_log: hvem gjorde hvad hvornår — til revisor.
CREATE TABLE IF NOT EXISTS regnskab_log (
  id INT NOT NULL AUTO_INCREMENT,
  post_id INT NULL DEFAULT NULL,
  hvem VARCHAR(255) NOT NULL DEFAULT '',
  handling VARCHAR(40) NOT NULL,
  detaljer TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_rlog_post (post_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- regnskab_historik_aar + regnskab_historik: godkendte årsregnskaber fra før
-- kassebogen (år før startåret), skrevet af fra det reviderede regnskab.
-- status er JSON: {"aktiver": [[tekst, øre], …], "gaeld": [[tekst, øre], …],
-- "formue_primo": øre}. beloeb pr. konto som i regnskabet (udgifter positive).
CREATE TABLE IF NOT EXISTS regnskab_historik_aar (
  aar SMALLINT NOT NULL,
  status TEXT NULL,
  note VARCHAR(255) NOT NULL DEFAULT '',
  indlaest_af VARCHAR(255) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (aar)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS regnskab_historik (
  aar SMALLINT NOT NULL,
  konto_id INT NOT NULL,
  beloeb BIGINT NOT NULL,
  PRIMARY KEY (aar, konto_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
