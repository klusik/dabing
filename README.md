# Dabing

Dabing je webové studio pro společné nahrávání audioknih. Autor nahraje scénář
ve formátu JSON a pozve spolupracovníky. Každý pokus se uloží zvlášť. Autor volí
záběry pro souvislý poslech a členové si mohou jednotlivé soubory stáhnout.

## Instalace

Potřebujete PHP 8.1 nebo novější s rozšířeními PDO MySQL, mbstring a fileinfo,
prázdnou databázi MariaDB nebo MySQL, Apache 2.4 s `mod_rewrite` a povolené
zpracování `.htaccess`. Pro mikrofon otevřete web přes HTTPS nebo na
`localhost`. Aplikace zachytí zvuk v prohlížeči pomocí MediaRecorder.

1. Zkopírujte zdrojové soubory včetně `.htaccess` do webového adresáře a
   zpřístupněte aplikaci pro zápis do `storage`. Nekopírujte Git metadata ani
   dřívější provozní soubory.
2. Ověřte, že adresy pod `storage/` a `database/` vracejí 403 nebo 404.
3. Otevřete veřejnou adresu Dabingu. Průvodce požádá o server, název
   databáze, databázový účet a heslo, port (výchozí `3306`) a počáteční účet
   s uživatelským jménem, e-mailem a heslem. Zadejte účet databáze, který smí
   vytvářet tabulky.
4. Po dokončení se přihlaste vytvořeným účtem. Přístup do databáze je uložený
   v chráněném `storage/config.php`. Pro zálohu uchovávejte databázi a neveřejný
   adresář `storage`, zejména `storage/recordings/`.

Na běžném PHP/Apache hostingu použijte údaje databáze a účet z administrace
hostingu. Databázový účet musí při instalaci umět vytvářet tabulky. Nahrajte
obsah ověřeného balíčku do kořene webu nebo jeho veřejného podadresáře.
Zachovejte `.htaccess`, povolte `mod_rewrite` a ověřte, že přepis interně směruje požadavky
na `index.php`, ale nemění veřejnou cestu aplikace. Otevřete veřejnou adresu,
kam jste soubory umístili. Starší instalace může mít v `storage/config.php`
nastavení `base_url`. Nová instalace používá relativní odkazy a veřejnou adresu
pro běžnou navigaci nevyžaduje.

Import scénáře má strop 20 MB (20 000 000 bajtů). Při nahrávání souboru
aplikace zohlední také `upload_max_filesize` a `post_max_size` s rezervou
pro formulář. U výběru souboru se zobrazí výsledný limit pro daný web.
V nastavení PHP hostingu použijte `display_errors=Off`. PHP zpracuje
překročení velikosti POST před spuštěním aplikace. Pokud v této fázi
vypíše varování do odpovědi, aplikace už nemusí správně odeslat HTTP 413.

### Aktualizace z verze 0.1.1

Před aktualizací zálohujte databázi a úložiště a přihlaste se do verze 0.1.1
dosavadním správcovským účtem. Otevřete **Aktualizace** a nainstalujte vydání
0.2.0. Updater aplikuje čekající migraci před výměnou aplikačních souborů.
Pokud běžný databázový účet nemůže měnit schéma, zadejte účet s oprávněním DDL
do pole **Databázová oprávnění**.

Migrace nastaví stávající účty jako aktivní a jejich verzi relace na 0.
Starší relace s platným otiskem hesla se proto zachovají. Každá následná
deaktivace účtu nebo správcovský reset hesla zvýší verzi relace a zneplatní
všechny starší relace, i pokud je účet znovu aktivován před jejich použitím.

### Zvukové profily

