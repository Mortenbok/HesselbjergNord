<?php
/**
 * Udsendelse af mail til beboerne.
 *
 * Mailen afleveres hos udbyderens SMTP-server, når smtp_host er udfyldt i
 * includes/config.local.php. Er den tom, bruges PHP's mail() i stedet — men
 * mange webhoteller har mail() slået fra, og så kommer intet frem.
 *
 * VIGTIGT: hver modtager får sin egen mail. Beboerne må aldrig kunne se
 * hinandens adresser, og en fælles To- eller Cc-linje ville netop vise dem.
 */

require_once __DIR__ . '/sms.php';   // deler config.local.php
require_once __DIR__ . '/smtp.php';

/** Indstillinger med fornuftige standarder. */
function mail_config(): array
{
    return sms_config() + [
        'mail_from' => 'bestyrelsen@hesselbjergnord.dk',
        'mail_from_name' => 'Grundejerforeningen Hesselbjerg Nord',
        'smtp_host' => '',
        'smtp_port' => 587,
        'smtp_user' => '',
        'smtp_pass' => '',
        'smtp_helo' => 'hesselbjergnord.dk',
    ];
}

/** Afsenderadresse og -navn. */
function mail_from(): array
{
    $c = mail_config();

    return [$c['mail_from'], $c['mail_from_name']];
}

/** Afleveres mailen gennem SMTP frem for PHP's mail()? */
function mail_uses_smtp(): bool
{
    $c = mail_config();

    return $c['smtp_host'] !== '' && $c['smtp_user'] !== '' && $c['smtp_pass'] !== '';
}

/**
 * Brevhovedet, som er ens for alle modtagere. Uden $boundary er det en
 * ren tekstmail; med er det tekst og HTML i ét (multipart/alternative).
 */
function mail_headers(?string $boundary = null): string
{
    [$from, $fromName] = mail_from();

    mb_internal_encoding('UTF-8');

    return implode("\r\n", [
        'From: ' . mb_encode_mimeheader($fromName, 'UTF-8', 'B', "\r\n") . ' <' . $from . '>',
        'Reply-To: ' . $from,
        'MIME-Version: 1.0',
        $boundary === null
            ? 'Content-Type: text/plain; charset=UTF-8'
            : 'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
        $boundary === null ? 'Content-Transfer-Encoding: 8bit' : 'Content-Transfer-Encoding: 7bit',
        'X-Mailer: hesselbjergnord.dk',
        'Auto-Submitted: auto-generated',
    ]);
}

/** Foreningens mærke, lagt ind i mails som cid:logo. */
const MAIL_LOGO = __DIR__ . '/mail-logo.jpg';

/**
 * Sender én mail til hver modtager.
 *
 * Returnerer ['ok' => antal sendte, 'failed' => [adresser], 'error' => string].
 * En afvist adresse må ikke stoppe resten af udsendelsen.
 *
 * Med $html sendes mailen både som tekst og som HTML; mailprogrammet viser
 * den pæne udgave, og teksten er der til dem, der ikke kan vise HTML.
 *
 * $billeder lægger billeder ind i selve mailen: ['logo' => '/sti/til.jpg']
 * vises i HTML'en med <img src="cid:logo">. De hentes ikke fra nettet, så
 * mailprogrammet viser dem med det samme i stedet for at blokere dem.
 */
