# RuneWiki

### Från Markdown-filer till en gemensam kunskapsbank.

RuneWiki är en databasfri wiki i PHP. Skriv och länka artiklar i webbläsaren,
visualisera med Mermaid och SVG, samla feedback och använd dina sidor som
kontext i AI-chatt. Innehållet ligger kvar som vanliga filer på din server.

**PHP 8.1+ · Markdown + YAML · Ingen databas · MIT**

[Kom igång](GETTING_STARTED.md) · [Se exempel](EXAMPLES.md) · [Dokumentation](DOCUMENTATION.md) · [Så fungerar det](ARCHITECTURE.md)

```text
                     R U N E W I K I
              En kunskapsbank. Vanliga filer.

   +----------------+   +----------------+   +----------------+
   | SKRIV          |   | KOPPLA IHOP    |   | DELA            |
   | Markdown       +-->| Wikilankar     +-->| Artiklar        |
   | Bilder & kod   |   | Diagram       |   | Feedback & AI   |
   +----------------+   +----------------+   +----------------+
                              |
                       content/*.md
                      Ingen databas.
```

## Vad kan jag använda det till?

- **Teamets handbok** — rutiner, onboarding, beslut och kontaktvägar.
- **Teknisk dokumentation** — systemöversikter, kodexempel och diagram nära texten.
- **Projektwiki** — samla underlag, länka mellan sidor och kommentera innehållet.
- **Kunskapskälla för AI** — använd utvalda artiklar i chatten eller anslut en MCP-klient.

## Det här får du

| Område | I RuneWiki |
| --- | --- |
| **Skriv och redigera** | Monaco-editor, Ctrl+Space-förslag, helskärm och import av Markdown, Word, HTML och textbaserad PDF. |
| **Visualisera** | Mermaid med zoom och liveförhandsvisning, SVG-editor med wikimallar och bildstorlekar direkt i Markdown. |
| **Hitta och länka** | Sökning, taggar, wikilänkar, bakåtlänkar, rubrikbokmärken, menyer med underpunkter och sidlistor efter tagg eller senaste ändring. |
| **Samarbeta** | Kommentarer kopplade till artikelblock, med separata inställningar för läsning och feedback. |
| **Använd AI** | Klientdriven chatt med sidkontext, [wiki-skills och slash-kommandon](guide-skills.md). Anslut en OpenAI-kompatibel modell eller Ollama. |
| **Anslut verktyg** | MCP-server och export-API med personliga nycklar för sidor, taxonomier och tabeller. |
| **Administrera** | Rå fileditor, mappar, flytt, namnbyte, borttagning av filer och namespaces, flervalsuppladdning, versionshistorik, ZIP-export och import i delar. |
| **Styr åtkomst** | Lokala konton, OIDC och AD/LDAP, namespace-behörigheter, skyddade namespaces via admin och inloggningskrav per sida. |

## Så hänger det ihop

```mermaid
flowchart LR
    Writer[Författare] --> Editor[Editor i webbläsaren]
    Editor --> Wiki[RuneWiki / PHP]
    Wiki <--> Content[Markdown och YAML]
    Wiki <--> Media[Bilder och SVG]
    Wiki --> Reader[Läsare och kommentarer]
    Content --> Context[Utvald sidkontext]
    Context --> Chat[AI-chatt i webbläsaren]
    Client[MCP-klient] --> MCP[MCP med personlig nyckel]
    MCP --> Wiki
```

Wikiartiklarna finns i `content/`, media i `images/` och historik,
kommentarer och annan driftdata i `data/`. AI-chatten ansluter från webbläsaren
till den modellserver du väljer. MCP-anrop går genom serverns åtkomstkontroller.

## Prova lokalt

Du behöver PHP 8.1+ med `mbstring`, Git och en webbläsare.

```bash
git clone https://github.com/yllemo/runewiki.git
cd runewiki
cp config/config.example.php config/config.php
php -S 127.0.0.1:8080 index.php
```