Migrace `0003_audio_profiles.php` přidává globální pojmenované profily a
projektová přiřazení. Profily obsahují seřazený řetězec EQ, kompresoru,
normalizace a dozvuku; nové profily mají všechny moduly vypnuté. Přiřazení
může platit pro konkrétní nahrávku (take), repliku nebo kombinaci přesné
postavy a hlasu. Neexistující přiřazení dědí nastavení; explicitní volba
„Bez efektů“ dědění zastaví. Priorita je pokus, replika a potom pravidlo
postavy a hlasu. Přiřazení repliky platí i pro budoucí pokusy. Globální editor
otevřete ikonou noty v navigaci správce. V něm lze přehrát vzorovou nahrávku
z projektu nebo místní zvukový soubor. V knize otevře „Vyzkoušet“ u pokusu
stejný editor v okně nad knihou. Křížek nebo Escape zavře náhled a vrátí vás
na stejné místo v knize.

Každý vybraný efekt má vlastní graf a ovládací prvky. Graf při přehrávání
ukazuje naměřený signál před a po daném kroku: u EQ spektrum, u ostatních
efektů úroveň v čase. Číselné hodnoty lze zadávat s čárkou i tečkou; změny se
uplatní při dalším spuštění „Poslech efektů“. Zastavení je dostupné také během
výpočtu; příští spuštění použije aktuální řetězec od začátku. Při úpravách
zůstává vidět poslední úspěšně naměřená křivka; u zpracovaného poslechu
popisek upozorní na změny. Běžné Play v editoru připraví náhled podle aktuálních
efektů. Tlačítko „Originál“ přehraje zdroj bez efektů. Běžný poslech knihy
používá výsledný profil daného pokusu.
EQ zvýrazní zvolené pásmo a zobrazí jeho střed i přibližné hranice. U frekvencí
od 1 kHz editor používá kHz, pod touto hranicí Hz; uložená frekvence zůstává
v Hz. Tlačítko tužky u existujícího profilu vybere jeho název k přejmenování.

Zvukové profily jsou globální pojmenované definice, které spravuje
administrátor a lze je znovu použít v různých knihách. Přiřazení jsou vždy
samostatná pro jednu knihu: pravidlo přesné postavy a autora nahrávky tvoří
výchozí hodnotu, replika ji přepíše a jednotlivý pokus má nejvyšší prioritu.
Chybějící přiřazení dědí; „Bez efektů“ je výslovná volba, která dědění zastaví.
Uložené pravidlo postavy a dabéra se po obnovení načte znovu. Jednotlivé
přiřazení platí i pro budoucí pokusy dané repliky. Nastavení projektu uvidí
pouze uživatelé s přístupem do něj.

Stahování jednoho pokusu zachová originální název a bajty; upravená kopie má
příponu `_effects.mp3`. Párový ZIP obsahuje originál i upravenou kopii.
Export celé knihy nabízí původní ZIP a samostatný balíček s kopiemi pro
nahrávky, které mají aktivní profil. V prohlížeči se společně zpracovává
nejvýše 256 MiB. Zdroj může mít nejvýše 20 MiB a 181 sekund, výstup nejvýše
184 sekund. Zpracování probíhá v prohlížeči; hosting WEDOS nepotřebuje
zvukový backend ani FFmpeg.
### Aktualizace z verze 0.2.2

Před aktualizací zálohujte databázi a úložiště. Nainstalujte vydání 0.3.0
přes **Aktualizace**. Updater aplikuje migraci
`0002_hidden_takes_and_project_revisions.php`, která přidá stav skrytí pokusu
a revizi knihy pro živé obnovování zobrazení. Pokud běžný databázový účet
nemůže měnit schéma, zadejte účet s oprávněním DDL do pole
**Databázová oprávnění**.

### Aktualizace z verze 0.3.0 nebo 0.4.0

Před aktualizací zálohujte databázi a úložiště. Nainstalujte aktuální vydání
přes **Aktualizace**. Při přechodu z 0.3.0 updater aplikuje migraci
`0003_audio_profiles.php` pro tabulky profilů a projektových přiřazení;
instalace 0.4.0 už tuto migraci obsahuje. Vydání od 0.4.2 zachovávají ploché cesty
assetů, které podporuje updater 0.3.0. Pokud přechod na 0.4.0 skončil chybou
o souboru mimo povolený seznam a aplikace se vrátila na 0.3.0, opakujte
aktualizaci přímo na aktuální vydání.

