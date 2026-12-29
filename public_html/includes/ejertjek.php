<?php
/**
 * Ejertjek — står ejeren i kartoteket også som ejer hos OIS?
 *
 * Én gang om måneden (den 10.) henter ejertjek.php ejernavnene fra OIS for
 * hver husstand og gemmer dem i tabellen ejertjek. Selve sammenligningen
 * sker først, når admin.php vises — så retter bestyrelsen et navn i
 * kartoteket, skifter Ejer-knappen farve med det samme, uden at OIS skal
 * spørges igen.
 *
 * Skifter navnene hos OIS, gemmes de nye også i ejertjek_historik. Den
 * vises under Ret (beboer-ret.php), så bestyrelsen kan følge ejerskifterne.
 *
 * HVOR NAVNENE KOMMER FRA
 * Først det nye OIS: nyt.ois.dk/search/<BFE> henter navnene fra
 * /api/ejer/get?bfe=<BFE>, som svarer uden login. Det er hurtigt og går på
 * BFE-nummeret, så adressen er altid den rigtige.
 *
 * I december 2026 skjulte det nye OIS i nogle dage navnene ("Forbeholdt
 * ejer - kræver at du er logget på"). Sker det igen, slår kørslen selv over
 * på det gamle OIS (gammelt.ois.dk), der viser navnene på ejendommens
 * stamside. Det gamle OIS er en ASP.NET-side uden API, så opslaget
 * efterligner en browser:
 *
 *   1. Forsiden hentes (giver en session-cookie og formularens felter).
 *   2. Vejkoden slås op (GetVejeIKommune). Birkevænget og Elmevænget
 *      findes også i Rudkøbing, så vejen i Hesselbjerg vælges.
 *   3. Søgningen sendes. Resultatet er en liste over husnumre på vejen.
 *   4. For hvert husnummer: klik på det (postback), hent navigationen, og
 *      hent stamsiden (PARAM=STAM), hvor "Ejers navn" står.
 *
 * Formularer skal sendes i Windows-1252 — sendes de i UTF-8, kommer der
 * bare et tomt resultat. Søgeresultatet viser højst 30 husnumre, så på
 * lange veje (Ristingevej) kan de høje numre ikke findes. Det gamle OIS
 * forkorter også mellemnavne ("Anne Hansen" for "Anne Marie Juul Hansen"), så
 * historikken sammenligner for- og efternavne, ikke hele navne.
 *
 * Fejler et opslag, bliver de sidst hentede navne stående.
 */

require_once __DIR__ . '/admin.php';

/** Hvor gammelt et tjek må være, før det tages igen. Lidt under en måned. */
const EJERTJEK_DAGE = 25;

/**
 * Husstande pr. kald med det nye OIS. Med pausen nedenfor tager det knap et
 * halvt minut, så der er tid til nogle opslag i det gamle OIS bagefter.
 */
const EJERTJEK_AD_GANGEN = 12;

/**
 * Højst så mange husstande pr. kald i det gamle OIS. Et husnummer koster
 * fire sider og en vej fire mere — op til 20 sekunder pr. husstand.
 */
const EJERTJEK_AD_GANGEN_GAMMELT = 4;

/**
 * Pause mellem to opslag i det nye OIS, i mikrosekunder. OIS har en grænse
 * for, hvor hurtigt man må spørge: med 0,3 sekunder gik fem igennem, og så
 * svarede resten 429.
 */
const EJERTJEK_PAUSE = 2000000;

/** Pause før hver side i det gamle OIS, i mikrosekunder. */
const EJERTJEK_PAUSE_GAMMELT = 1000000;

const EJERTJEK_OIS = 'https://gammelt.ois.dk/';

/** Kommunekoden for Langeland. */
const EJERTJEK_KOMMUNE = '482';

/**
 * Henter ejernavnene på en ejendom.
 *
 * Returnerer ['ok' => bool, 'navne' => [], 'fejl' => string, 'for_hurtigt' => bool].
 * for_hurtigt betyder, at OIS bad os vente (429) — så er der intet galt
 * med ejendommen, og den skal bare spørges igen senere.
 */
