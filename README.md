# Hesselbjerg Nord — foreningens hjemmeside

Kildekoden til [hesselbjergnord.dk](https://hesselbjergnord.dk), hjemmesiden for
Grundejerforeningen Hesselbjerg Nord på Sydlangeland (ca. 200 husstande, 20 veje).

Siden er både foreningens ansigt udadtil og bestyrelsens værktøj: et
medlemsområde med vedtægter, referater, regnskaber og billeder; et beboerkartotek
med login til alle ejere; beskeder på SMS og mail; adgang for ejendomsmæglere; og
kontingent, der betales med kort.

> **Depotet er offentligt.** Der må aldrig ligge personoplysninger eller
> adgangskoder i git. Læs [Principperne](#principper) før du retter noget.

---

## Indhold

1. [Kort fortalt](#kort-fortalt)
2. [Sådan er siden bygget](#sådan-er-siden-bygget)
3. [Mapper og filer](#mapper-og-filer)
4. [Siderne](#siderne)
5. [Funktionerne — og hvordan de virker](#funktionerne--og-hvordan-de-virker)
6. [Principper](#principper)
7. [Sådan arbejder du med koden](#sådan-arbejder-du-med-koden)
8. [Opsætning: nøgler og hemmeligheder](#opsætning-nøgler-og-hemmeligheder)
9. [Automatiske kørsler](#automatiske-kørsler)
10. [Databasen](#databasen)
11. [Løse ender](#løse-ender)
12. [Ordliste](#ordliste)

---

## Kort fortalt

| | |
|---|---|
| **Sprog** | PHP 8 uden framework, MySQL, almindelig HTML/CSS/JavaScript |
| **Hosting** | Simply.com (webhotel med Apache, PHP og MySQL) |
| **Udgivelse** | Push til `main` → GitHub Actions lægger `public_html/` op med FTP. **Det, der pushes til `main`, er live få minutter efter.** |
| **Database** | Tabellerne oprettes og rettes af sig selv ved første sidevisning (`includes/db.php`) |
| **Hemmeligheder** | Kun i `public_html/includes/config.local.php` på serveren og i GitHub-secrets |
| **Sprog i koden** | Dansk — navne, kommentarer, tekster og commit-beskeder |

---

## Sådan er siden bygget

- **Ingen framework, ingen byggetrin.** Hver side er én `.php`- eller `.html`-fil i
  `public_html/`. Fælles logik ligger i `public_html/includes/`, som er spærret
  for browseren med `.htaccess`.
- **Statiske sider** (`index.html`, `omraade.html`, `hjertestarter.html`) spørger
  `session-status.php`, om den besøgende er logget ind, og viser så menupunkterne
  for medlemmer (`data-members-only`), bestyrelsen (`data-board-only`) og gæster
  (`data-guest-only`).
- **PHP-sider** bygger menuen på serveren ud fra login og rolle.
- **Databasen** er MySQL hos Simply. `includes/db.php` forbinder og opretter/retter
  tabellerne. `database/schema.sql` er den samme beskrivelse til manuel brug.
- **Mail** sendes gennem Simplys SMTP (`includes/smtp.php`, `includes/mail.php`).
  SMS gennem SureSMS (`includes/sms.php`). Kortbetaling gennem QuickPay
  (`includes/quickpay.php`).

---

## Mapper og filer

```
.github/workflows/
  deploy.yml        Lægger public_html/ op ved hvert push til main
  ejertjek.yml      Henter ejernavne fra OIS den 10. i hver måned
  kontingent.yml    Trækker kontingent på kort (kører hver morgen)
database/
  schema.sql        Alle tabeller — til manuel oprettelse/opslag
tools/              Værktøjer, der IKKE lægges på serveren (se LAESMIG.md i hver)
  bfe/              Henter BFE-numre (ejendomsnumre) til includes/bfe.php
  kort/             Bygger kortet på omraade.html ud fra OpenStreetMap
  quickpay/         Prøv QuickPay-opsætningen (rører ikke databasen)
  sms/              Prøv SMS-opsætningen
public_html/        Selve hjemmesiden — det, der lægges op
  includes/         Fælles logik og hemmeligheder (spærret udefra)
  maegler/          Det korte mæglerlink: /maegler/XXXX-XXXX-XXXX-XXXX
  js/qrcode.js      QR-koder i browseren (qrcode-generator, MIT) — til telefon-breve.php
  uploads/          Medlemsbilleder og dokumenter (spærret, ikke i git)
  dokumenter/       Den underskrevne vedtægts-PDF (spærret, serveres af vedtaegter.php)
TODO.md             Hvad der mangler (SEO, billeder m.m.)
```

### `public_html/includes/`

| Fil | Hvad den gør |
|---|---|
| `auth.php` | Session, login, logout, CSRF-tokens |
| `db.php` | Databaseforbindelse og automatisk oprettelse/rettelse af tabeller |
| `config.local.php` | **Hemmeligheder.** Ligger kun på serveren. Skabelon: `config.local.example.php` |
| `adresser.php` | Foreningens veje og adresser — ét sted, så adresser skrives ens |
| `husstande.php` | Listen over husstande (første opfyldning af adgangskort) |
| `beboer.php` | Beboerkartoteket: felter, validering, roller |
| `admin.php` | Samler kartotek, logins og koder pr. husstand; filtre, søgning, send kode |
| `adgang.php` | Personlige engangskoder og postkort-koder → opret login |
| `bfe.php`, `ejertjek.php` | BFE-numre og tjek af ejere mod OIS |
| `documents.php` | Dokumentarkivet (dagsordener, referater, regnskaber) |
| `aarshjul.php` | Årshjulet |
| `bestyrelse.php` | Bestyrelsens navne og poster |
| `mail.php`, `smtp.php` | Mailudsendelse, fælles mail-layout (`mail_brev_html`), logo i mails |
| `sms.php` | SMS gennem SureSMS |
| `maegler.php` | Ejendomsmæglernes links og login |
| `quickpay.php` | Forbindelsen til QuickPay; `qp_header()` læser headere uanset CGI/modul |
| `forening.php` | Foreningens navn, CVR, adresse, mail og telefon (til betingelserne) |
| `betingelser.php` | Betingelser for kortbetaling og kortmærker (inline-SVG) — samme tekst på to sider |
| `kontingent.php` | Kontingent: kortaftaler, årligt træk, bankbetalinger, status |
| `regnskab.php` | Regnskabet: kassebog, bilag, bankudtræk (CSV), årsregnskab |

---

## Siderne

### Offentlige

| Side | Indhold |
|---|---|
| `index.html` | Forsiden, med login-vindue |
| `bestyrelsen.php` | Bestyrelsen (mere kontaktinfo for medlemmer) |
| `omraade.html` | Kort over foreningens veje og ordensregler (bygget med `tools/kort`) |
| `aarshjul.php` | Årets gang. Bestyrelsen retter teksterne direkte på siden |
| `hjertestarter.html` | Hjertestarteren |
| `ny-beboer.php` | Ny beboer tilmelder sig kartoteket |
| `adgang.php` | Hvor login-koden fra mail eller postkort fører hen |
| `telefon.php` | Hvor QR-koden på telefonbrevet fører hen: personen skriver sit telefonnummer (og mail, hvis den mangler). Viser kun noget med en gyldig kode |
| `handelsbetingelser.php` | Betingelser for kortbetaling: pris, trækdato, afmelding, kort, CVR. Offentlig, så indløseren kan gennemgå den. Linket fra kontingent.php (ikke fra forsiden) |

### Medlemmer (kræver login)

| Side | Indhold |
|---|---|
| `vedtaegter.php` | Vedtægterne som tekst + underskrevet PDF |
| `generalforsamling.php` | Arkiv: dagsorden, referat, regnskab og bestyrelsesmøder (den sidste kun for medlemmer — ikke for ejendomsmæglere) |
| `medlemsfotos.php` | Medlemmernes billeder — alle kan lægge op |
| `kontingent.php` | Tilmeld husstandens kort, se betalinger, skift/afmeld kort |

### Bestyrelsen (kræver login som bestyrelse)

| Side | Indhold |
|---|---|
| `admin.php` | Ejendomsmæglere · Admin · Overblik, filtre, husstandslisten, kontingentindstillinger |
| `beboer-ret.php` | Ret/opret én person; send login; husstandens kontingent |
| `besked.php` | Send SMS og mail til beboerne; sendte beskeder grupperet pr. kanal og måned |
| `telefon-breve.php` | Printbare breve med personlig QR-kode til ejere uden telefonnummer (ikke medejere) (`?id=` for én). Kortet *QR-breve* på admin fører hertil |
| `beboer-import.php` | Læg bestyrelsens regneark ind i kartoteket (filen uploades — aldrig i git) |
| `bogfoering.php` | Regnskab: poster, banklinjer, årsregnskab, indstillinger. Kun bogholderen bogfører |
| `bilag.php` | Viser et regnskabsbilag (kvittering/faktura) — kun for bestyrelsen |

### Ejendomsmæglere (kræver personligt link)

| Side | Indhold |
|---|---|
| `maegler/XXXX-XXXX-XXXX-XXXX` | Linket fra mailen. Logger ind og sender videre |
| `maegler.php` | Fakta om foreningen, vedtægter, regnskaber, referater, dagsordener |

### Teknisk (ingen menu)

`login.php`, `logout.php`, `session-status.php`, `dokument.php` og `photo.php`
(serverer filer bag login), `kontingent-callback.php` (QuickPay kalder),
`kontingent-traek.php` (GitHub Actions kalder), `ejertjek.php`, `setup.php`
(engangsopsætning — låst, når der findes en bruger).

### Gamle adresser, der sender videre

`kontingent.html`, `betalingsservice.html`, `vedtaegter.html`, `aktiviteter.html`,
`regnskab.php`, `beboerkartotek.php`, `adgangskort.php`. **Slet dem ikke** — se
[princip 7](#7-filer-slettes-aldrig-fra-serveren).

---

## Funktionerne — og hvordan de virker

### Husstande og beboerkartoteket

- **Én husstand = én sommerhusadresse.** Til den hører personerne i
  `beboerkartotek` (ejer og medejere), postkortkoden i `adgangskort`, logins i
  `users`, kontingentet osv.
- De forskellige tabeller staver adresser forskelligt (fx *Hyldeskovvænget* /
  *Hylleskovvænget*). Derfor samles alt på en **foldet nøgle**:
  `admin_noegle($adresse)` i `includes/admin.php`. Brug altid den — aldrig
  adresseteksten — når noget skal kobles til en husstand.
- Kartoteket fyldes fra bestyrelsens regneark (`beboer-import.php`) og fra
  `ny-beboer.php`. Retter man i hånden, sker det på `beboer-ret.php`.
- **Manglende telefonnumre** hentes med brev: `telefon-breve.php` laver ét brev
  pr. ejer uden telefon (og uden telefon 2) — medejere er ikke med — med en personlig QR-kode til
  `telefon.php`. Koden (`tlf_kode`, 16 tegn) virker i 180 dage, genbruges, hvis
  brevet printes igen, og slettes, når nummeret er gemt. Brevet sendes til
  hjemmeadressen, ellers sommerhuset.
- **Roller kommer fra kartoteket:** står en persons mail på en række med
  bestyrelses-fluebenet, bliver personens login et bestyrelseslogin. Det sidste
  bestyrelseslogin kan aldrig miste rollen (ellers kunne ingen komme ind på admin).

### Login

- **Brugernavnet er mailadressen.** Adgangskoden vælger personen selv; den gemmes
  med `password_hash` (bcrypt).
- **Hver person får sin egen kode** (8 tegn, uden I/O/0/1) på sin egen mail, sendt
  fra admin. Koden er **unik og virker kun én gang**: den brændes
  (`kode_brugt_at`) i samme transaktion, som opretter loginnet.
- **Bekræftelse på mail**, når loginnet er oprettet (eller adgangskoden skiftet):
  adresse, hvilken mail man logger ind med og et link til siden — aldrig
  adgangskoden. Går mailen ikke af, er loginnet oprettet alligevel
  (`adgang_send_bekraeftelse()` i `includes/adgang.php`). Når man opretter sig,
  kan man trykke på et øje for at se den kode, man har skrevet.
- **Ny kode = gammel kode dør**, og personens eget login lukkes, til den nye er
  brugt. De andre på adressen røres ikke. Den, der trykker, kan ikke lukke sig selv ude.
- **Postkort med QR-kode** (`adgangskort`) er den ældre, fælles husstandskode.
  Den virker stadig flere gange, til ejeren får sin personlige kode.
- **Udsendelse i bunker:** "Send login til alle" og "til de udsøgte" sender 25 ad
  gangen (så serveren ikke løber tør for tid). En *runde* husker, hvem der allerede
  har fået en, så ingen får koden to gange.
- Lukkes en konto, bliver en, der sidder logget ind, smidt ud ved næste klik.
- Fem forkerte forsøg giver et minuts pause. Efter login sendes man tilbage til den
  side, man kom fra — kun sider på listen i `login.php` (så linket ikke kan misbruges).

### Admin-siden

- **Toppen:** *Ejendomsmæglere* (send link, aktive links) · *Admin* (knapper) ·
  *Overblik* (husstande, login-%, kontingent-%, kort, OIS, mangler oplysninger,
  mæglerlinks, afviste kort). Alle felter i overblikket fører til det rigtige filter.
- **Filtre** med nul husstande skjules (undtagen det valgte).
- **Listen:** Sommerhus · Login · Beboere · *år* · Ejer · Ret. Kolonnen med året er
  kontingentboksen (se nedenfor). *Ejer* er grøn/rød efter tjekket mod OIS, og
  gul, når ingen på adressen har en mail (`admin_mangler_kontakt()`). Rød vejer
  tungest. *Tlf* ved siden af ringer op — eller er lilla, når ingen har et
  telefonnummer, og fører så til Ret.

### Ejertjek (OIS)

BFE-nummeret er ejendommens nummer. Med det kan Ejer-knappen gå direkte til OIS.
En GitHub Action henter den 10. i hver måned ejernavnene, og admin farver knappen
grøn (en fra kartoteket står som ejer) eller rød (ingen gør). Se `tools/bfe/LAESMIG.md`.

**Kilde:** Navnene hentes fra det nye OIS (`nyt.ois.dk/api/ejer/get?bfe=`). I
december 2026 skjulte det i nogle dage navnene; skjuler det dem igen for en
ejendom, slås den op i **gammelt.ois.dk** i stedet (vejsøgning → husnummer →
stamsiden, "Ejers navn"). Detaljerne står øverst i `includes/ejertjek.php`.
Fejler et opslag, bliver de sidst hentede navne stående. Gammelt.ois.dk viser højst
30 husnumre pr. vej og forkorter mellemnavne — historikken sammenligner derfor
for- og efternavne, ikke hele navne.

**Ejerhistorik:** Hver gang navnene hos OIS skifter, gemmes en linje i
`ejertjek_historik`. Den vises under *Ret* på admin (beboer-ret.php) med den dato,
de nye navne blev set første gang.

### Ejendomsmæglere

- Bestyrelsen skriver mæglerens mail på admin (navn, firma og ejendom er frivillige).
- Mægleren får en mail med et **kort, personligt link**:
  `https://hesselbjergnord.dk/maegler/K7M2-P9QX-4HTW-8RNC` (16 tegn ≈ 80 bit).
- **Linket virker kun første gang**, der klikkes. Derefter er mægleren logget ind i
  den browser i resten af de **48 timer** fra afsendelsen — også hvis browseren lukkes.
- Login ligger i **sin egen cookie** (ikke PHP-sessionen, som serveren rydder efter
  ca. 24 minutter uden klik). Kun en SHA-256-hash af både link-kode og cookie gemmes.
- Mægleren ser kun `maegler.php` og dokumenterne — aldrig medlemsområdet.
- Et nyt link til samme mail lukker det gamle. Bestyrelsen kan lukke et link før tid.

### Kontingent med kort (QuickPay)

Kontingentet trækkes **halvårligt**: halvdelen af årets beløb på trækdatoen
(standard 1. marts) og halvdelen seks måneder senere (1. september). Året er
delt i terminer (`kontingent_betaling.termin` 1 og 2; 0 = hele året, kun via
bank). Antallet styres af `KONTINGENT_TERMINER` i `includes/kontingent.php`.

| Regel | Hvorfor |
|---|---|
| **Én kortaftale pr. husstand** (vedtægternes § 2: kontingent pr. ejendom) | En ny tilmelding (nyt kort, ny ejer) afløser den gamle, når kortet er godkendt |
| **Tilmelding trækker ingen penge** — første træk er på første trækdato efter tilmelding | Så ingen betaler dobbelt i et år, hvor de allerede har betalt på anden vis |
| **Hver trækdato er også betalingsfristen for sit halvår.** Årsbeløb og første trækdato sættes på admin; andet træk er 6 måneder efter | Bestyrelsen kan rette efter generalforsamlingen uden at røre koden |
| **En husstand kan have sit eget beløb**, sat under Ret (`kontingent_husstand`). Ellers gælder foreningens. 0 kr. = fritaget | Det er husstandens beløb, der vises og trækkes på kortet (`kontingent_beloeb_hus()`) |
| **Aldrig to træk for samme husstand og halvår** | Kørslen tjekker betalt/i gang før hvert træk og kører under en databaselås |
| **Afvist kort prøves 3 gange med 3 dages mellemrum**, derefter mail til medlemmet | Et nyt kort starter forfra |
| **Betaling via bank** registreres af kassereren på Ret-siden — for hele året eller ét halvår | Perioden tæller som betalt, og kortet trækkes ikke for den |
| **Kvittering på mail** ved hver kortbetaling | |

**Status pr. husstand** (boksen på admin og Ret — samme regler ét sted:
`kontingent_status()`):

| Farve | Betydning |
|---|---|
| 🟢 Betalt | Hele året betalt, eller alle halvår, der er forfaldet (kort eller bank). I overgangsåret **2026** regnes alle som betalt |
| 🔵 Kort tilmeldt | Kort tilmeldt, ikke trukket endnu |
| ⚪ Ikke betalt | Under 14 dage over fristen (fristen = første ubetalte halvårs trækdato) |
| 🟡 Ikke betalt | 14–20 dage over fristen |
| 🔴 Ikke betalt | 21 dage eller mere over fristen |

**Sådan løber pengene:**

1. Medlemmet sætter flueben i *Jeg accepterer betingelserne for automatisk
   kortbetaling* (tjekkes i browseren og på serveren; tid og version gemmes i
   `kontingent_aftale.betingelser_at/_version`) og trykker *Tilmeld kort* på
   `kontingent.php` → siden opretter et abonnement hos QuickPay og sender
   medlemmet til QuickPays betalingsvindue. Det samme gælder *Skift kort*.
2. Kortet godkendes (MitID/bankens app). QuickPay kalder `kontingent-callback.php`
   → aftalen bliver aktiv. Foreningen gemmer kun fx "Visa •••• 0008".
3. Hver morgen kalder GitHub Actions `kontingent-traek.php`. Er et halvårs
   trækdato nået, beder siden QuickPay om at trække halvårets beløb på hver
   aktiv aftale.
4. QuickPay svarer via callback → betalingen står som betalt/afvist, og
   medlemmet får kvittering.

Callbacks tjekkes med HMAC-SHA256 og kontoens private nøgle. Uden gyldig
signatur sker der intet. Uden QuickPay-nøgler er kortbetaling slået fra, og
siden siger "Kortbetaling åbner snart".

### Regnskab (`bogfoering.php`)

En enkel kassebog til regnskabsprotokollen (vedtægternes § 5). Regnskabsåret er
kalenderåret (§ 10). Hele bestyrelsen kan se alt; kun **bogholdere**
(`users.bogholder = 1`, typisk kassereren) kan bogføre. Er der ingen bogholder,
kan et bestyrelsesmedlem tage rollen på siden; derefter gives den videre under
*Indstillinger*.

- **Beholdninger** er der, hvor pengene står: *Bank* og *Clearhaus
  (kortbetalinger)* — penge, kortene er trukket for, men som endnu ikke er
  udbetalt. Hver har en startsaldo pr. 1. januar i startåret.
- **Ny postering** (formularen øverst under *Poster*) er kun til udgifter — beløbet
  trækkes fra hovedbankkontoen (en anden beholdning kan vælges bagefter under
  *Ret*). Bilag lægges på posteringen bagefter. **Indbetalinger** (kontingent via bank,
  Clearhaus' udbetalinger, renter) kommer ind med bankens fil i boksen
  **Bankafstemning** lige under, typisk to gange om året efter trækdatoerne.
  Der vælges, hvilken bankkonto filen er fra, og boksen viser for hver
  bankkonto, om bankens saldo stemmer med regnskabets.
- **Postering** = dato, tekst, beløb (+ ind / − ud), konto og beholdning. Får et
  bilagsnummer pr. år (`2027-14`). Kvitteringer (PDF/foto, højst 10 MB) lægges
  på og ligger i `uploads/bilag/` — de vises kun gennem `bilag.php`.
- **Overførsel** mellem beholdninger (fx Clearhaus' udbetaling til banken) giver
  to rækker med samme bilagsnummer og tæller ikke i resultatet.
- **Kontingent med kort bogføres af sig selv**, når siden åbnes: hver betalt
  kortbetaling (ikke test) bliver én indtægt på *Clearhaus*. Når Clearhaus
  udbetaler, bogføres banklinjen som *Overførsel ↔ Clearhaus*, og deres gebyr
  som udgift på Clearhaus. Kontingent betalt via bank bogføres **ikke**
  automatisk — det kommer med bankudtrækket, så det ikke tælles to gange.
- **Bankudtræk**: CSV fra netbanken. Siden gætter kolonnerne (dato, tekst, beløb,
  saldo), viser et eksempel og husker valget. Linjer, der er læst før, springes
  over (hash), så udtræk må overlappe. Hver linje får et kontoforslag ud fra
  tidligere linjer med samme tekst. Bankens saldo afstemmes mod regnskabet.
- **Fejl slettes aldrig** — en postering annulleres (står med en streg over).
  Manuelle poster kan rettes; poster fra bank/kort kun i tekst og konto. Alt
  skrives i `regnskab_log`.
- **Årsregnskab**: resultatopgørelse med sidste år, status
  (beholdninger 1/1 og 31/12) og kontrol af, at formue + resultat stemmer. Kan
  printes/gemmes som PDF til generalforsamlingen. CSV-udtræk til revisor.
- **År før kassebogen** (før startåret) er skrevet af fra de reviderede
  regnskaber: tal pr. konto (`regnskab_historik`) og status (`regnskab_historik_aar`).
  De vises under *Årsregnskab*, kan ikke rettes og bruges som "sidste år".
  2023–2025 er indlæst; kassebogen starter 1. januar 2026 med bankernes saldi
  31. december 2025 som startsaldi.
- **Lukning af år**: når generalforsamlingen har godkendt regnskabet, lukkes året.
  Derefter kan intet med dato i året ændres. Kan åbnes igen (skrives i loggen).

### Beskeder, mails og dokumenter

- **Beskeder** (`besked.php`): SMS og mail til udvalgte beboere. Se `tools/sms/LAESMIG.md`.
- **Mails** bruger ét fælles layout, `mail_brev_html()` i `includes/mail.php`: mørkeblå
  top med foreningens mærke, hilsen, en stor knap, tekst og bund. Mærket
  (`includes/mail-logo.jpg`) er **lagt ind i selve mailen** (`cid:logo`), så det
  ikke blokeres af mailprogrammet. Alle mails sendes både som tekst og HTML.
- **Dokumenter og billeder** ligger i `uploads/` (spærret) og serveres kun af
  `dokument.php`/`photo.php` efter login-tjek.

---

## Principper

Det her er det vigtigste i filen. De er grunden til, at koden ser ud, som den gør.

### 1. Personoplysninger må aldrig i git

Depotet er **offentligt**. Kartoteket rummer navne, adresser, mails og telefonnumre
på ca. 200 navngivne mennesker.

- Regneark (`*.csv`, `*.xls`, `*.xlsx`) er i `.gitignore`. De uploades via
  `beboer-import.php` og havner kun i databasen.
- Sider med personoplysninger er `noindex` og kræver login som bestyrelse.
- Del ikke skærmbilleder eller udtræk fra admin. Lokale forhåndsvisninger med
  rigtige data slettes, når de er set.

### 2. Hemmeligheder står kun to steder

- `public_html/includes/config.local.php` — **kun på serveren**, i `.gitignore`,
  udelukket fra udgivelsen.
- GitHub-secrets (FTP-adgang, `KONTINGENT_TOKEN`).

Kommer der en ny nøgle til, så tilføj den til `config.local.example.php` med en
forklaring — uden værdien.

### 3. Gem aldrig en kode, der kan bruges

| Hvad | Hvordan det gemmes |
|---|---|
| Adgangskoder | `password_hash` (bcrypt) |
| Mæglerlink og mæglercookie | Kun SHA-256-hash |
| Kortnumre | Slet ikke — de ligger kun hos QuickPay |
| Personlige login-koder | Engangs: brændes, når de bruges |
| QR-koder på telefonbreve | Engangs: slettes, når nummeret er gemt; udløber efter 180 dage |

Koder dannes med `random_int`/`random_bytes`, og sammenligninger med `hash_equals`.

### 4. Alt eller intet

Når flere ting skal ske sammen, sker de i **én transaktion**, og den gemmes først,
når det sidste trin (typisk mailen) er lykkedes. Fejler mailen, er intet ændret.
Eksempler: send login-kode, send mæglerlink, opret login og brænd koden.

Når noget kun må ske én gang, sker det i **én `UPDATE … WHERE … IS NULL`** og
tjekkes på `rowCount()` — så kan to klik samtidig ikke begge komme igennem.

### 5. Aldrig to gange

Alt, der sender eller trækker penge, må kunne køres igen uden skade:

- Login-udsendelser husker, hvem der har fået en kode.
- Kontingentkørslen tjekker for betalt/i gang og kører under `GET_LOCK`.
- QuickPay-callbacks kan komme flere gange; de gør kun noget første gang.

### 6. Databasen retter sig selv — og sletter aldrig

`includes/db.php` opretter tabeller med `CREATE TABLE IF NOT EXISTS` og tilføjer
kolonner efter tjek med `SHOW COLUMNS`. Ny kolonne? Gør det samme, og ret
`database/schema.sql`. **Brug aldrig `DROP`** på en tabel med data.

### 7. Filer slettes aldrig fra serveren

Udgivelsen fjerner aldrig filer på serveren. En side, der skal væk, laves derfor om
til en **viderestilling** og bliver i git — ellers står den gamle udgave tilbage.

### 8. `main` er live

Alt, der pushes til `main`, er på hjemmesiden få minutter efter. Push kun det, der
er færdigt og afprøvet. Er du i tvivl: kør deploy i hånden som *prøvekørsel*
(se `deploy.yml`).

### 9. Én regel ét sted

Regler, der bruges flere steder, ligger i én funktion, så siderne aldrig viser
noget forskelligt: `admin_noegle()` (husstand), `kontingent_status()` (farver),
`mail_brev_html()` (mails), `adresser.php` (adresser), `BEBOER_FELTER` (kartotekets felter).

### 10. Formularer

- Alle POST-formularer har et **CSRF-token** (`auth_csrf_token()` /
  `auth_csrf_valid()`).
- Efter en POST sendes man videre med et **redirect** (POST → redirect → GET), så et
  genindlæs ikke sender igen.
- Handlinger, der ikke kan fortrydes, spørger først (`data-bekraeft="…"` på formularen).

### 11. Skriv til mennesker

Koden, kommentarerne og teksterne er på **dansk**. Kommentarer forklarer **hvorfor**,
ikke hvad. Tekster til medlemmerne er korte og konkrete. Commit-beskeder siger, hvad
der er ændret, og hvorfor.

---

## Sådan arbejder du med koden

### Vigtigt om lokal udvikling

- `config.local.php` på en udviklers maskine peger på **produktionsdatabasen**.
  Et script, der henter `includes/db.php`, arbejder altså på de rigtige data —
  og `db.php` opretter/retter tabeller med det samme.
- **Mail kan ikke sendes lokalt.** Simplys mailserver tager kun imod mail fra deres
  egne webservere. Test mails ved at sende til dig selv fra den rigtige side.
- QuickPay kan afprøves uden konto: `qp_kald()` kan få falske svar gennem
  `$GLOBALS['qp_afproevning']` (kan ikke sættes udefra).

### Fremgangsmåde

1. **Ret koden.** Følg principperne ovenfor.
2. **Tjek syntaksen:** `php -l fil.php`.
3. **Afprøv uden at gemme.** Kør scenarier i en transaktion, der rulles tilbage
   (`$pdo->beginTransaction()` … `$pdo->rollBack()`). Byg forhåndsvisninger af
   sider og mails lokalt, og slet dem bagefter, hvis de har personoplysninger.
4. **Commit** med en dansk besked, der forklarer ændringen.
5. **Push til `main`** — det udgiver.
6. **Tjek den rigtige side**: offentlige sider skal svare 200, medlemssider sende
   til login (302), interne filer svare 403. Fx:
   `curl -s -o /dev/null -w "%{http_code}" https://hesselbjergnord.dk/admin.php`
7. **Se efter i browseren**, når du er logget ind.

### Når du tilføjer en ny side

- Kopiér menuen fra en side af samme slags (offentlig/medlem/bestyrelse), og tilføj
  det nye punkt på **alle** sider med menu.
- Kræver den login, så kald `auth_require()`, og tilføj siden til listen i `login.php`.
- Bestyrelsessider: tjek `beboer_can_manage($user)`. Sæt `noindex`.
- Offentlige sider: giv dem en `<meta name="description">`, kopiér canonical-, ikon- og
  `og:`-mærkerne fra `omraade.html` (ret adressen og teksterne), og tilføj siden i
  `sitemap.xml`.

### Søgemaskiner (SEO)

- `.htaccess` i roden sender alle sidevisninger til `https://hesselbjergnord.dk`
  (uden www). Kun GET/HEAD — en POST (fx QuickPay's callback) omdirigeres aldrig.
- `robots.txt` og `sitemap.xml` ligger i roden. Sitemap'en indsendes i Google
  Search Console og lister de offentlige sider.
- De offentlige sider har canonical, Open Graph (`og-billede.jpg`, 1200 × 630) og
  forsiden en schema.org-beskrivelse af foreningen (JSON-LD).
- Billederne er skaleret ned til højst 2400 pixel i bredden, og faviconet til 512 ×
  512 (plus `favicon-48.png` og `apple-touch-icon.png`). Nye billeder bør skaleres,
  før de lægges op — et billede direkte fra telefonen fylder 3–6 MB.

---

## Opsætning: nøgler og hemmeligheder

### `public_html/includes/config.local.php` (kun på serveren)

Kopiér `config.local.example.php` og udfyld:

| Nøgle | Bruges til |
|---|---|
| `db_host`, `db_port`, `db_name`, `db_user`, `db_pass` | Databasen hos Simply |
| `mail_from`, `mail_from_name`, `smtp_*` | Mail gennem Simplys SMTP |
| `suresms_apikey`, `sms_sender`, `sms_ca_bundle` | SMS (se `tools/sms/LAESMIG.md`) |
| `datafordeler_apikey` | Opslag af BFE-numre (`tools/bfe`) |
| `quickpay_api_key` | QuickPay: API-brugerens nøgle |
| `quickpay_private_key` | QuickPay: kontoens private nøgle (tjekker callbacks) |
| `kontingent_cron_token` | Hemmelighed, som GitHub Actions sender til `kontingent-traek.php` |

### GitHub-secrets (Settings → Secrets and variables → Actions)

| Secret | Bruges af |
|---|---|
| `FTP_SERVER`, `FTP_USER`, `FTP_PASS` | `deploy.yml` |
| `KONTINGENT_TOKEN` | `kontingent.yml` — samme værdi som `kontingent_cron_token` |

### Første bruger

Åbn `setup.php` én gang på en tom database. Den låser sig selv bagefter.

### QuickPay — fra test til drift

Se også `tools/quickpay/LAESMIG.md`. Testkort virker på en almindelig QuickPay-konto,
så længe testtransaktioner ikke er slået fra (Settings → Integration).

**A. Opsætning**

1. QuickPay-konto med indløsningsaftale hos Clearhaus, med tilladelse til
   **abonnementer/recurring**. Clearhaus gennemgår hjemmesiden — de kigger på
   `handelsbetingelser.php` (pris, betingelser, kortmærker, CVR, adresse, telefon).
   CVR står i `FORENING_CVR` i `includes/forening.php`.
2. Lav en API-bruger med adgang til abonnementer og betalinger. Sæt
   `quickpay_api_key`, `quickpay_private_key` og `kontingent_cron_token` i
   `config.local.php` på serveren, og `KONTINGENT_TOKEN` (samme værdi) i GitHub.
3. Læg den samme `config.local.php` lokalt, og kør:

   ```
   php tools/quickpay/proev-quickpay.php
   ```

   Den tjekker nøglerne, pinger QuickPay, opretter og lukker et engangsabonnement
   og selvtester callback-signaturen. **Den rører ikke databasen.**
4. Sæt beløb og trækdato under **Kontingent** på admin.

**B. Prøv et træk med det samme**

Kørslen springer en aftale over, hvis den blev aktiv på eller efter trækdagen
(`aktiv_at >= trækdag`) — det er reglen om, at tilmelding aldrig trækker i samme
omgang. Et kort tilmeldt i dag bliver derfor IKKE trukket i dag, heller ikke
hvis trækdatoen er sat til i går. Gør sådan:

1. Log ind, sæt flueben, og tilmeld testkortet `1000 0000 0000 0008` på `kontingent.php`.
   Tjek: aftalen er aktiv, viser "Visa •••• 0008" og et lilla *testkort*-mærke.
2. Vælg én af to:
   - **Dagen efter:** sæt trækdatoen på admin til **dagens dato**, eller
   - **Samme dag:** ryk testaftalen én dag tilbage i phpMyAdmin hos Simply og sæt
     trækdatoen til dagens dato:

     ```sql
     UPDATE kontingent_aftale SET aktiv_at = aktiv_at - INTERVAL 1 DAY
      WHERE test = 1 AND status = 'aktiv';
     ```
3. GitHub → Actions → *Kontingent* → *Run workflow*. Loggen skal vise `"trukket":1`.
4. Tjek: betalingen står som *Betalt* på `kontingent.php`, kvitteringen er kommet
   på mail, og betalingen findes i QuickPay Manager med det rigtige beløb
   (halvdelen af årets kontingent, fx 300,00 DKK — ikke 3,00 eller 30.000).
5. Prøv et afvist træk med `1000 0000 0000 0065` (skift kort → kør igen). Efter
   3 afvisninger med 3 dages mellemrum får medlemmet en mail.
6. **Sæt trækdatoen tilbage** til den rigtige dato på admin.

Trækdatoen gælder ALLE aktive aftaler. Prøv kun et træk, før rigtige medlemmer
har tilmeldt kort.

**C. Ryd op, før testtilstand slås fra**

1. Afmeld testkortet på `kontingent.php` (lukker abonnementet hos QuickPay).
2. I phpMyAdmin — se først, hvad der fjernes:

   ```sql
   SELECT id, adresse, status, kort, test FROM kontingent_aftale
    WHERE test = 1 OR status = 'oprettet';
   SELECT id, adresse, aar, status, test FROM kontingent_betaling WHERE test = 1;
   ```

   Ingen af dem må stå som `aktiv`. Fjern dem så:

   ```sql
   DELETE FROM kontingent_betaling WHERE test = 1;
   DELETE FROM kontingent_aftale WHERE (test = 1 OR status = 'oprettet') AND status <> 'aktiv';
   ```

   (`oprettet` er tilmeldinger, der blev afbrudt i betalingsvinduet. Før drift er
   det kun prøver; efter drift skal de blive stående.)
3. Slå testtransaktioner fra i QuickPay Manager (Settings → Integration).
4. Tilmeld ét rigtigt kort (fx kassererens) og kontrollér, at det står uden testmærke.

---

## Automatiske kørsler

| Workflow | Hvornår | Hvad |
|---|---|---|
| `deploy.yml` | Ved push til `main` (eller i hånden, evt. som prøvekørsel) | Lægger `public_html/` op med FTP. Springer `uploads/`, `bestyrelse/` og `config.local.php` over |
| `ejertjek.yml` | Den 10. i hver måned kl. 04 UTC | Henter ejernavne fra gammelt.ois.dk i omgange |
| `kontingent.yml` | Hver morgen kl. 04 UTC | Trækker halvårets kontingent, når en trækdato er nået. Gør intet uden `KONTINGENT_TOKEN` |

---

## Databasen

Alle tabeller er beskrevet i `database/schema.sql` og oprettes af `includes/db.php`.

| Tabel | Indhold |
|---|---|
| `users` | Logins (mail, bcrypt-hash, rolle, adresse) |
| `beboerkartotek` | Personer pr. husstand; personlig login-kode (`kode`, `kode_brugt_at`) |
| `adgangskort` | Postkortenes fælles husstandskoder |
| `documents`, `member_photos` | Arkiv og billeder (filerne ligger i `uploads/`) |
| `aarshjul` | Årshjulets tekster |
| `ejertjek` | Ejernavne fra OIS pr. husstand |
| `ejertjek_historik` | Ejerskifter hos OIS pr. husstand (vises under Ret) |
| `messages`, `message_recipients` | Sendte SMS/mails |
| `maegleradgang` | Mæglerlinks (kun hashes), udløb, brug |
| `indstillinger` | Kontingentets beløb (øre) og trækdato |
| `kontingent_husstand` | En husstands eget kontingent, hvis det ikke er foreningens |
| `kontingent_aftale` | Kortaftaler hos QuickPay — én aktiv pr. husstand |
| `kontingent_betaling` | Hvert træk/hver bankbetaling pr. husstand og år |
| `regnskab_beholdning`, `regnskab_konto` | Regnskabets beholdninger (bank, Clearhaus) og kontoplan |
| `regnskab_post` | Kassebogen — én række pr. bevægelse; `kilde_ref` er unik, så intet bogføres to gange |
| `regnskab_bilag` | Kvitteringer pr. postering (filerne ligger i `uploads/bilag/`) |
| `regnskab_bank` | Linjer fra bankudtræk; status ny/bogført/sprunget over |
| `regnskab_log` | Hvem gjorde hvad (`regnskab_budget` er ikke i brug) |
| `regnskab_historik`, `regnskab_historik_aar` | Godkendte regnskaber fra før kassebogen (tal pr. konto og status) |

Beløb gemmes i **øre** (125000 = 1.250,00 kr.).

---

## Løse ender

- **QuickPay er ikke sat op endnu.** Koden er gennemgået mod QuickPays
  dokumentation (abonnementer, callbacks, testkort), og `tools/quickpay/proev-quickpay.php`
  prøver nøgler og abonnementskaldene af. Det første rigtige testtræk (trin B ovenfor)
  skal bekræfte tre ting, dokumentationen ikke er klar om: at beløb er i øre, at
  `metadata.brand`/`last4` står på abonnementet efter godkendelse, og hvilke
  operationer (`recurring`, `capture`) og `state` et træk ender med.
- **Betingelserne skal godkendes af bestyrelsen** — især teksten om fortrydelsesret
  og tilbagebetaling (`includes/betingelser.php`). Ændres teksten væsentligt, så hæv
  `BETINGELSER_VERSION`.
- **Ingen forhåndsbesked før trækket.** Kortselskaberne anbefaler at give besked
  nogle dage før et årligt træk. Kan laves som en mail fra kørslen ~7 dage før.
- **2026 mangler i kassebogen**: startsaldi og kontoplan er på plads, men årets
  bevægelser skal ind (bankudtræk for begge konti). Bankens CSV-format er kun
  prøvet med eksempler — tjek gættet ved første indlæsning.
- **`opret-medlemmer.php`** (gammel side til at oprette logins i bulk) virker stadig
  for bestyrelsen, men intet linker til den. Kan fjernes (laves om til viderestilling).
- **`TODO.md`** har resten: SEO, billedstørrelser, robots.txt/sitemap m.m.

---

## Ordliste

| Ord | Betydning |
|---|---|
| **Husstand** | Én sommerhusadresse med dens ejere. Nøglen er `admin_noegle()` |
| **Kartoteket** | `beboerkartotek` — hvem der bor hvor |
| **Personlig kode** | Engangskode på mail, der giver ét login |
| **Postkort / adgangskort** | Den ældre, fælles husstandskode med QR |
| **BFE** | Bestemt Fast Ejendom — ejendommens nummer, bruges til OIS-opslag |
| **OIS** | Den offentlige informationsserver med ejeroplysninger |
| **Kortaftale** | Et abonnement hos QuickPay: husstandens gemte kort |
| **Trækdato** | Dagen, et halvårs kontingent trækkes (1. marts og 1. september) — også betalingsfristen |
| **Termin** | Et halvår: termin 1 og 2. En bankbetaling for hele året har termin 0 |
| **Overgangsår** | 2026: alle regnes som betalt; første korttræk er i 2027 |
| **Mæglerlink** | Personligt engangslink til en ejendomsmægler, gyldigt i 48 timer |