function mail_send(array $recipients, string $subject, string $body, ?string $html = null, array $billeder = []): array
{
    $config = mail_config();

    if ($recipients === []) {
        return ['ok' => 0, 'failed' => [], 'error' => 'Ingen modtagere.'];
    }
    if (trim($subject) === '') {
        return ['ok' => 0, 'failed' => [], 'error' => 'Emnefeltet er tomt.'];
    }
    if (trim($body) === '') {
        return ['ok' => 0, 'failed' => [], 'error' => 'Beskeden er tom.'];
    }

    mb_internal_encoding('UTF-8');
    $encodedSubject = mb_encode_mimeheader($subject, 'UTF-8', 'B', "\r\n");
    $useSmtp = mail_uses_smtp();

    if ($html === null) {
        $headers = mail_headers();

        // Linjer i en mail må ikke være vilkårligt lange.
        $text = wordwrap(str_replace(["\r\n", "\r"], "\n", $body), 78, "\r\n");
    } else {
        // Begge dele base64-kodes: så er linjerne korte, og et punktum
        // først på en linje kan ikke afslutte brevet før tid.
        $graense = 'hbn-' . bin2hex(random_bytes(12));
        $headers = mail_headers($graense);
        $text = "--$graense\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode(str_replace(["\r\n", "\r"], "\n", $body)))
            . "--$graense\r\n"
            . mail_html_del($html, $billeder)
            . "--$graense--";
    }

    $ok = 0;
    $failed = [];
    $lastError = '';

    foreach ($recipients as $r) {
        $address = is_array($r) ? ($r['email'] ?? '') : (string)$r;

        if (!filter_var($address, FILTER_VALIDATE_EMAIL)) {
            $failed[] = $address;
            continue;
        }

        if ($useSmtp) {
            $result = smtp_deliver($config, $address, $encodedSubject, $text, $headers);
            if ($result['ok']) {
                $ok++;
            } else {
                $failed[] = $address;
                $lastError = $result['error'];
            }
        } elseif (@mail($address, $encodedSubject, $text, $headers, '-f' . $config['mail_from'])) {
            $ok++;
        } else {
            $failed[] = $address;
            $lastError = 'PHP mail() blev afvist af serveren.';
        }
    }

    return ['ok' => $ok, 'failed' => $failed, 'error' => $lastError];
}

/**
 * HTML-delen af en mail. Med billeder pakkes HTML'en og billederne sammen
 * (multipart/related), så <img src="cid:navn"> peger ind i selve mailen.
 * Et billede, der ikke kan læses, springes over — mailen sendes alligevel.
 */
function mail_html_del(string $html, array $billeder): string
{
    $htmlDel = "Content-Type: text/html; charset=UTF-8\r\n"
        . "Content-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode($html));

    $dele = [];

    foreach ($billeder as $cid => $sti) {
        $data = is_readable($sti) ? file_get_contents($sti) : false;
        $info = $data !== false ? getimagesizefromstring($data) : false;

        if ($info === false) {
            continue;
        }

        $navn = basename($sti);
        $dele[] = 'Content-Type: ' . $info['mime'] . '; name="' . $navn . "\"\r\n"
            . "Content-Transfer-Encoding: base64\r\n"
            . 'Content-ID: <' . $cid . ">\r\n"
            . 'Content-Disposition: inline; filename="' . $navn . "\"\r\n\r\n"
            . chunk_split(base64_encode($data));
    }

    if ($dele === []) {
        return $htmlDel;
    }

    $graense = 'hbn-rel-' . bin2hex(random_bytes(12));
    $ud = 'Content-Type: multipart/related; boundary="' . $graense . "\"\r\n\r\n"
        . "--$graense\r\n" . $htmlDel;

    foreach ($dele as $del) {
        $ud .= "--$graense\r\n" . $del;
    }

    return $ud . "--$graense--\r\n";
}

/**
 * Foreningens brev i HTML: top med mærket, hilsen, afsnit, en stor knap,
 * flere afsnit, underskrift og bund. Bruges af login-mailen og mæglermailen.
 *
 * $foer og $efter er afsnit, der allerede er HTML (brugerdata skal være
 * escaped af den, der kalder). Mærket er cid:logo — send mailen med
 * ['logo' => MAIL_LOGO] som $billeder.
 *
 * Mailprogrammer forstår kun gammeldags HTML: tabeller til layout og
 * style direkte på hvert element — ingen <style>, ingen billeder udefra.
 */
