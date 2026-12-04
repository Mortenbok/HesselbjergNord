<?php
/**
 * Betingelser for kortbetaling af kontingent — ét sted, så den offentlige
 * side (handelsbetingelser.php) og medlemssiden (kontingent.php) altid
 * viser den samme tekst.
 *
 * Indløseren (Clearhaus) kræver, at siden viser: foreningens navn, CVR,
 * adresse, mail og telefon; prisen i DKK; hvornår og hvor tit der trækkes;
 * hvordan man afmelder/skifter kort; kvittering; tilbagebetaling; og de
 * kort, der tages imod. Ret teksten her — ikke i siderne.
 *
 * Kortmærkerne er tegnet som inline-SVG, så siden ikke henter noget udefra.
 */

require_once __DIR__ . '/forening.php';
require_once __DIR__ . '/kontingent.php';

/** Versionen af betingelserne. Hæv den, når teksten ændres væsentligt. */
const BETINGELSER_VERSION = '2026-12-04';

/** "1. marts" ud fra trækdatoen "03-01". */
function betingelser_traekdato_tekst(string $mmdd): string
{
    [$m, $d] = array_map('intval', explode('-', $mmdd));
    $maaneder = ['', 'januar', 'februar', 'marts', 'april', 'maj', 'juni', 'juli',
                 'august', 'september', 'oktober', 'november', 'december'];

    return $d . '. ' . ($maaneder[$m] ?? '');
}

/** De kort, der tages imod, som små mærker (inline-SVG). */
function betingelser_kortlogoer(): string
{
    $kort = [
        'Visa' => '<svg viewBox="0 0 60 38" width="60" height="38" role="img" aria-label="Visa">'
            . '<rect width="60" height="38" rx="5" fill="#fff"/>'
            . '<text x="30" y="25" text-anchor="middle" font-family="Arial, Helvetica, sans-serif" '
            . 'font-size="16" font-weight="700" font-style="italic" fill="#1a1f71">VISA</text></svg>',
        'Visa/Dankort' => '<svg viewBox="0 0 60 38" width="60" height="38" role="img" aria-label="Visa/Dankort">'
            . '<rect width="60" height="38" rx="5" fill="#fff"/>'
            . '<text x="30" y="15" text-anchor="middle" font-family="Arial, Helvetica, sans-serif" '
            . 'font-size="11" font-weight="700" font-style="italic" fill="#1a1f71">VISA</text>'
            . '<rect x="6" y="20" width="48" height="13" rx="6.5" fill="#d71921"/>'
            . '<text x="30" y="30" text-anchor="middle" font-family="Arial, Helvetica, sans-serif" '
            . 'font-size="9" font-weight="700" fill="#fff">Dankort</text></svg>',
        'Mastercard' => '<svg viewBox="0 0 60 38" width="60" height="38" role="img" aria-label="Mastercard">'
            . '<rect width="60" height="38" rx="5" fill="#fff"/>'
            . '<circle cx="24" cy="19" r="11" fill="#eb001b"/>'
            . '<circle cx="36" cy="19" r="11" fill="#f79e1b" fill-opacity="0.9"/>'
            . '</svg>',
    ];

    $ud = '<div class="kortlogoer" aria-label="Kort, vi tager imod">';

    foreach ($kort as $navn => $svg) {
        $ud .= '<span class="kortlogo" title="' . htmlspecialchars($navn, ENT_QUOTES, 'UTF-8') . '">' . $svg . '</span>';
    }

    return $ud . '</div>';
}

/** CSS til mærkerne og betingelserne. Lægges i sidens <style>. */
function betingelser_css(): string
{
    return '.kortlogoer { display: flex; flex-wrap: wrap; gap: 8px; margin: 10px 0 4px; }'
        . ' .kortlogo svg { display: block; border-radius: 5px; box-shadow: 0 1px 3px rgba(0,0,0,0.35); }'
        . ' .betingelser h3 { font-size: 1rem; margin: 18px 0 6px; }'
        . ' .betingelser ul { margin: 4px 0 0 20px; }'
        . ' .betingelser li { margin-bottom: 4px; }'
        . ' .betingelser dl { display: grid; grid-template-columns: max-content 1fr; gap: 4px 14px; margin-top: 6px; }'
        . ' .betingelser dt { color: rgba(255,255,255,0.65); }';
}

/**
 * Selve betingelserne som HTML. $beloeb i øre (0 = ikke fastsat endnu),
 * $traekdato som "MM-DD".
 */