function ejertjek_hent_ois(string $bfe): array
{
    $ch = curl_init('https://nyt.ois.dk/api/ejer/get?bfe=' . rawurlencode($bfe));
    $opt = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
        CURLOPT_USERAGENT => 'Grundejerforeningen Hesselbjerg Nord (ejertjek)',
    ];

    $ca = (string)(sms_config()['sms_ca_bundle'] ?? '');

    // Kun hvis filen findes. config.local.php kan være kopieret fra en
    // Windows-maskine med en sti, der ikke findes på serveren — og så
    // fejler hvert eneste opslag, som det gjorde første gang.
    if ($ca !== '' && is_readable($ca)) {
        $opt[CURLOPT_CAINFO] = $ca;
    }

    curl_setopt_array($ch, $opt);
    $svar = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $fejl = curl_error($ch);
    curl_close($ch);

    // Et stykke af svaret kommer med i fejlen — er det en blokeringsside,
    // står det der.
    $uddrag = trim(mb_substr(preg_replace('/\s+/', ' ', strip_tags((string)$svar)) ?? '', 0, 120));
    $uddrag = $uddrag !== '' ? ' (' . $uddrag . ')' : '';

    if ($status === 429) {
        return ['ok' => false, 'navne' => [], 'fejl' => 'OIS bad os vente' . $uddrag, 'for_hurtigt' => true];
    }

    if ($svar === false || $status !== 200) {
        return ['ok' => false, 'navne' => [], 'fejl' => 'OIS svarede ' . ($status ?: $fejl) . $uddrag];
    }

    $data = json_decode((string)$svar, true);

    if (!is_array($data) || !isset($data['ejerdata']) || !is_array($data['ejerdata'])) {
        return ['ok' => false, 'navne' => [], 'fejl' => 'OIS svarede noget uventet' . $uddrag];
    }

    $navne = [];
    $kraeverLogin = false;

    foreach ($data['ejerdata'] as $ejer) {
        $kraeverLogin = $kraeverLogin || stripos((string)($ejer['coName'] ?? ''), 'logget på') !== false;

        $navn = trim((string)($ejer['name'] ?? ''));

        // Har en ejer navne- og adressebeskyttelse, står der en
        // forklaring i stedet for navnet. Den er ikke et navn.
        if ($navn === '' || stripos($navn, 'forbeholdt') !== false || stripos($navn, 'beskyttet') !== false) {
            continue;
        }

        $navne[] = $navn;
    }

    if ($navne === [] && $kraeverLogin) {
        return ['ok' => false, 'navne' => [], 'fejl' => 'OIS viser kun ejernavne for den, der er logget ind', 'skjult' => true];
    }

    if ($navne === []) {
        return ['ok' => false, 'navne' => [], 'fejl' => 'OIS viser ingen ejernavne'];
    }

    return ['ok' => true, 'navne' => $navne, 'fejl' => ''];
}

/** En curl-forbindelse til det gamle OIS, der husker session-cookien. */
function ejertjek_ois_forbindelse()
{
    $ch = curl_init();
    $opt = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_COOKIEFILE => '',
        CURLOPT_USERAGENT => 'Mozilla/5.0 (Grundejerforeningen Hesselbjerg Nord, ejertjek)',
    ];

    $ca = (string)(sms_config()['sms_ca_bundle'] ?? '');

    // Kun hvis filen findes. config.local.php kan være kopieret fra en
    // Windows-maskine med en sti, der ikke findes på serveren.
    if ($ca !== '' && is_readable($ca)) {
        $opt[CURLOPT_CAINFO] = $ca;
    }

    curl_setopt_array($ch, $opt);

    return $ch;
}

/**
 * Henter én side hos det gamle OIS. $post er en formular (array, sendes i
 * Windows-1252) eller JSON (string). Kaster en RuntimeException ved fejl.
 */
function ejertjek_ois_side($ch, string $sti, $post = null): string
{
    usleep(EJERTJEK_PAUSE_GAMMELT);

    $hoveder = ['Referer: ' . EJERTJEK_OIS . 'UI/GlobalStuff/ForsideNew.aspx'];
    curl_setopt($ch, CURLOPT_URL, EJERTJEK_OIS . $sti);

    if ($post === null) {
        curl_setopt($ch, CURLOPT_HTTPGET, true);
    } elseif (is_array($post)) {
        $felter = [];

        foreach ($post as $k => $v) {
            $felter[] = rawurlencode((string)$k) . '='
                . rawurlencode(mb_convert_encoding((string)$v, 'Windows-1252', 'UTF-8'));
        }

        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, implode('&', $felter));
        $hoveder[] = 'Content-Type: application/x-www-form-urlencoded';
    } else {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
        $hoveder[] = 'Content-Type: application/json; charset=utf-8';
    }

    curl_setopt($ch, CURLOPT_HTTPHEADER, $hoveder);
    $svar = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);

    if ($svar === false || $status !== 200) {
        throw new RuntimeException('OIS svarede ' . ($status ?: curl_error($ch)));
    }

    // Nogle sider er UTF-8, andre Windows-1252.
    return mb_check_encoding($svar, 'UTF-8') ? $svar : mb_convert_encoding($svar, 'UTF-8', 'Windows-1252');
}

