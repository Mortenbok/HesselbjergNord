# Kortbetaling gennem QuickPay

Kontingentet kan betales med kort på `kontingent.php`. Kortet gemmes hos
[QuickPay](https://manage.quickpay.net) som et abonnement, og pengene går
gennem indløseren Clearhaus. Koden ligger i `public_html/includes/quickpay.php`
og `public_html/includes/kontingent.php`.

Uden nøgler er kortbetaling slået fra, og siden siger "Kortbetaling åbner snart".

## Sådan sættes det op

1. I QuickPay Manager → **Settings → Integration**:
   - Lav en **ny API-bruger** (API users) og giv den adgang til abonnementer
     (create, link, recurring, cancel, get) og betalinger (get). Kopiér dens
     API-nøgle. Brug IKKE den indbyggede bruger **"Payment Window"** — den er
     begrænset og kan hverken trække eller lukke abonnementer.
   - Kopiér kontoens **Private key**. Det er IKKE det samme som API-nøglen —
     den bruges kun til at tjekke, at callbacks kommer fra QuickPay.
   - Lad testtransaktioner være slået **til**, indtil prøven er færdig.

2. Skriv nøglerne i `public_html/includes/config.local.php`:

   ```php
   'quickpay_api_key' => 'API-BRUGERENS NØGLE',
   'quickpay_private_key' => 'KONTOENS PRIVATE NØGLE',
   'kontingent_cron_token' => 'LANG TILFÆLDIG STRENG',
   ```

   `kontingent_cron_token` skal også stå som GitHub-secret
   `KONTINGENT_TOKEN`. Mangler det, laver værktøjet herunder et, du kan
   kopiere.

3. Filen ligger hverken i git eller i FTP-overførslen — den skal lægges på
   serveren i hånden med FileZilla. Den lokale kopi peger på den rigtige
   database, så **værktøjet her rører ikke databasen**.

4. Prøv opsætningen af:

   ```
   php tools/quickpay/proev-quickpay.php                    alle trin
   php tools/quickpay/proev-quickpay.php --uden-abonnement  uden trin 4
   ```

## Hvad værktøjet gør

| # | Hvad | Kald |
|---|------|------|
| 1 | Tjekker de tre nøgler (skriver kun længden) og laver et token, hvis det mangler | — |
| 2 | Tjekker foreningens oplysninger til betingelserne (CVR, telefon) | — |
| 3 | Prøver API-nøglen | `GET /subscriptions` (ikke `/ping`: en begrænset API-bruger får 401 dér) |
| 4 | Opretter et engangsabonnement, laver et betalingslink, slår det op og lukker det | `POST /subscriptions`, `PUT /subscriptions/{id}/link`, `GET /subscriptions/{id}`, `POST /subscriptions/{id}/cancel` |
| 5 | Selvtest af `qp_callback_ok()` med den private nøgle | — |

I trin 4 indtastes intet kort, så der trækkes intet. Abonnementet står
bagefter som annulleret i QuickPay Manager med ordrenummer `hbnT…` —
QuickPay sletter aldrig noget, men det gør ingen skade.

Det halvårlige træk (`/recurring`) kan ikke prøves herfra, for det kræver et
godkendt kort. Det prøves med et testkort på siden — se
"QuickPay — fra test til drift" i `README.md`.

## Certifikatfejl på Windows

PHP på Windows har ikke altid en certifikatliste. Hent `cacert.pem` fra
<https://curl.se/docs/caextract.html> og kør:

```
php -d curl.cainfo=C:\sti\til\cacert.pem tools/quickpay/proev-quickpay.php
```

## Testkort

QuickPay har ingen særskilt sandkasse. Testkort virker på den rigtige konto
og blander sig ikke med rigtige betalinger, så længe testtransaktioner ikke
er slået fra (Settings → Integration). Udløb og CVC må være hvad som helst,
bare de ser gyldige ud. Kilde: <https://learn.quickpay.net/tech-talk/appendixes/test>.

| Kort | Nummer | Resultat |
|---|---|---|
| Visa | `1000 0000 0000 0008` | Godkendt |
| Visa | `1000 0000 0000 0016` | Afvist ved tilmelding |
| Visa | `1000 0000 0000 0024` | Kortet er udløbet |
| Visa | `1000 0000 0000 0032` | Godkendt — capture afvises |
| Visa | `1000 0000 0000 0065` | Godkendt ved tilmelding — det halvårlige træk afvises |
| Visa | `1000 0000 0000 0073` | Kræver 3-D Secure |
| Mastercard | `1000 0100 0000 0007` | Godkendt |
| Mastercard | `1000 0100 0000 0064` | Godkendt ved tilmelding — det halvårlige træk afvises |
| Dankort | `1000 0200 0000 0006` | Godkendt |
| Visa/Dankort | `1000 0600 0000 0002` | Godkendt |

De andre kort følger samme mønster: de sidste cifre giver samme udfald
(…0008/…0007 godkendt, …0065/…0064 træk afvist osv.).

## Mere hjælp

- Teknisk dokumentation: <https://learn.quickpay.net/tech-talk/>
- Postman-samling til at prøve kaldene i hånden: se
  <https://quickpay.net/integrations/quickpay-api/>
- Support: support@quickpay.net, tlf. 77 34 86 42 (hverdage i dagtimerne)

En aftale eller betaling med et testkort får `test = 1` i databasen og et
lilla "test"-mærke på `kontingent.php`.

## Headere hos Simply

Callbacken læser `QuickPay-Checksum-Sha256`, og kontingentkørslen læser
`X-Kontingent-Token`. Begge hentes med `qp_header()`, der prøver
`$_SERVER['HTTP_…']`, `$_SERVER['REDIRECT_HTTP_…']` og `getallheaders()` —
så de virker, uanset om PHP kører som modul eller CGI/FastCGI.
