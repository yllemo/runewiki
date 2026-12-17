# Sätt upp Git-synk i RuneWiki

Målet är att en ändring i wikin ska dyka upp i Git och att en ändring
i Git ska synas i wikin efter nästa körning. Guiden utgår från en
befintlig RuneWiki-installation med lokal mapplagring.

## 1. Välj ett innehållsrepo

Säkerhetskopiera `content/`, mediamappen och driftdata. Skapa ett separat
privat repo för wikiinnehållet. Använd helst ett tomt repo första gången.
Om repot redan har filer lägger synken ihop innehållet. Olika versioner
av samma fil kräver manuell hantering.

| Tjänst | Exempel på adress |
| --- | --- |
| GitHub.com | `git@github.com:organisation/wiki.git` |
| GitLab.com | `git@gitlab.com:grupp/undergrupp/wiki.git` |
| GitLab med egen server | `https://gitlab.example.org/grupp/wiki.git` |

För egen GitLab lägger du till följande rad i inställningsarrayen i
`config/config.php` innan du sparar adressen i admin.

```php
'gitlab_host' => 'gitlab.example.org',
```

**Alla med läsåtkomst till repot kan se privata sidor och äldre versioner.**
Ge endast betrodda personer skrivrättigheter. Filer från Git går förbi
wikins behörighetskontroller och validering vid uppladdning.

## 2. Förbered serverkontot

Kör följande från RuneWikis projektrot med det konto som ska köra jobbet.

```sh
php -v
git --version
php -r "var_dump(function_exists('proc_open'));"
```

Kontrollera att PHP CLI är minst 8.1 och att sista kommandot visar
`bool(true)`. Kontot och webbservern behöver kunna läsa och skriva i
`content/`, `images/` eller vald mediamapp, `data/cache/` och `data/git/`.
Låt gärna samma systemkonto köra båda. Skydda `data/` mot webbåtkomst.

Välj en anslutning för jobbets konto.

- **SSH** — använd en separat nyckel med skrivrätt till innehållsrepot.
  Lägg den publika nyckeln som deploy key i repot. Behåll den privata
  nyckeln utanför webbrooten. Verifiera serverns värdnyckel före första
  anslutningen. Nyckeln ska fungera även när ingen är inloggad.
- **HTTPS** — konfigurera en Git-credential helper för jobbets konto
  med läs- och skrivrätt till repot. Lägg aldrig token i URL:en.

Byt ut adressen i kommandot och testa åtkomsten utan interaktiva frågor.

```sh
git ls-remote git@github.com:organisation/wiki.git
```

Ett tomt repo kan ge tom utskrift med returkod 0. Testet kontrollerar
läsåtkomst. Första pushen kräver att grenen tillåter direkt skrivning.

## 3. Aktivera i admin

1. Logga in med ett konto i gruppen `admin`. Kontrollera grupptillhörigheten under **Admin → Användare**.
2. Öppna **Admin → Lagring** och välj **Git**.
3. Ange samma adress som du testade, inklusive `.git`, och grenen, exempelvis `main`.
4. Bekräfta med ditt lokala wikilösenord och välj **Spara lagring**.

## 4. Prova båda riktningarna

Välj **Testa anslutning** under **Admin → Lagring**. Testet använder den
sparade adressen och kontrollerar att webbservern kan läsa repot och hitta
grenen. Ett tomt repo kan sakna grenen fram till första pushen.

Välj **Synka nu** för att hämta och skicka ändringar direkt. Webbserverns
systemkonto behöver Git, PHP-funktionen `proc_open` och egna åtkomsträttigheter
om det skiljer sig från jobbets konto. Kör även följande kommando som
jobbets konto innan du aktiverar schemat.

```sh
php bin/git-sync.php
```

1. Kontrollera att kommandot visar **Synk klar** och ladda om **Admin → Lagring**.
2. Skapa en testsida i wikin och ladda upp en bild. Kör jobbet igen.
   Kontrollera att filerna finns under `content/` och `images/` på rätt gren.
3. Ändra testsidans Markdown i GitHub eller GitLab och spara ändringen
   på samma gren. Kör jobbet och ladda om sidan i wikin.
4. Kör en gång till utan ändringar. Commit-id ska vara oförändrat.

## 5. Schemalägg jobbet

### Linux med cron

Öppna jobbkontots crontab med `crontab -e`. Anpassa sökvägarna efter
installationen. Följande rad kör jobbet varje minut.

```cron
* * * * * /usr/bin/php /srv/runewiki/bin/git-sync.php
```

### Windows med Schemaläggaren

Skapa en aktivitet med samma konto som i steg 2. Välj att köra även
när användaren är utloggad och att hoppa över en ny start om jobbet redan körs.

| Fält | Exempel |
| --- | --- |
| Utlösare | Dagligen, upprepa varje minut utan slut |
| Program | `C:\php\php.exe` |
| Argument | `"C:\web\runewiki\bin\git-sync.php"` |
| Starta i | `C:\web\runewiki` |

Kontrollera att Git finns i jobbets sökväg. Vänta en schemaperiod och
bekräfta att tiden för senaste lyckade synk i admin uppdateras (UTC).

## Om något går fel

| Symtom | Kontroll |
| --- | --- |
| `Mapplagring` | Kontrollera att Git har sparats i rätt installation. |
| `Git ls-remote misslyckades` | Kör lästestet som schemats konto och kontrollera adress och nyckel. |
| `Git push misslyckades` | Kontrollera skrivrätt och grenskydd. Kör igen om grenen nyligen ändrats. |
| Konflikt i en fil | Spara båda versionerna och följ [konfliktguiden](readme-git.md#drift-och-konflikter). |
| Tiden i admin står still | Kontrollera schemats historik, PHP-sökväg, Git och filrättigheter. |

För att pausa synken väljer du **Lokal mapp** och sparar. Lokala filer
finns kvar. Läs [driftguiden](readme-git.md) innan du återställer filer
eller byter repo.