/** Formularens felter (skjulte og tekst) fra en side, som navn => værdi. */
function ejertjek_ois_felter(string $html): array
{
    $ud = [];
    preg_match_all('/<input\b[^>]*>/i', $html, $m);

    foreach ($m[0] as $tag) {
        if (!preg_match('/\bname="([^"]*)"/i', $tag, $n)) {
            continue;
        }

        $type = preg_match('/\btype="([^"]*)"/i', $tag, $t) ? strtolower($t[1]) : 'text';

        if (in_array($type, ['submit', 'button', 'image', 'checkbox', 'radio'], true)) {
            continue;
        }

        $v = preg_match('/\bvalue="([^"]*)"/i', $tag, $vv) ? $vv[1] : '';
        $ud[html_entity_decode($n[1], ENT_QUOTES, 'UTF-8')] = html_entity_decode($v, ENT_QUOTES, 'UTF-8');
    }

    return $ud;
}

/** En adresse til sammenligning: små bogstaver, ét mellemrum. */
function ejertjek_ois_norm(string $s): string
{
    return mb_strtolower(trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($s), ENT_QUOTES, 'UTF-8')) ?? ''));
}

/**
 * Søger en vej frem. Returnerer [søgeresultatets side, husnumre], hvor
 * husnumre er normaliseret adresse => postback-mål.
 */
function ejertjek_ois_vej($ch, string $vej): array
{
    $forside = ejertjek_ois_side($ch, 'UI/GlobalStuff/ForsideNew.aspx');

    $json = ejertjek_ois_side($ch, 'UI/GlobalStuff/ForsideNew.aspx/GetVejeIKommune', json_encode(
        ['Input_searchstr' => $vej, 'KomKode' => EJERTJEK_KOMMUNE, 'VejKode' => ''],
        JSON_UNESCAPED_UNICODE
    ));
    $veje = json_decode((string)(json_decode($json, true)['d'] ?? ''), true)['Vej'] ?? [];
    $veje = array_values(array_filter($veje, fn($v) => ($v['vejnavn'] ?? '') === $vej));
    $her = array_values(array_filter($veje, fn($v) => str_contains((string)($v['label'] ?? ''), 'Hesselbjerg')));
    $valgt = $her[0] ?? $veje[0] ?? null;

    if ($valgt === null) {
        throw new RuntimeException('OIS kender ikke vejen');
    }

    $felter = ejertjek_ois_felter($forside);
    $felter = array_merge($felter, [
        'Action' => 'SoegAlm',
        'autocomplete_komnr' => str_pad(EJERTJEK_KOMMUNE, 4, '0', STR_PAD_LEFT),
        'autocomplete_vejkode' => (string)$valgt['vejkode'],
        'autocomplete_vejnavn' => $vej,
        'txtKommune_AlmSoeg' => 'Langeland Kommune',
        'txtVejnavn_AlmSog' => $vej,
    ]);
    ejertjek_ois_side($ch, 'UI/GlobalStuff/ForsideNew.aspx', $felter);

    return ejertjek_ois_resultat($ch);
}

/** Søgeresultatet for den vej, sessionen sidst søgte på. */
function ejertjek_ois_resultat($ch): array
{
    $side = ejertjek_ois_side($ch, 'UI/Sogeresultat/Sogeresultat.aspx');
    $huse = [];
    preg_match_all('/__doPostBack\(&#39;(DalVejnavne\$ctl\d+\$LnkVejnavn)&#39;.*?">(.*?)<\/a>/s', $side, $m, PREG_SET_ORDER);

    foreach ($m as $h) {
        $huse[ejertjek_ois_norm($h[2])] ??= $h[1];
    }

    return [$side, $huse];
}

