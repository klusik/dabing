# Dabing 0.5.0 – import scénářů a správa knih

## Původní stav a potvrzené příčiny

- Výchozí revize 0.4.4 byla `2fa534c86e80c5d2295bc3ee5a81ac858c566c41`.
  Akce pro import vyžadovala přihlášení a platný CSRF token. Kontrola role
  správce chyběla. Databáze proto mohla uložit knihu a přesměrovat dabéra
  na projekt, ke kterému potřeboval hlasové přiřazení.
- PHP dekodér převáděl všechny chyby JSON na stejnou hlášku. Formulář
  po chybě přesměroval na seznam knih a zahodil vložený scénář. Validace
  slučovala některé chybějící hodnoty, neplatné typy a řídicí znaky.
- Počáteční UTF-8 BOM dříve doputoval přímo do `json_decode()`. Nápověda
  vynechávala část délkových pravidel a používala jeden údaj pro dva různé
  režimy importu.
- Původní referenční soubor prošel už validátorem 0.4.4. Hláška z produkčního
  incidentu se při zkoušce těchto původních bajtů neprojevila. Tehdejší HTTP
  požadavek ani nastavení produkce nebyly k dispozici pro napodobení.

## Chování od 0.5.0

- Seznam knih používá kompaktní řádky. Počty a akce jsou u knihy i na úzké
  obrazovce. Import s nápovědou je sbalený a při opravitelné chybě se otevře.
- Kontrola role správce předchází zpracování vstupu. Uložení pod transakčním
  zámkem znovu ověří aktivní účet správce. Dabéři získávají přístup přes
  konkrétní hlasové přiřazení. `owner_user_id` slouží jako metadata původu.
- `project_id` identifikuje každou knihu samostatně. Dva importy téhož
  dokumentu mají vlastní kapitoly, repliky, přiřazení a nahrávky. Interní
  úložiště používá klíče nahrávek. ZIP a názvy pokusů jsou odvozené
  z názvu knihy a pořadí.
- Import přijímá JSON V1 s automatickým číslováním a JSON V2 se souvislými
  celými čísly od jedničky. Podporuje UTF-8, LF, CRLF a BOM na začátku
  dokumentu. Zachovává text replik včetně mezer, odstavců a U+FEFF uvnitř
  hodnoty. Zobrazovací názvy zachovávají dosavadní ořez okrajových mezer.
- Chyba syntaxe uvádí první rozpoznané místo v dokumentu. Chyba schématu
  uvádí kapitolu, repliku, pole a očekávanou hodnotu či limit. Vložený text
  do 1 MiB se při opravitelné chybě zobrazí znovu přímo v odpovědi. Vybraný
  soubor má přednost. Po chybě uploadu se soubor vybírá znovu.
- Chyby velikosti vracejí HTTP 413. Hlášky rozlišují `post_max_size`,
  `upload_max_filesize`, omezení formuláře a strop aplikace 20 000 000 bajtů.
  Limit souboru a limit vloženého textu vycházejí z konfigurace PHP a
  rezervy 1 MiB pro formulář. Nula zobrazená v rozhraní znamená vypnutou
  cestu. Formulář čekající na nový CSRF token vrací HTTP 403.
- PHP a PDO používají parametrizované dotazy. Zápis replik probíhá v dávkách
  až po 200 řádcích a zohledňuje `max_allowed_packet` připojení. Jedna
  transakce zahrnuje projekt, kapitoly i repliky. Po commitu přesměrování 303
  otevře první stránku knihy. Když otevření selže, hláška uvede, že kniha
  už je uložená. Provozní záznamy obsahují fázi, kód požadavku, ID chyby
  a podle situace počty a SQLSTATE. Obsah scénáře patří výhradně do knihy.

## Smazání knihy a databázová migrace

Správce potvrdí smazání v řádku knihy. Akce nastaví `dabing_projects.deleted_at`
a zopakování akce zachová původní čas smazání. Kniha zmizí ze seznamů
a přestane být dostupná z uložených odkazů, pozvánek, přehrávání a exportů.
Řádek knihy, repliky, nahrávky, jejich soubory, přiřazení a historie zůstanou
uložené. Trvalé smazání je vyhrazené pro budoucí rozšíření správy.

Migrace `0004_soft_delete_projects.php` přidá nullable sloupec `deleted_at`.
Dosavadní knihy dostanou výchozí `NULL`. Čistá instalace má sloupec už ve
schématu a spuštění migrace na tomto schématu je opakovatelné. Při ruční
aktualizaci musí být migrace zapsaná před prvním spuštěním nové verze.

### Knihy s vlastníkem bez role správce

Správce databáze může vyhledat kandidáty níže uvedeným dotazem. Výsledek
zachycuje aktuální roli vlastníka. Ta se mohla od založení knihy změnit.
Prázdná hodnota `owner_user_id` vyžaduje samostatné posouzení původu.

```sql
SELECT p.id AS project_id, p.owner_user_id, p.created_at,
       COUNT(DISTINCT c.id) AS chapter_count, COUNT(l.id) AS line_count
FROM dabing_projects p
JOIN dabing_users u ON u.id = p.owner_user_id
LEFT JOIN dabing_project_chapters c ON c.project_id = p.id
LEFT JOIN dabing_script_lines l ON l.chapter_id = c.id
WHERE u.is_admin = 0
GROUP BY p.id, p.owner_user_id, p.created_at
ORDER BY p.id;
```

## Ověření