## Scénář

Administrátor otevře **Importovat scénář** a může použít ukázku, stáhnout
soubor `public/assets/example.json` nebo zkopírovat úplné pokyny pro AI.
Ukázka v této dokumentaci odpovídá tomuto souboru. Vstup musí být UTF-8 JSON;
soubor má přednost před vloženým textem, i když je neplatný. Limity souboru a
vložení odpovídají aktivní konfiguraci serveru; limit 0 způsob importu vypíná.

```json
{
  "version": 2,
  "title": "O pejskovi",
  "chapters": [
    {
      "title": "První kapitola",
      "lines": [
        {
          "number": 1,
          "character": "Vypravěč",
          "text": "Pejsek se probudil. Otevřel dveře a vyšel na zahradu."
        },
        {
          "number": 2,
          "character": "Pejsek",
          "text": "Dobrý den, zahrado!"
        }
      ]
    },
    {
      "title": "Druhá kapitola",
      "lines": [
        {
          "number": 3,
          "character": "Vypravěč",
          "text": "Za plotem čekal jeho kamarád."
        },
        {
          "number": 4,
          "character": "Kamarád",
          "text": "Ahoj, pejsku!"
        }
      ]
    }
  ]
}
```

JSON V2 vyžaduje objekt s `version`, `title` a neprázdným polem `chapters`.
Každá kapitola má neprázdný `title` a `lines`; replika má celé číslo
`number`, neprázdné `character` a `text`. Číslování začíná jedničkou a
pokračuje bez resetu napříč kapitolami. Každá replika představuje text jedné
postavy nebo vypravěče. Limit je 200 kapitol, 9 999 replik, názvy do 200
Unicode znaků, postava do 100, replika do 10 000 a hloubka JSON do 8.
Velikostní limity se načítají z konfigurace a zobrazují se ve formuláři.
Pokud JSON syntaxe selže, formulář zachová vložený text a zobrazí diagnostiku
s pozicí chyby.

## Záznamy a poslech

Správce vytváří počáteční administrátorský účet pouze při instalaci. Další
účty vznikají přijetím e-mailové pozvánky. Administrátor v nabídce **Uživatelé**
vidí účty podle e-mailu, aktivní stav a obsazení po knihách. Může změnit
přiřazené postavy, deaktivovat nebo znovu aktivovat účet, resetovat heslo a
odstranit účet. Deaktivace i správcovský reset hesla zvyšují verzi relace;
všechny dřívější relace tak zůstanou neplatné i po opětovné aktivaci účtu.
Administrátor nemůže deaktivovat ani odstranit svůj vlastní účet.

Správce odešle e-mailovou pozvánku z knihy a může předem vybrat několik
postav. Jednorázový odkaz platí 24 hodin a e-mail uvádí čas konce platnosti
v českém čase. Odkaz používá veřejný protokol, doménu, port a cestu, na níž
správce pozvánku odeslal. Otevření odkazu zobrazí náhled. Nový příjemce
vyplní jméno a heslo, e-mail je předvyplněný. Dabing ho po potvrzení přihlásí.
Stávajícího uživatele vyberte v poli **Účet příjemce** a zvolte postavy.
Nové role se k jeho obsazení rovnou přidají a Dabing pošle informační e-mail
s odkazem na knihu. Příjemce již odeslané pozvánky ji může potvrdit po
přihlášení stejným e-mailem.

Na nevyřízené pozvánce lze použít **Zrušit** nebo **Poslat znovu**. Opětovné
odeslání nahradí původní odkaz a spustí novou 24hodinovou lhůtu. Chybu odeslání
zobrazí panel pozvánek, odkud lze doručení zopakovat.

