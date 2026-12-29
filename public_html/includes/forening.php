<?php
/**
 * Foreningens identitet — ét sted. Bruges i betingelserne for kortbetaling
 * (handelsbetingelser.php og kontingent.php), som indløseren (Clearhaus)
 * kræver viser navn, CVR, adresse, mail og telefon.
 *
 * Adresse og telefon hentes fra formanden og kassereren i
 * includes/bestyrelse.php, så de følger med, når bestyrelsen skifter.
 *
 * CVR-nummeret er offentligt og må gerne stå i git. Tom streng = vises ikke
 * (og tools/quickpay/proev-quickpay.php advarer om det).
 */

require_once __DIR__ . '/bestyrelse.php';
require_once __DIR__ . '/adresser.php';

const FORENING_NAVN = 'Grundejerforeningen Hesselbjerg Nord';
const FORENING_CVR = '36323337';
const FORENING_MAIL = 'bestyrelsen@hesselbjergnord.dk';
const FORENING_WEB = 'hesselbjergnord.dk';

/** Bestyrelsesmedlemmet med posten $post (fx 'Formand'), eller null. */
function forening_post(string $post): ?array
{
    foreach (BOARD_MEMBERS as $m) {
        if (strcasecmp($m['role'], $post) === 0) {
            return $m;
        }
    }

    return null;
}

/**
 * Foreningens kontaktoplysninger:
 * ['navn', 'cvr', 'adresse', 'mail', 'telefon', 'betaling_mail'].
 * Adressen er formandens; telefon og mail om betaling er kassererens.
 */
function forening_kontakt(): array
{
    $formand = forening_post('Formand');
    $kasserer = forening_post('Kasserer') ?? $formand;
    $vej = trim(str_replace('<br>', ', ', (string)($formand['address'] ?? '')));

    return [
        'navn' => FORENING_NAVN,
        'cvr' => FORENING_CVR,
        'adresse' => $vej !== '' ? $vej . ', ' . HBN_POSTNR . ' ' . HBN_BY : HBN_POSTNR . ' ' . HBN_BY,
        'mail' => FORENING_MAIL,
        'telefon' => board_format_phone((string)($kasserer['phone'] ?? '')),
        'betaling_mail' => (string)($kasserer['mail'] ?? FORENING_MAIL),
    ];
}
