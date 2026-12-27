# Grove WordPress — šablona Grove Cloudu

Spravovaný WordPress: PHP 8.4, databáze MariaDB a bezpečnostní opravy řešíme za tebe.

## Co se stane po nasazení

- Grove Cloud připraví databázi MariaDB a trvalý disk pro `wp-content` (média, pluginy, šablony).
- V časové ose appky najdeš odkaz na dokončení instalace. Instalaci otevře jen tenhle odkaz.
- Databázi zálohujeme každých 6 hodin, `wp-content` jednou denně. Zálohy kopírujeme na druhý server.

## Co hlídáme my

- **Opravy PHP a WordPressu:** když vyjde nová image (oprava PHP, WordPressu nebo systému), web přestavíme sami. Nejdřív jeden web na zkoušku, pak ostatní. Když nová verze neprojde kontrolou, běží dál ta stará.
- **PHP štít:** při kritické díře v PHP, na kterou ještě není oprava, umíme na všech webech dočasně vypnout nahrávání souborů (média, přílohy formulářů), aby se útok k PHP vůbec nedostal.
- **Výchozí zabezpečení:** vypnuté XML-RPC, nejvýš 10 pokusů o přihlášení z jedné adresy za 15 minut, žádné PHP v nahraných souborech, skrytá verze, editor souborů v administraci vypnutý, pluginy a šablony se aktualizují samy.
- **Štít na pluginy:** útok na díru v pluginu (cizí SQL, skript, nahrání PHP, čtení `wp-config.php`, založení správce) zastavíme dřív, než se plugin spustí. Proměnná `GROVECLOUD_DEFENDER_WAF`: `block`, `watch` (jen zapisuje), `off`. Zásahy vidíš v Defenderu.
- **Díry v pluginech:** každou hodinu porovnáme pluginy a šablony s databází známých děr. Když díru najdeme, web si hned stáhne aktualizace. Pokud nepomůžou, napíšeme ti.
- **E-maily:** obnova hesla a zprávy z formulářů chodí rovnou, bez pluginu. Odesílatel je adresa Vibe Checku se jménem tvého webu, odpověď přijde tobě.

## Přenos stávajícího webu

V administraci otevři **Nástroje → Přenést web**, stáhni plugin, nahraj ho na starý web a vlož sem kód, který vydá. Přenesou se soubory, databáze i účty, starý web běží dál. Stav před přenosem jde 14 dní vrátit. Na stejné stránce web přepneš na vlastní doménu.

Nepřenášíme multisite, soubory mimo `wp-content` a vlastní pravidla v `.htaccess`.

## Vlastní SMTP

Do proměnných appky dej `SMTP_HOST`, `SMTP_PORT` (587 nebo 465), `SMTP_USER`, `SMTP_PASS` a `SMTP_FROM` a nasaď. Když máš SMTP plugin, necháme odesílání na něm.

## Co je tvoje

Obsah, pluginy a vzhled. Když plugin web rozbije, vrátíme zálohu a řekneme, který to byl.

## Omezení

- E-maily přes nás: nejvýš 50 příjemců za hodinu, 200 za den, 5 na jednu zprávu a přílohy do 3,5 MB. Na newslettery a větší e-shop nastav vlastní SMTP.
- Štít posuzuje nepřihlášené návštěvníky a zákazníky. Kdo smí psát příspěvky, může vkládat i kód.
- Spouštění systémových příkazů z PHP je vypnuté (`disable_functions`). Pluginy, které ho potřebují, nepoběží.