function mail_brev_html(string $titel, string $hilsen, array $foer, string $knap, string $link, array $efter): string
{
    $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    $p = 'margin:0 0 16px;font-size:16px;line-height:1.6;color:#2b3a42;';
    $afsnit = static fn(array $liste): string => implode('', array_map(
        static fn(string $a): string => '<p style="' . $p . '">' . $a . '</p>',
        $liste
    ));

    return '<!DOCTYPE html><html lang="da"><head><meta charset="UTF-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1.0">'
        . '<title>' . $e($titel) . '</title></head>'
        . '<body style="margin:0;padding:0;background:#eef3f5;">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#eef3f5;">'
        . '<tr><td align="center" style="padding:28px 12px;">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" '
        .   'style="max-width:560px;background:#ffffff;border-radius:14px;overflow:hidden;'
        .   'font-family:\'Segoe UI\',Helvetica,Arial,sans-serif;">'

        // Toppen: "Grundejerforeningen" i en ramme og navnet i midten — som
        // på forsiden — og mærket (faviconet) oppe i højre hjørne. Tre
        // kolonner, så navnet står i midten, selv om mærket står ude til
        // højre; mailprogrammer forstår ikke position eller float.
        // Mærket ligger i selve mailen (cid:logo).
        . '<tr><td style="background:#1f4e63;padding:0;">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>'
        . '<td width="64" style="width:64px;">&nbsp;</td>'
        . '<td align="center" style="padding:34px 0 30px;text-align:center;">'
        . '<span style="display:inline-block;padding:6px 18px;border:2px solid #ffffff;'
        .   'border-radius:30px;font-size:12px;letter-spacing:3px;text-transform:uppercase;color:#ffffff;">'
        .   'Grundejerforeningen</span>'
        . '<div style="font-size:30px;font-weight:700;letter-spacing:1px;color:#ffffff;margin-top:12px;">'
        .   'Hesselbjerg Nord</div>'
        . '</td>'
        . '<td width="64" align="right" valign="top" style="width:64px;padding:14px 14px 0 0;vertical-align:top;">'
        . '<img src="cid:logo" width="46" height="46" alt="" '
        .   'style="display:block;width:46px;height:46px;border:2px solid #ffffff;border-radius:12px;">'
        . '</td>'
        . '</tr></table>'
        . '</td></tr>'

        // Brevet
        . '<tr><td style="padding:32px 32px 8px;">'
        . '<p style="' . $p . 'font-size:18px;font-weight:600;">' . $e($hilsen) . '</p>'
        . $afsnit($foer)
        . '</td></tr>'

        // Knappen
        . '<tr><td align="center" style="padding:8px 32px 24px;">'
        . '<a href="' . $e($link) . '" style="display:inline-block;background:#2f7fb8;color:#ffffff;'
        .   'text-decoration:none;font-size:17px;font-weight:600;padding:14px 34px;border-radius:10px;">'
        .   $e($knap) . '</a>'
        . '<div style="font-size:12px;color:#7a8a92;margin-top:12px;line-height:1.5;">'
        .   'Virker knappen ikke, så kopiér dette link ind i din browser:<br>'
        .   '<a href="' . $e($link) . '" style="color:#2f7fb8;word-break:break-all;">' . $e($link) . '</a></div>'
        . '</td></tr>'

        . '<tr><td style="padding:0 32px 8px;">'
        . $afsnit($efter)
        . '<p style="' . $p . 'margin-bottom:28px;">Venlig hilsen<br><b>Bestyrelsen</b><br>'
        .   'Grundejerforeningen Hesselbjerg Nord</p>'
        . '</td></tr>'

        // Bunden
        . '<tr><td style="background:#f4f7f8;padding:16px 32px;font-size:12px;color:#7a8a92;line-height:1.5;">'
        . 'Mailen er sendt fra <a href="https://hesselbjergnord.dk" style="color:#2f7fb8;">hesselbjergnord.dk</a>. '
        . 'Spørgsmål? Skriv til <a href="mailto:bestyrelsen@hesselbjergnord.dk" style="color:#2f7fb8;">'
        . 'bestyrelsen@hesselbjergnord.dk</a>.'
        . '</td></tr>'

        . '</table></td></tr></table></body></html>';
}