- Neveřejná MariaDB 10.11.20 a PHP 8.3.30. Původní soubor o 52 711 bajtech
  prošel jako upload s původním názvem s mezerami a diakritikou i jako
  vložený JSON. Oba požadavky vrátily 303 a následné otevření vrátilo 200.
  Třetí samostatný projekt posloužil k měření databázové transakce.
  Každý obsahoval jednu kapitolu, 193 replik a osm postav. Porovnání ověřilo
  všechny texty, postavy, pořadí, oba názvy a různá interní ID. Ověřil se
  přechod mezi replikami 80 a 81 i filtrování podle postavy. Referenční
  literární obsah vstupoval výhradně do této místní zkoušky.
- Při místním měření v PHP CLI měl čas validace medián 0,46 ms z 25
  průchodů a dodatečnou špičku přibližně 234 KiB. Samostatná transakce
  trvala 2,94 ms. Upload trval 22,47 ms, vložení 19,02 ms. PHP při obou
  požadavcích použilo přibližně 2,6 MiB. Jde o orientační lokální hodnoty.
- Syntetický 20 000 000bajtový dokument s 200 kapitolami a 9 999 replikami
  prošel i při `max_allowed_packet` 256 KiB. Porovnání obsahu v databázi
  prošlo včetně replik o 10 000 čtyřbajtových znacích. PHP použilo pro
  požadavek maximálně přibližně 72 MiB. Obsluha požadavku v PHP trvala
  přibližně 0,34 s, celý místní přenos přibližně 3 s. Jeden bajt nad stropem
  vrátil 413.
- Další HTTP zkoušky ověřily překročení limitu POST, `upload_max_filesize`
  a limitu formuláře samostatně. Při 0 v obou direktivách platil aplikační
  strop. Rezerva 1 MiB snížila oba režimy na nulu při POST limitu 1 MiB.
  S `file_uploads=0` zůstal dostupný vložený JSON. Při zapnutém výpisu
  chyb PHP odeslalo varování ještě před aplikací. Po vypnutí výpisu host
  umožnil zobrazit aplikační HTTP 413.
- Částečný multipart upload vrátil HTTP 422 s popisem chyby přenosu.
  Vynucené chyby při zápisu knihy, kapitoly a repliky skončily rollbackem.
  Při simulovaném výpadku databáze po přesměrování se vykreslila jediná
  stránka s potvrzením uložení a referenčním kódem. Po obnovení databáze
  šla tatáž kniha otevřít.
- BASIC zkouší nativní validátor, skutečné HTTP požadavky, rollback,
  oprávnění, stejnojmenné knihy, smazání značkou a opakovatelnost migrací.
  Zkoušky ověřují oprávnění k MP3, výběr pokusů, obsah ZIP, prioritu
  zvukových profilů a uchování dat po smazání značkou. GitHub Actions
  spouští obě větve matice na MariaDB 10.11 s PHP 8.1 a 8.3.
- Interní prohlížeč ověřil kompaktní seznam, nápovědu a potvrzení smazání
  na šířce 1280 a 390 px. Kopírování předalo pokyny a ukázkový scénář.
  Chyba chybějící čárky označila řádek 3, sloupec 3 a zachovala text.
  Přihlášený dabér viděl jen přiřazenou knihu. Ukázka načtená z odkazu
  byla totožná se zobrazeným příkladem. Interní prohlížeč neposkytl potvrzení
  fyzického uložení souboru po kliknutí.

## Webová nápověda a pokyny pro AI

Tlačítko **Zkopírovat formát a pokyny** zkopíruje plné zadání v částech
ÚKOL, STRUKTURA JSON, ČÍSLOVÁNÍ, LITERÁRNÍ OBSAH, LIMITY, KÓDOVÁNÍ A SYNTAXE
a VÝSTUP. Pokyny požadují kompletní JSON V2, původní znění, jeden hlas
v každé replice, souvislé číslování napříč kapitolami, správné escapování
a výstup v UTF-8. Obsahují aktuální limity pro oba způsoby vstupu. Příklad
je uveden na webu, ke stažení a v README. Pokyny k MP3 a pokusům jsou na webu
uvedené zvlášť. [Úplné znění kopírovaných pokynů](../app/views/projects.php)

## Změněné soubory

- Import a HTTP `app/Bootstrap.php`, `app/FormError.php`, `app/Http.php`,
  `app/ImportPersistenceException.php`, `app/controllers/StudioController.php`,
  `app/services/JsonSyntaxDiagnostic.php`, `app/services/ScriptImport.php`,
  `app/services/StudioService.php`, `app/models/StudioModel.php`.
- Dostupnost smazaných knih `app/models/AudioProfileModel.php`,
  `app/models/EmailInviteModel.php`, `app/models/UserAdminModel.php`,
  `database/studio.sql`, `database/migrations/0004_soft_delete_projects.php`.
- Přehled knih a pokyny `app/views/projects.php`, `public/assets/site.css`,
  `public/assets/site.js`, `public/assets/example.json`.
- Ověření a verze `scripts/audit.php`, `scripts/audit-script-import.php`,
  `scripts/audit-import-http.php`, `.github/workflows/basic.yml`, `README.md`,
  `docs/import-json-0.5.0.md`, `version.json`.

Produkční nastavení PHP, webového serveru a databáze určuje skutečné limity
na konkrétním hostingu. Zkouška probíhala v dočasných lokálních instalacích
a s přenositelnými syntetickými scénáři v CI.

Přímé vyvolání ztráty dočasného úložiště, chyby jeho zápisu a zastavení
uploadu PHP rozšířením zůstává k ověření v řízeném PHP prostředí.