Každou postavu může nahrávat více lidí a jeden člověk může mít několik postav.
Předem vybrané role se přidělí při přijetí pozvánky. Správce může obsazení
měnit kliknutím na buňku v matici **Obsazení** nebo ve správě uživatelů.
Kniha se spolupracovníkovi zobrazí po přiřazení první role. Má přístup k celému
scénáři a k viditelným pokusům. Nahrávat může vlastní role a filtr
**Moje repliky** mu ukáže jejich text. Po odebrání poslední role ztratí přístup
od dalšího požadavku. Správce může otevřít každou knihu a nahrávat všechny
repliky.

Odstranění účtu smaže jeho přiřazení postav. Záznamy a knihy zůstanou zachované;
jejich odkazy na uživatele se nastaví na prázdnou hodnotu. Dabing nemaže ani
nepřesouvá soubory nahrávek a nemění vybraný záběr.

Každá replika má vlastní číslování pokusů sdílené
všemi mluvčími. Replika má nejvýše 999 pokusů. U názvu knihy *O pejskovi* mají například první dva pokusy
pro první repliku názvy `o_pejskovi_0001_001.mp3` a
`o_pejskovi_0001_002.mp3`. Jednotlivé názvy jsou uvedené u nahrávek a
použijí se také při stažení do počítače.

Autor knihy nebo správce může skrýt libovolný pokus a později ho znovu zobrazit.
Autor nahrávky může skrýt a obnovit svůj vlastní pokus. Skryté pokusy jsou
označené a správce i autor nahrávky je mohou zobrazit a obnovit. Ostatní
spolupracovníci skrytý pokus neuvidí. Vybraný skrytý pokus ale zůstává viditelný,
lze ho přehrát a zůstává v exportu.

Pokus může trvale odstranit pouze správce. Při odstranění vybraného pokusu
se vybere nejnižší zbývající číslo. Číslování již uložených pokusů zůstává;
nový pokus dostane číslo za nejvyšším dosavadním.

Správce i spolupracovník s přístupem ke knize mohou filtrovat podle několika
postav najednou. Bez vybraných postav se zobrazí všechny repliky. Filtr nemění
právo k nahrávání; spolupracovník může nahrávat pouze přiřazené role.
Při změně filtru zůstane stránka na stejné svislé pozici.
Stránkování je ve výchozím nastavení
vypnuté; jeho volba se ukládá pro knihu, účet a prohlížeč. Dabing průběžně
obnovuje zobrazení při nahrání pokusu, změně vybraného záběru nebo jeho skrytí
a při změně obsazení. Text scénáře se živě neobnovuje.
Filtr řadí postavy abecedně. U každé ukazuje přiřazená jména, počet replik
a počet nadabovaných replik s platným vybraným pokusem.

Při mazání se soubor nejprve přesune do neveřejného adresáře
`storage/recordings/pending`. Pokud databázová transakce skončí chybou, soubor
tam zůstane a přihlášeným členům je dál dostupný k poslechu i opakovanému
mazání. Po potvrzeném smazání aplikace soubor odstraní. Když se odstranění
nezdaří, soubor zůstane v tomto adresáři a omezená údržba ho zkusí znovu při
některém dalším úspěšném mazání. Údržba smaže jen soubor, na který už databáze
neodkazuje.

První záběr se použije automaticky a správce může vybrat jiný. Poslech
přehraje vybrané repliky ve scénářovém pořadí a přeskočí prázdná místa.
Šipka u položky spustí přehrávání. Kliknutí na její číslo nebo postavu přejde
k replice a při zapnutém stránkování otevře správnou stránku bez spuštění zvuku.
Při nahrávání bliká REC a ukazatel reaguje na úroveň mikrofonu. Po stisknutí
Stop se záznam v prohlížeči rovnou převede na MP3 a uloží. Stejně se zpracuje
vybraný zvukový soubor. Po chybě zůstane zvuk v otevřené kartě pro další
pokus o uložení. Pokud server při prvním požadavku uložil záběr, opakování
vrátí tentýž záběr.

