<?php
/**
 * Skabelon til includes/config.local.php.
 *
 * SÅDAN: kopiér filen til config.local.php, udfyld værdierne, og læg KUN
 * config.local.php på serveren. Den må aldrig i git — den indeholder
 * adgangskoder.
 */

return [
    // SureSMS: en API-nøgle fra https://app.suresms.com/UserApi/Index.
    'suresms_apikey' => '',

    // Afsendernavnet, modtageren ser. "Hesselbjerg" er godkendt som
    // Sender-ID hos SureSMS. Et navn, der IKKE er godkendt, bliver
    // taget imod og smidt væk bagefter med "Unauthorized SenderID",
    // og det ses kun i udbakken. Tom streng = kontoens eget nummer.
    'sms_sender' => 'Hesselbjerg',
    'sms_sender' => 'Hesselbjerg',

    // Kun nødvendig på en maskine bag en TLS-inspicerende proxy,
    // hvor PHP ikke kender proxyens rodcertifikat. Lad den stå tom
    // på serveren.
    'sms_ca_bundle' => '',

    'mail_from' => 'bestyrelsen@hesselbjergnord.dk',
    'mail_from_name' => 'Grundejerforeningen Hesselbjerg Nord',

    // SMTP hos udbyderen. Tom smtp_host = brug PHP's mail() i stedet.
    'smtp_host' => 'websmtp.simply.com',
    'smtp_port' => 587,
    'smtp_user' => 'bestyrelsen@hesselbjergnord.dk',
    'smtp_pass' => '',
    'smtp_helo' => 'hesselbjergnord.dk',

    // Databasen hos Simply.com. Bruges af includes/db.php — uden db_pass
    // kan siden ikke starte.
    'db_host' => 'mysql37.unoeuro.com',
    'db_port' => 3306,
    'db_name' => 'hesselbjergnord_dk_db',
    'db_user' => 'hesselbjergnord_dk',
    'db_pass' => '',

    // Kontingent med kort via QuickPay (kontingent.php). Tomme = slået fra.
    // QuickPay Manager → Indstillinger → Integration:
    //   quickpay_api_key      API-nøglen til en API-bruger med adgang til
    //                         abonnementer og betalinger
    //   quickpay_private_key  kontoens private nøgle (tjekker callbacks) — IKKE
    //                         den samme som API-nøglen
    // Prøv dem af med: php tools/quickpay/proev-quickpay.php
    'quickpay_api_key' => '',
    'quickpay_private_key' => '',

    // Hemmelighed, som GitHub Actions sender til kontingent-traek.php.
    // Samme værdi skal stå i GitHub-secret KONTINGENT_TOKEN. Lav en lang
    // tilfældig streng, fx: php -r "echo bin2hex(random_bytes(24));"
    'kontingent_cron_token' => '',
];