/**
 * Klikker på et husnummer i søgeresultatet og læser stamsiden.
 * Returnerer [navne, beliggenhed].
 */
function ejertjek_ois_stam($ch, string $resultat, string $maal): array
{
    $felter = ejertjek_ois_felter($resultat);
    $felter['__EVENTTARGET'] = $maal;
    $felter['__EVENTARGUMENT'] = '';
    ejertjek_ois_side($ch, 'UI/Sogeresultat/Sogeresultat.aspx', $felter);

    $nav = ejertjek_ois_side($ch, 'UI/Navigation/Navigation.aspx');

    // Linket står i et selectLeaf(...)-kald og slutter ved &quot; eller et anførselstegn.
    if (!preg_match('/SideVisning\.aspx\?PARAM=STAM.*?(?=&quot;|["\'])/', $nav, $m)) {
        throw new RuntimeException('OIS viste ingen stamside');
    }

    // Det første link har adressen med som TITLE (med mellemrum og æøå),
    // og den afviser curl. Den skal ikke bruges, så den skæres fra.
    $url = preg_replace('/&TITLE=.*$/s', '', html_entity_decode($m[0], ENT_QUOTES, 'UTF-8')) ?? '';
    $stam = ejertjek_ois_side($ch, 'UI/SideVisning/' . str_replace(' ', '%20', $url));
    $navne = [];
    $beliggenhed = '';
    preg_match_all('/<tr\b[^>]*>(.*?)<\/tr>/s', $stam, $raekker);

    foreach ($raekker[1] as $r) {
        preg_match_all('/<td\b[^>]*>(.*?)<\/td>/s', $r, $c);
        $celler = array_map(
            fn($x) => trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($x), ENT_QUOTES, 'UTF-8')) ?? ''),
            $c[1]
        );

        if ($celler === []) {
            continue;
        }

        $vaerdi = $celler[count($celler) - 1];

        // Har en ejer navne- og adressebeskyttelse, står der en forklaring
        // i stedet for navnet. Den er ikke et navn.
        if ($celler[0] === 'Ejers navn' && $vaerdi !== ''
            && stripos($vaerdi, 'beskyttet') === false && stripos($vaerdi, 'forbeholdt') === false) {
            $navne[] = $vaerdi;
        }

        if ($celler[0] === 'Beliggenhed' && $beliggenhed === '') {
            $beliggenhed = $vaerdi;
        }
    }

    return [$navne, $beliggenhed];
}

/**
 * Henter ejernavnene for adresser på samme vej.
 *
 * $adresser er nøgle => adresse ("Ahornvænget 1"). Returnerer nøgle =>
 * ['ok' => bool, 'navne' => [], 'fejl' => string]. Fejlen er aldrig et navn.
 */
function ejertjek_hent_vej(string $vej, array $adresser): array
{
    $ud = [];
    $ch = ejertjek_ois_forbindelse();

    try {
        [$resultat, $huse] = ejertjek_ois_vej($ch, $vej);
    } catch (RuntimeException $ex) {
        curl_close($ch);

        return array_map(fn() => ['ok' => false, 'navne' => [], 'fejl' => $ex->getMessage()], $adresser);
    }

    foreach ($adresser as $noegle => $adresse) {
        $norm = ejertjek_ois_norm($adresse);
        $maal = $huse[$norm] ?? null;

        if ($maal === null) {
            $ud[$noegle] = ['ok' => false, 'navne' => [], 'fejl' => 'Adressen står ikke i søgeresultatet hos OIS'];
            continue;
        }

        try {
            [$navne, $beliggenhed] = ejertjek_ois_stam($ch, $resultat, $maal);
            $bel = ejertjek_ois_norm($beliggenhed);

            if ($bel !== $norm && !str_starts_with($bel, $norm . ' ') && !str_starts_with($bel, $norm . ',')) {
                $ud[$noegle] = ['ok' => false, 'navne' => [], 'fejl' => 'OIS viste en anden adresse'];
            } elseif ($navne === []) {
                $ud[$noegle] = ['ok' => false, 'navne' => [], 'fejl' => 'OIS viser ingen ejernavne'];
            } else {
                $ud[$noegle] = ['ok' => true, 'navne' => $navne, 'fejl' => ''];
            }

            // Tilbage til søgeresultatet til næste husnummer. Er det væk,
            // søges vejen frem igen.
            [$resultat, $nyeHuse] = ejertjek_ois_resultat($ch);

            if ($nyeHuse === []) {
                [$resultat, $nyeHuse] = ejertjek_ois_vej($ch, $vej);
            }

            $huse = $nyeHuse;
        } catch (RuntimeException $ex) {
            $ud[$noegle] = ['ok' => false, 'navne' => [], 'fejl' => $ex->getMessage()];
            break;
        }
    }

    curl_close($ch);

    // Adresser, der ikke nåede at blive slået op, fordi OIS fejlede.
    foreach ($adresser as $noegle => $adresse) {
        $ud[$noegle] ??= ['ok' => false, 'navne' => [], 'fejl' => 'Ikke nået — OIS fejlede på vejen'];
    }

    return $ud;
}