Záznam nebo převod pro jeden pokus má limit tří minut. Zdroj a licence jsou
v dokumentaci enkodéru. [lamejs](docs/third-party/lamejs-notice.md)

Heslo se mění v nastavení účtu po zadání současného hesla. Po úspěšné
změně zůstane aktuální relace přihlášená. Ostatní relace stejného účtu
budou vyžadovat nové přihlášení.

### Recording quality

Dabing requests 320 kb/s from the browser's microphone recorder. The actual
capture bitrate depends on the browser and its selected codec. The app
encodes new microphone takes, imported audio, and downloadable copies with
effects as mono 44.1 kHz MP3 at a constant 320 kb/s using LAME's highest
quality mode. Normal downloads of earlier takes still serve the stored
source bytes.

A three-minute take is about 7.2 MB. Set PHP's `upload_max_filesize` to at
least `8M` and `post_max_size` to at least `10M` to allow a full take
with multipart form overhead.

## Export ZIP

Ovládací prvek ZIP v horní liště knihy stáhne všechny její uložené pokusy
v pořadí replik a pokusů. Soubory jsou přímo v kořeni archivu a zachovají si
názvy jednotlivých stažení, například `o_pejskovi_0001_001.mp3`.
Správce stáhne například archiv `o_pejskovi_nahravky.zip`.

Export vyžaduje rozšíření PHP `zip`. Server připraví archiv v neveřejném
úložišti a po odeslání jej odstraní. Při přípravě potřebuje volné místo
pro velikost archivu.

## Invitation email

Invitation emails and role assignment notices use PHP `mail()`. The visible
`From` header uses the authenticated administrator's exact profile name and
exact email address, for example `dark <dark@email.abc>`. Replies default to
that address. For a legacy account with an invalid email address, a valid
`from` in protected
`storage/mail.php` supplies the `From` address; otherwise PHP uses its
configured default.

The envelope sender is selected separately: a valid configured `from`, the
authenticated administrator when their safe mailbox domain matches the public
host or one of its parent domains, then the first enabled global administrator
by account ID with a matching safe mailbox. If no valid mailbox matches, PHP
uses its configured default. A configured `from` overrides envelope selection
and supplies the visible `From` only for a legacy account with an invalid email.
Copy `config/mail.example.php` to protected `storage/mail.php` to set it. The
public invitation link is built from the validated public request URL; Apache's
internal rewrite path does not change the public subdirectory.

Laragon can use Mailpit. In `storage/mail.php`, the optional `smtp_host` and
`smtp_port` keys configure direct SMTP for PHP on Windows. When `sendmail_path`
is set, Dabing uses that configured command and checks its exit status. The
default local Mailpit receives mail on port 1025 and displays it on port 8025.