Öppna [localhost:8080](http://127.0.0.1:8080/). Kopieringssteget gäller en ny
installation; behåll din befintliga `config/config.php` vid uppdatering.

Monaco, Mermaid och vissa importfunktioner laddar bibliotek från CDN.
ZIP, SVG och externa inloggningsmetoder kräver ytterligare PHP-tillägg.
[Installationsguiden](GETTING_STARTED.md) beskriver kraven, första kontot
och driftsättning med Apache.

## Inställningar i adminpanelen

Inloggade användare når **Mitt konto** på `/admin/`. Där kan de byta
sitt eget lösenord och skapa, ersätta eller återkalla sin egen MCP-nyckel.
Enbart medlemmar i gruppen `admin` får tillgång till övriga paneler,
användarhantering, MCP-loggning, filhantering, import och export.
Det gäller även när wikin är öppen för redigering. Kontonamnet i sig
ger ingen gruppbehörighet.

Öppna menyknappen bredvid rubriken för att byta panel. Den visar det
aktiva valet och stängs när du väljer en panel eller trycker Escape.
Första gången behöver du [ge ett lokalt konto gruppen admin](GETTING_STARTED.md#3-skapa-ett-konto).
Befintliga konton behåller sina grupper efter en uppdatering.

| Menyval | Inställningar | Fil |
|---|---|---|
| Inställningar → Allmänt | Startsida, HTML-språk, tidszon, sökning, cache och antal tidigare versioner | `config/config.php` |
| Inställningar → Webbplats | Namn, logotyper, länkar, historik, inloggningskrav och sessionstid | `config/config.php` |
| Åtkomst → Inloggning | Extern inloggning och skyddade namnrymder | `config/auth.php`, `config/namespaces.php` |
| Innehåll → Metadata | Synliga fält, tidsstämpel och förslag i editorn | `config/metadata.php` |
| Anpassning → Texter | Gränssnittets texter | `config/strings.php` |
| Anpassning → Tema | Aktivt tema från `templates/` | `config/config.php` |
| Anpassning → Plugins | Aktivera eller stäng av installerade plugins | `config/plugins.php` |
| Innehåll → Bilder | Storleksgräns, filformat och inloggning för uppladdning och borttagning | `config/media.php` |

Installera teman och plugins på servern från en betrodd källa. Ett tema
behöver minst `layout.php` och `page.php` för att visas i menyn. Kopiera
hela `templates/default/` när du bygger ett nytt tema så att alla vyer finns.
Ett plugin har en egen mapp med `plugin.php`. När du växlar ett plugin
bevaras dess inställningar och plats i laddningsordningen.

Startsidan gäller adressen `/`. Egna menylänkar i `content/_topbar.md`
behåller sina mål. Serverns URL-omskrivning och sökväg för media
hanteras vid driftsättning.

Kör `php tests/mcp-http.php --settings-only` för att testa panelerna
mot en tillfällig kopia av wikin.

## Git som lagring för sidor och media

Lokal mapp är standard. Under **Admin → Lagring** kan du aktivera
[tvåvägssynk med GitHub eller GitLab](readme-git.md). Sidvisningar läser
lokala filer och ett schemalagt jobb skickar och hämtar ändringar.
Följ [installationsguiden för Git-synk](readme-git-sync.md) för att konfigurera
repo, åtkomst och schemaläggning på Linux eller Windows.

## En artikel är en fil

Spara exempelvis `content/team/start.md`:

```markdown
---
title: Teamets handbok
tags:
- team
- onboarding
---

# Välkommen till teamet

Börja med [[team:rutiner|Våra rutiner]].

## Första veckan

- [ ] Läs introduktionen
- [ ] Boka ett möte med din handledare
```

Sidan får adressen `/team/start`. Du kan arbeta i wiki-editorn eller med
filerna direkt. Det är lätt att läsa innehållet även utan RuneWiki.

[Se fler exempel: diagram, menyer och landningssidor →](EXAMPLES.md)

## Håll kunskapsbanken aktuell

Visa nyligen ändrade sidor direkt på startsidan eller i en artikel:

```markdown
{{recent#10}}
```

Listan **Senast ändrat** visar sidtitlar som klickbara länkar för upp till tio
sidor som besökaren får läsa. Byt antalet till 1–100; utan `#antal` används tio.
Fältet `updated` sätts automatiskt när artikelinnehåll eller metadata ändras,
när automatiska tidsstämplar är aktiverade (standard).
[Mer om listan och datumen](HANDBOOK.md#senast-ändrade-sidor).

Visa sidor med en viss tagg, eller välj en annan layout:

```markdown
{{tag-[projekt]#10}}
{{recent#5|numbered}}
{{tag-[projekt]#10|compact}}
{{recent#10|cards|noheading}}
```

Båda kommandona använder vanliga Markdown-punktlistor som standard. Välj
`list`, `numbered`, `compact` eller `cards`; `noheading` döljer rubriken.
Taggar matchas utan skillnad på stora och små bokstäver. Listorna visar
bara sidor som besökaren får läsa. Förslagen finns även under Ctrl+Space.
[Alla visningslägen](HANDBOOK.md#visningslägen-för-sidlistor).

### Redigera och rensa innehåll

**Ta bort sidan** finns i artikelmenyn och som en diskret knapp under
editorn, med bekräftelse före borttagning. Att spara helt tom råtext tar
också bort sidan. Adminens content-filhanterare kan ta bort `.md`-filer
utan bekräftelseruta. Innehållet sparas i versionshistoriken innan det tas
bort. [Mer om borttagning](readme-editor.md#ta-bort-en-sida).

Öppna en mapp i admin och välj **Ta bort namespace** för att ta bort dess
Markdown-filer och undermappar. Tomma mappar städas automatiskt bort när
sista filen raderas eller flyttas. `/content` behålls alltid.
[Namespace-borttagning](readme-editor.md#ta-bort-ett-namespace).

### Länkar som knappar

```markdown
{{button:https://example.com|Öppna webbplatsen|blue}}
{{button:/team/start|Teamets startsida|green}}
```

Välj `blue`, `green`, `red`, `purple` eller `gray`. Knapparna öppnar länken
i ny flik eller nytt fönster enligt webbläsarens inställningar. Ctrl+Space
innehåller **Button – länkknapp**. [Syntax och färger](HANDBOOK.md#länkknappar).

### Ljust och mörkt tema

I standardtemat kan varje besökare växla mellan ljust och mörkt läge utan att byta webbplatsens tema. Båda lägena har samma blå huvudmeny. Mörkt tema kombinerar svarta och grå
ytor med ljus text och blå länkar. Länkar ärver textens vikt och har
samma understrykning vid hovring som i ljust tema. Palettens
textkontrast, knappar och kontrollkanter har automatiska kontrasttester;
det är inte en fullständig WCAG-granskning av applikationen.
[Mer om kontrast](HANDBOOK.md#kontrast-i-mörkt-tema).

Under **Admin → Inloggning → Skyddade namespaces** kan exempelvis `internt`
kräva inloggning på alla artikelns läsvägar, inklusive sökning och chatt.
MCP kräver då en personlig nyckel som tillåter inloggat innehåll (`ifAuth`).
Det gäller även om global redigeringsinloggning är avstängd. Direktlänkade
bilder i `images/` omfattas inte. [Läs om skyddade namespaces](readme-page-access.md#skyddade-namespaces).

## AI-chatt och wiki-skills

Öppna `/chat` och skriv direkt i frågefältet. Skriv `/`, bläddra med ↑ och ↓
och välj med Enter. Prova `/recent` för att hitta underlag eller
`/skills rapport` för att söka bland färdiga skills.

Skapa en återanvändbar instruktion med **Ny skill** i chatten, under **Admin → Skills** eller
**Ctrl+Space** i editorn. Första H1-rubriken blir namnet. I
[guiden för AI-chatten](guide-skills.md) finns exempel på referenser,
behörigheter, MCP och HTTP. [Syntaxguiden](content/hjalp/syntax.md)
följer med wikin och innehåller kopierbara exempel för både skills och OKR.

## Målstyrning med OKR

Skriv ett mål per sida med `okr: true` i YAML. Den första
`#`-rubriken ger målet dess titel och kryssrutorna i artikeln beskriver
nyckelresultaten. RuneWiki räknar om måluppfyllelsen vid sparning.
Visa en samlad vy med `{{okr|groupBy=team}}` eller öppna **Admin → OKR**.
[Använd RuneWiki som OKR-system](guide-okr.md) visar hur du skapar ett mål
från en mall, lägger till mätetal med Ctrl+Space och följer ett kvartal.
Se även [OKR-referensen](readme-okr.md) för filter, MCP och HTTP-API.

## Taxonomier för människor och system

Bygg begreppsträd med `:::taxonomi` och markera artikeln med `taxonomy: true`.
Trädet visas i artikeln och kan hämtas via MCP eller HTTP-API som träd,
platt lista eller Markdown. Begrepp kan ha stabila ID, synonymer och
beskrivningar. Välj träd, utfällbart träd, horisontellt träd, kort eller tabell:

```markdown
:::taxonomi Ämnen | view=cards
- Teknik {#tech synonyms="IT;Teknologi" description="Tekniska ämnesområden"}
  - Programvara {#software synonyms="Mjukvara;Software"}
:::
```

Läsaren kan byta vy direkt i artikeln. Diskreta CSV/JSON-knappar och kopiering
av exportlänken finns vid blocket. [Syntax, API och exempel](readme-taxonomy.md).

## Exportera tabeller

Ge Markdown-tabeller namn med `:::table produkter` och exportera dem som CSV
för Excel eller JSON via direktlänk, API och MCP. Namngivna tabeller finns
i Ctrl+Space. CSV/JSON och kopiera exportlänk finns direkt under tabellen.
[Tabellguiden](readme-tables.md) · [Syntaxguide](content/hjalp/syntax.md).

## Välj nästa steg

| Jag vill… | Börja här |
| --- | --- |
| Installera och skapa mitt första konto | [Kom igång](GETTING_STARTED.md) |
| Se konkreta exempel innan jag installerar | [Exempel och arbetsflöden](EXAMPLES.md) |
| Förstå lagring, rendering och AI-anslutningar | [Arkitekturöversikt](ARCHITECTURE.md) |
| Ansluta en MCP-klient | [MCP-guiden](readme-mcp.md) |
| Konfigurera OIDC eller AD | [Inloggningsguiden](readme-auth.md) |
| Synka Markdown och bilder med Git | [Sätt upp Git-synk](readme-git-sync.md) |
| Flytta en wiki mellan installationer | [Export och import](readme-import.md) |
| Hitta en inställning eller syntaxdetalj | [Handboken](HANDBOOK.md) |
| Hitta alla guider | [Dokumentationsindex](DOCUMENTATION.md) |

## Bra att känna till

RuneWiki är en serverapplikation som behöver PHP och skrivbara lagringsmappar.
Det är inte en statisk GitHub Pages-webbplats. AI kräver en egen modellanslutning;
PDF-import gör ingen OCR. Råa filflyttar under admin uppdaterar inte länkar i
andra artiklar. Se [handbokens begränsningar](HANDBOOK.md#kända-begränsningar).

## Bidra

Felrapporter och förbättringsförslag är välkomna via
[GitHub Issues](https://github.com/yllemo/runewiki/issues). Beskriv gärna vad du
förväntade dig, vad som hände och hur det går att återskapa.

För kodändringar: börja med [projektstrukturen](STRUCTURE.md) och kör relevanta
tester i `tests/`. Skicka inte med lokala konton, nycklar eller privat wikiinnehåll.

## Licens

RuneWiki är öppen källkod under [MIT-licensen](LICENSE).