/** Et navn som ord til sammenligning: "Søren Ø. Hansen" → ['soren', 'o', 'hansen']. */
function ejertjek_ord(string $navn): array
{
    $navn = mb_strtolower(trim($navn));
    $navn = strtr($navn, [
        'æ' => 'ae', 'ø' => 'oe', 'å' => 'aa', 'ä' => 'ae', 'ö' => 'oe', 'ü' => 'u', 'é' => 'e',
    ]);
    $navn = preg_replace('/[^a-z0-9]+/', ' ', $navn) ?? '';

    return array_values(array_filter(explode(' ', $navn), 'strlen'));
}

/**
 * Passer ét navn fra OIS på et navn i kartoteket?
 *
 * Ja, hvis de er ens, eller hvis OIS-navnets fornavn og efternavn begge
 * står i kartotekets navn. Så tæller mellemnavne ikke med, og
 * "Dorte S. og Torben H. Pedersen" passer på både Dorte og Torben
 * Pedersen hos OIS.
 */
function ejertjek_navn_passer(string $ois, string $kartotek): bool
{
    $o = ejertjek_ord($ois);
    $k = ejertjek_ord($kartotek);

    if ($o === [] || $k === []) {
        return false;
    }

    if ($o === $k) {
        return true;
    }

    if (count($o) < 2) {
        return false;
    }

    return in_array($o[0], $k, true) && in_array($o[count($o) - 1], $k, true);
}

/** Alle gemte tjek, efter husstandens nøgle. */
function ejertjek_alle(PDO $pdo): array
{
    $ud = [];

    foreach ($pdo->query('SELECT * FROM ejertjek')->fetchAll() as $r) {
        $ud[$r['noegle']] = $r;
    }

    return $ud;
}

/** BFE-nummeret på en husstand, eller tom streng. */
function ejertjek_bfe(array $hus): string
{
    foreach ($hus['personer'] as $p) {
        $bfe = bfe_for_raekke($p);

        if ($bfe !== '') {
            return $bfe;
        }
    }

    return bfe_for_raekke(['sommerhusadresse' => $hus['adresse']]);
}

/**
 * Farven på Ejer-knappen.
 *
 * 'ok'     mindst én fra kartoteket står som ejer hos OIS (grøn)
 * 'nej'    ingen af dem står der (rød)
 * 'ukendt' ikke tjekket endnu, tjekket på et andet BFE-nummer, eller OIS
 *          har aldrig vist navne — det er ikke det samme som forkert
 *
 * Fejlede det sidste opslag, men har et tidligere givet navne, bruges de.
 *
 * Returnerer ['farve' => ..., 'tekst' => forklaringen til musen].
 */
function ejertjek_status(array $hus, ?array $tjek, string $bfe): array
{
    if ($tjek === null || $tjek['bfe'] !== $bfe) {
        return ['farve' => 'ukendt', 'tekst' => 'Ejeren er ikke tjekket mod OIS endnu.'];
    }

    $dato = date('d-m-Y', strtotime((string)$tjek['tjekket_at']));
    $navne = json_decode((string)$tjek['ois_navne'], true) ?: [];

    if ($navne === []) {
        return ['farve' => 'ukendt', 'tekst' => 'Kunne ikke tjekkes ' . $dato . ': ' . ($tjek['fejl'] ?: 'ingen navne') . '.'];
    }

    $navneDato = date('d-m-Y', strtotime((string)($tjek['navne_at'] ?? $tjek['tjekket_at'])));
    $ejere = 'Ejere hos OIS ' . $navneDato . ': ' . implode(', ', $navne) . '.';

    if ($tjek['fejl'] !== '') {
        $ejere .= ' Opslaget ' . $dato . ' fejlede: ' . $tjek['fejl'] . '.';
    }

    foreach ($navne as $ois) {
        foreach ($hus['personer'] as $p) {
            if (ejertjek_navn_passer($ois, (string)$p['kontaktperson'])) {
                return ['farve' => 'ok', 'tekst' => $ejere];
            }
        }
    }

    return ['farve' => 'nej', 'tekst' => $ejere . ' Ingen af dem står i kartoteket på adressen.'];
}