For a site sending as an administrator mailbox on an unrelated external domain,
the hosting server may not be authorized to send as that domain. Configure
authentication for the actual sending source and visible `From` domain; this
cannot be corrected by changing the displayed address alone. See [VEDOS
guidance for PHP `mail()` and SPF, DKIM, and DMARC](https://kb.vedos.cz/maily-spf-dkim-dmarc/)
and [Gmail sender requirements](https://support.google.com/mail/answer/81126).
Transport acceptance alone does not confirm inbox delivery.

### Delivery troubleshooting

The PHP error log records each mail result as an `email_invite.accepted` or
`email_invite.failed` event. Match the reference shown on a failure to the log
`request_id`. The `diagnostic_id` identifies the failed step. An accepted event
means the configured mail transport accepted the message for delivery.

## Aktualizace

Hlavní správce otevře ikonu **Aktualizace** v horní liště. Stránka zobrazí nainstalovanou
verzi a případné novější stabilní vydání z GitHubu. Po potvrzení stáhne ZIP,
ověří jeho SHA-256, provede čekající DB migrace a nasadí aplikační soubory.
Provozní instalace ukládá konfiguraci a nahrávky v chráněném adresáři
`storage`. Pro updater potřebuje PHP rozšíření `curl` a `zip` a právo
zápisu do adresáře aplikace.

Kořenový `index.php` zůstává stabilním spouštěčem, proměnlivý dispatch je v
`app/Bootstrap.php`. Pokud vydání změní i `index.php` a Windows Apache jej
právě používá, updater změnu odmítne a vrátí ostatní soubory. Proveďte změnu
ručně v režimu údržby: zastavte Apache, nahraďte `index.php` verzí
`dabing/index.php` z ověřeného ZIP balíčku, Apache znovu spusťte a aktualizaci
opakujte.

Pokud běžný DB účet nemůže měnit schéma, zadejte databázový účet s právy
pro danou migraci v části **Databázová oprávnění**. Aplikace jej použije jen
v tomto požadavku a připojí se ke stejnému serveru a databázi.

### Balík vydání

Po samostatném schválení stabilního vydání integrujte ověřený stav do `main`
schváleným postupem, který respektuje ochrany větve. Ověřte přesný commit na
`origin/main` a z něj sestavte balík mimo pracovní kopii.

```sh
php scripts/build-update.php 0.4.1 ../dabing-0.4.1.zip
```

Balík `dabing-0.4.1.zip` patří jako asset ke stabilnímu vydání s přesným tagem
`0.4.1` v `klusik/dabing`. Updater přijímá také značku `v` před verzí.
Po schválení vydání označte ověřený commit `origin/main` a odešlete tag.

```sh
git tag 0.4.1 origin/main
git push origin refs/tags/0.4.1
```
Verze balíku musí odpovídat tagu a GitHub musí k assetu uvádět kontrolní součet
SHA-256. Archiv má jediný kořen
`dabing/`.
Na PHP/Apache hostingu nasazujte obsah složky aplikace do jejího veřejného
adresáře a zachovejte ochranu neveřejného úložiště.

Migrace jsou soubory `database/migrations/0001_nazev.php`, které vracejí
seznam SQL příkazů. Probíhají v pořadí názvů souborů. Dokončenou migraci
identifikuje název a SHA-256 v tabulce `dabing_schema_migrations`.
Další změnu zapište do nového souboru. SQL musí být opakovatelné a
kompatibilní s dosavadními soubory, protože DDL může potvrdit změny před
dokončením aktualizace.

Pokud se nasazení nepodaří dokončit ani vrátit, Dabing zůstane v údržbě.
`storage/update-recovery.json` obsahuje inventář původních a nových souborů
a klíč pracovního adresáře pod `storage/update-work/`. Obnovte původní
soubory z jeho `backup/`, odstraňte soubory vzniklé jen přerušenou
aktualizací a pak odeberte značku údržby. Aplikované DB migrace eviduje
databáze.

[Přehled změn importu a správy knih v Dabingu 0.5.0](docs/import-json-0.5.0.md)

## Vývoj

`main` je stabilní větev a výchozí větev na GitHubu. Z ověřeného
`origin/develop` zakládejte `feature/*`, komitujte po ucelených změnách a
pushujte přesnou pracovní větev. Po kvalifikaci a schválení se změna integruje
do `develop` squashem. Návazná stabilní verze je samostatný krok.

Pravidla pro kód a ověření jsou v [AGENTS.md](AGENTS.md). Pro základní kontroly
v GitHub Actions slouží workflow Basic, jehož příkazy spravuje
`scripts/audit.php`.

The PHP 8.3 BASIC job sets `DABING_INVITE_BROWSER_AUDIT=1` to sign in, click
**Odeslat**, and verify the invitation form's fetch POST URL. The test intercepts
that request before mail delivery. It installs pinned `playwright-core` in the
runner's temporary directory and uses the runner's Chrome installation.