function betingelser_html(int $beloeb, string $traekdato): string
{
    $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    $k = forening_kontakt();
    $pris = $beloeb > 0 ? kontingent_kr($beloeb) : 'det beløb, generalforsamlingen fastsætter';
    $dato = betingelser_traekdato_tekst($traekdato);
    $tel = $k['telefon'] !== '' ? $k['telefon'] : '';

    $h = '<div class="betingelser">';

    $h .= '<h3>Foreningen</h3><dl>'
        . '<dt>Navn</dt><dd>' . $e($k['navn']) . '</dd>'
        . ($k['cvr'] !== '' ? '<dt>CVR-nr.</dt><dd>' . $e($k['cvr']) . '</dd>' : '')
        . '<dt>Adresse</dt><dd>' . $e($k['adresse']) . '</dd>'
        . '<dt>Mail</dt><dd><a href="mailto:' . $e($k['mail']) . '">' . $e($k['mail']) . '</a></dd>'
        . ($tel !== '' ? '<dt>Telefon</dt><dd>' . $e($tel) . ' (kasserer)</dd>' : '')
        . '<dt>Betaling</dt><dd><a href="mailto:' . $e($k['betaling_mail']) . '">' . $e($k['betaling_mail']) . '</a></dd>'
        . '</dl>';

    $h .= '<h3>Hvad du betaler for</h3>'
        . '<p>Det årlige kontingent til ' . $e($k['navn']) . '. Kontingentet betales pr. ejendom '
        . '(vedtægternes § 2) og fastsættes af generalforsamlingen. Der sendes ingen varer; '
        . 'betalingen dækker medlemskabet for det pågældende år.</p>';

    $h .= '<h3>Pris</h3>'
        . '<p><b>' . $e($pris) . ' pr. år pr. husstand</b>, i danske kroner (DKK). Der lægges '
        . 'ingen gebyrer oven i. Ændrer generalforsamlingen kontingentet, står det nye beløb '
        . 'på kontingentsiden, før det trækkes.</p>';

    $h .= '<h3>Sådan trækkes der</h3><ul>'
        . '<li><b>Der trækkes 0 kr. ved tilmeldingen.</b> Din bank kan vise en kortvarig kontrol '
        . 'af kortet; den bliver ikke trukket.</li>'
        . '<li>Kontingentet trækkes automatisk <b>én gang om året, den ' . $e($dato) . '</b>. '
        . 'Første træk er på den første trækdato efter tilmeldingen.</li>'
        . '<li>Trækdatoen er også betalingsfristen.</li>'
        . '<li>Ét kort dækker hele husstanden, og samme husstand trækkes aldrig to gange for samme år.</li>'
        . '<li>Bliver et træk afvist, prøver vi op til ' . KONTINGENT_FORSOEG . ' gange med '
        . KONTINGENT_PAUSE_DAGE . ' dages mellemrum og skriver derefter til dig.</li>'
        . '</ul>';

    $h .= '<h3>Kort og sikkerhed</h3>'
        . '<p>Vi tager imod Visa, Visa/Dankort og Mastercard. Kortet skrives og gemmes hos '
        . 'QuickPay, der er godkendt efter kortbranchens sikkerhedsstandard (PCI DSS). '
        . 'Foreningen ser aldrig kortnummeret — kun korttype og de sidste fire cifre.</p>';

    $h .= '<h3>Kvittering</h3>'
        . '<p>Du får en kvittering på mail, hver gang kontingentet er trukket. Dine betalinger '
        . 'står også på kontingentsiden, når du er logget ind.</p>';

    $h .= '<h3>Skift eller afmeld kort</h3>'
        . '<p>Du kan til enhver tid skifte eller afmelde kortet på kontingentsiden, når du er '
        . 'logget ind. En afmelding stopper alle fremtidige træk med det samme. Kontingentet '
        . 'skal stadig betales efter vedtægterne — så på anden vis, fx via bank. Sælger du '
        . 'huset, så afmeld kortet og giv bestyrelsen besked om køberen.</p>';

    $h .= '<h3>Fortrydelse og tilbagebetaling</h3>'
        . '<p>Kontingentet er et medlemsbidrag efter foreningens vedtægter og ikke et køb af '
        . 'varer eller tjenesteydelser på nettet. Der er derfor ikke fortrydelsesret efter '
        . 'forbrugeraftaleloven. Er der trukket et forkert beløb, eller er der trukket to '
        . 'gange, betaler foreningen det for meget trukne tilbage til samme kort. Skriv til '
        . '<a href="mailto:' . $e($k['betaling_mail']) . '">' . $e($k['betaling_mail']) . '</a>.</p>';

    $h .= '<h3>Spørgsmål og klager</h3>'
        . '<p>Skriv til kassereren på <a href="mailto:' . $e($k['betaling_mail']) . '">'
        . $e($k['betaling_mail']) . '</a>' . ($tel !== '' ? ' eller ring på ' . $e($tel) : '')
        . '. Vi svarer normalt inden for en uge.</p>';

    $h .= '<h3>Personoplysninger</h3>'
        . '<p>Til kortaftalen gemmer foreningen navn, mail, adresse, korttype og de sidste '
        . 'fire cifre samt dato og beløb for hvert træk. Oplysningerne bruges kun til at '
        . 'opkræve kontingent og sende kvitteringer.</p>';

    return $h . '<p class="smaat" style="margin-top:14px;">Betingelserne gælder fra '
        . $e(kontingent_dato(BETINGELSER_VERSION)) . '.</p></div>';
}