/** Ejerhistorikken for en husstand, nyeste først. Navnene som array. */
function ejertjek_historik(PDO $pdo, string $noegle): array
{
    $s = $pdo->prepare('SELECT * FROM ejertjek_historik WHERE noegle = :n ORDER BY set_at DESC, id DESC');
    $s->execute([':n' => $noegle]);
    $ud = [];

    foreach ($s->fetchAll() as $r) {
        $r['navne'] = json_decode((string)$r['ois_navne'], true) ?: [];
        $ud[] = $r;
    }

    return $ud;
}

/** Samme ejere? Rækkefølgen hos OIS skifter, så den tæller ikke. */
function ejertjek_samme_navne(array $a, array $b): bool
{
    sort($a);
    sort($b);

    return $a === $b;
}

/**
 * Samme ejere, selv om navnene er skrevet lidt forskelligt? Det gamle OIS
 * forkorter mellemnavne, så "Anne Hansen" og "Anne Marie Juul Hansen" er den
 * samme. Lige mange navne, og hvert navn passer på et af de andre.
 */
function ejertjek_samme_ejere(array $a, array $b): bool
{
    if (count($a) !== count($b)) {
        return false;
    }

    foreach ($a as $x) {
        $fundet = false;

        foreach ($b as $y) {
            if (ejertjek_navn_passer($x, $y) || ejertjek_navn_passer($y, $x)) {
                $fundet = true;
                break;
            }
        }

        if (!$fundet) {
            return false;
        }
    }

    return true;
}

/**
 * Gemmer navnene fra et vellykket opslag — og en linje i historikken, hvis
 * de er anderledes end sidst.
 */
function ejertjek_gem_navne(PDO $pdo, string $noegle, string $adresse, string $bfe, array $navne): void
{
    $json = json_encode($navne, JSON_UNESCAPED_UNICODE);

    $pdo->prepare(
        'INSERT INTO ejertjek (noegle, adresse, bfe, ois_navne, fejl, tjekket_at, navne_at)
         VALUES (:n, :a, :b, :o, \'\', NOW(), NOW())
         ON DUPLICATE KEY UPDATE adresse = VALUES(adresse), bfe = VALUES(bfe),
           ois_navne = VALUES(ois_navne), fejl = \'\', tjekket_at = NOW(), navne_at = NOW()'
    )->execute([':n' => $noegle, ':a' => $adresse, ':b' => $bfe, ':o' => $json]);

    $sidste = ejertjek_historik($pdo, $noegle)[0]['navne'] ?? null;

    if ($sidste === null || !ejertjek_samme_ejere($sidste, $navne)) {
        $pdo->prepare(
            'INSERT INTO ejertjek_historik (noegle, adresse, bfe, ois_navne, set_at)
             VALUES (:n, :a, :b, :o, NOW())'
        )->execute([':n' => $noegle, ':a' => $adresse, ':b' => $bfe, ':o' => $json]);
    }
}

/**
 * Gemmer et fejlet opslag. Navnene fra sidst bliver stående — kun fejlen
 * og tidspunktet skrives.
 */
function ejertjek_gem_fejl(PDO $pdo, string $noegle, string $adresse, string $bfe, string $fejl): void
{
    $pdo->prepare(
        'INSERT INTO ejertjek (noegle, adresse, bfe, ois_navne, fejl, tjekket_at)
         VALUES (:n, :a, :b, \'[]\', :f, NOW())
         ON DUPLICATE KEY UPDATE adresse = VALUES(adresse), bfe = VALUES(bfe),
           fejl = VALUES(fejl), tjekket_at = NOW()'
    )->execute([':n' => $noegle, ':a' => $adresse, ':b' => $bfe, ':f' => mb_substr($fejl, 0, 255)]);
}

/**
 * Tjekker de husstande, hvis tjek er for gammelt — højst $max ad gangen.
 *
 * Det nye OIS spørges først. De ejendomme, hvor det skjuler navnene, slås
 * op i det gamle OIS bagefter (højst EJERTJEK_AD_GANGEN_GAMMELT pr. kald).
 *
 * Returnerer ['tjekket' => int, 'fejl' => int, 'mangler' => int,
 * 'pause' => bool, 'gammelt_ois' => int, 'sidste_fejl' => string],
 * hvor mangler er dem, der stadig venter efter denne omgang, og pause
 * betyder, at OIS bad os vente.
 */
function ejertjek_koer(PDO $pdo, int $max = EJERTJEK_AD_GANGEN): array
{
    $tjek = ejertjek_alle($pdo);
    $graense = time() - EJERTJEK_DAGE * 86400;
    $kø = [];

    foreach (admin_husstande($pdo) as $noegle => $hus) {
        $bfe = ejertjek_bfe($hus);

        if ($bfe === '') {
            continue;
        }

        $t = $tjek[$noegle] ?? null;
        $gammel = $t === null
            || $t['bfe'] !== $bfe
            || strtotime((string)$t['tjekket_at']) < $graense;

        if ($gammel) {
            $kø[$noegle] = ['adresse' => $hus['adresse'], 'bfe' => $bfe];
        }
    }

    // Vej for vej — så skal det gamle OIS kun søge hver vej frem én gang.
    uasort($kø, fn($a, $b) => strnatcasecmp($a['adresse'], $b['adresse']));

    $tjekket = 0;
    $fejlede = 0;
    $sidsteFejl = '';
    $pause = false;
    $gammelt = [];
    $gem = function (string $noegle, array $svar) use ($pdo, $kø, &$tjekket, &$fejlede, &$sidsteFejl): void {
        $h = $kø[$noegle];

        if ($svar['ok']) {
            ejertjek_gem_navne($pdo, $noegle, $h['adresse'], $h['bfe'], $svar['navne']);
        } else {
            ejertjek_gem_fejl($pdo, $noegle, $h['adresse'], $h['bfe'], $svar['fejl']);
            $fejlede++;
            $sidsteFejl = $svar['fejl'];
        }

        $tjekket++;
    };

    $spurgt = 0;

    foreach (array_slice($kø, 0, $max, true) as $noegle => $h) {
        if ($spurgt > 0) {
            // Pænt over for OIS — se EJERTJEK_PAUSE.
            usleep(EJERTJEK_PAUSE);
        }

        $spurgt++;
        $svar = ejertjek_hent_ois($h['bfe']);

        if (!empty($svar['for_hurtigt'])) {
            // OIS vil have en pause. Husstanden står stadig i køen og
            // tages i næste kald.
            $pause = true;
            $sidsteFejl = $svar['fejl'];
            break;
        }

        if (!empty($svar['skjult'])) {
            // Det nye OIS skjuler navnene på denne ejendom — den slås op i
            // det gamle. Skjuler det dem på mange, er det nok alle, og så
            // tages resten af omgangen i det gamle OIS.
            $gammelt[$noegle] = $h['adresse'];

            if (count($gammelt) >= EJERTJEK_AD_GANGEN_GAMMELT) {
                break;
            }

            continue;
        }

        $gem($noegle, $svar);
    }

    // Det gamle OIS, vej for vej.
    $pr_vej = [];

    foreach ($gammelt as $noegle => $adresse) {
        $vej = preg_match('/^(.*?)\s+\d/u', $adresse, $m) ? $m[1] : $adresse;
        $pr_vej[$vej][$noegle] = $adresse;
    }

    foreach ($pr_vej as $vej => $adresser) {
        foreach (ejertjek_hent_vej($vej, $adresser) as $noegle => $svar) {
            $gem($noegle, $svar);
        }
    }

    // sidste_fejl er OIS' svar eller curls fejltekst — aldrig et navn.
    return [
        'tjekket' => $tjekket,
        'fejl' => $fejlede,
        'mangler' => max(0, count($kø) - $tjekket),
        'pause' => $pause,
        'gammelt_ois' => count($gammelt),
        'sidste_fejl' => $sidsteFejl,
    ];
}
