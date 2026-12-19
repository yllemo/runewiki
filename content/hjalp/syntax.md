---
title: Syntax-guide
description: Genomgång av wikins Markdown- och wikisyntax
tags:
- hjälp
- dokumentation
---

# Syntax-guide

En snabb genomgång av allt du kan skriva i en wikisida. Fullständig
dokumentation finns i `README.md` i projektroten.

## Skapa en AI-skill

Kopiera ett av exemplen till en egen artikel. Ta med båda raderna med
`---` och placera YAML-blocket överst. Finns det redan ett YAML-block
kan du lägga till fältet `skill` där eller välja **Lägg till AI-skill**
i editorn. Tryck **Ctrl+Space** och sök efter **skill** för att hitta mallen.

### Språkgranskning med valfritt underlag

```markdown
---
skill: true
---

# Språkgranskare

Föreslå tre ändringar som gör texten lättare att läsa.
Visa original och förslag bredvid varandra i en tabell.
Behåll facktermer, siffror och personnamn.
```

Spara artikeln och öppna **AI-chatt**. Välj **Språkgranskare** under
**Färdiga skills**. Lägg sedan till artikeln du vill granska med
`/add start` eller ersätt `start` med ett annat sid-ID.

### Veckorapport med fasta källor

```markdown
---
skill:
  enabled: true
  description: Sammanfattar beslut och öppna frågor inför fredagsmötet.
  include:
    - "team:veckomote"
    - "team:planering"
---

# Veckorapport

Lista veckans beslut och ange vilken sida varje beslut kommer från.
Avsluta med öppna frågor, ansvarig och nästa steg.
Skriv ”ej angivet” om en uppgift saknas.
```

Byt ut sid-ID:n i `include` mot sidor i din wiki. Den första rubriken
med ett `#` ger skillen dess namn. Endast läsbara referenser följer med.
Ändra `enabled` till `false` för att ta bort skillen ur listan och behålla artikeln.

### Prova kommandona i chatten

Skriv `/` i frågefältet. Bläddra med ↑ och ↓, välj med Enter eller
stäng med Esc. Kör en rad i taget i chatten.

```text
/skills rapport
/skill Veckorapport
/context
Vilka beslut behöver vi följa upp på fredag?
```

När du väljer en skill ersätter den filerna i kontexten. Kontrollera
underlaget med `/context` innan du skickar frågan till modellen.
Använd `/recent` för de senaste sidorna, `/search budget` för att hitta
mer underlag och `/help` för alla kommandon.

## Mål och nyckelresultat med OKR

Skapa en ny artikel med **Mall – OKR** eller välj **Lägg till OKR**
på en befintlig sida. Ett mål kan kombinera kryssrutor och mätetal.

```markdown
---
okr:
  team: Produkt
  period: 2027-Q1
  owner: Alex
  status: aktiv
---

# Gör det enklare att komma igång

- [x] Publicera en snabbguide
- [12/20] Pilotkunder som klarar starten utan hjälp

## KR: Testa med två kundgrupper
- [x] Nya kunder
- [ ] Befintliga kunder
```

Här räknas de två sista kryssrutorna tillsammans som ett nyckelresultat.
De tre resultaten ger 100 %, 60 % och 50 %, vilket ger 70 % i snitt.
Med redigeringsbehörighet kan du ändra värdena direkt på artikelsidan. **Läs- och exportläge** visar de sparade värdena inför utskrift.

### Samla mål på en översiktssida

Kopiera den rad som passar till en egen rad i en artikel.

Visa enbart sammanfattningen, uppdelad per team.

```markdown
{{okr|view=summary|groupBy=team}}
```

Visa de fem mål i Produkt som har lägst måluppfyllelse först.

```markdown
{{okr|team=Produkt|view=compact|sort=progress|order=asc|limit=5}}
```

Visa nästa fem mål utan att upprepa sammanfattningen.

```markdown
{{okr|team=Produkt|view=compact|sort=progress|order=asc|limit=5|offset=5|summary=false}}
```

Visa kvartalets mål med nyckelresultaten utfällda inför en avstämning.

```markdown
{{okr|period=2027-Q1|details=open|sort=title}}
```

Sammanfattningen gäller alla läsbara mål som matchar filtren även när
du begränsar listan med `limit`. Avslutade mål ingår inte.

## Innehåll för inloggade

Använd `<ifAuth>` och `</ifAuth>` på egna rader för att visa en del av sidan
bara för inloggade användare:

```markdown
Den här texten visas för alla.

<ifAuth>
## För inloggade

Här kan du skriva vanlig **Markdown** och lägga Byråkrazy-formulär.
</ifAuth>

Den här texten visas återigen för alla.
```

Kontrollen gäller bara om besökaren är inloggad, inte användargrupper.
Block kan nästlas. Om slutmarkören saknas döljs resten av sidan för
utloggade. Markörer i kodblock visas som kodexempel.
Byråkrazy-formulär döljs automatiskt för utloggade även utan ett sådant block.

Detta styr sidans visning, inte läsrätten till Markdown-källan, nedladdningar
eller sökindex. Använd namespace-behörigheter för konfidentiellt innehåll.

## Wikilänkar

`[[namespace:sida]]` länkar internt. Sidor som inte finns än visas som en
röd, streckad länk — klicka för att skapa dem direkt:

[[hjalp:en-sida-som-inte-finns-an]]

Namespace-syntaxen `namespace:page1:start` mappas till filen
`content/namespace/page1.start.md` — första kolondelen blir mappen, resten
slås ihop med `.` till filnamnet.

Egen länktext: `[[namespace:sida|Egen text]]`. Snedstreck fungerar också:
`[[namespace/sida]]` normaliseras automatiskt till kolon.

Sidans första `# Rubrik` används som titel i interna länkar, sökning och
chattens sidlistor. Saknas H1 används `title:` i frontmatter, därefter
filnamnet. Rubriker inuti kodblock räknas inte.
`[[demo:demo]]` visar alltså **Demo av detta** om målsidan börjar med
`# Demo av detta`. Egen länktext efter `|` behålls alltid.
Editorns `[[`-förslag söker på både sid-ID och titel och infogar
`[[demo:demo|Demo av detta]]`. Den infogade texten är fast; använd
`[[demo:demo]]` om länktexten ska följa framtida rubrikändringar.

## Markdown-länkar

`[text](/namespace/sida)` och `[text](namespace:sida)` fungerar som interna
länkar (samma röda-länk-koll som ovan). `[text](https://...)` blir en
extern länk.

## Interwiki-länkar

Genvägar konfigurerade i `config/interwiki.php`:

* [[wp>Wikipedia]] — Wikipedia
* [[php>function.array-map]] — PHP-manualen

## Media

SVG-bilder infogas som vanliga bilder, exempelvis
`![Översikt](/images/oversikt.svg)` eller `{{oversikt.svg|Översikt}}`.
Klicka på bilden för zoom och panorering. Dra för att flytta bilden,
använd mushjulet eller +/− för zoom och **Anpassa** för att återställa.
Tangentbord: Enter öppnar, pilar panorerar, 0 anpassar och Escape stänger.

## Inbäddade sidor (iframe)

Skriv på en egen rad, eller välj **iframe inbäddad sida** via Ctrl+Space:

```text
{{iframe:https://example.com|Exempelsida|600}}
```

Sista värdet är höjden i pixlar (200–1600, standard 600); bredden följer
sidan. Titel och höjd kan utelämnas. Under ramen finns alltid en länk som
öppnar sidan i en ny flik. Även interna adresser som `/hjalp/syntax` stöds.
Webbplatsen som bäddas in kan förbjuda iframe-visning; använd då länken
under ramen. Ramen är isolerad, vilket kan begränsa inloggning och vissa
interaktiva funktioner på den inbäddade sidan.

## Ladda upp och bädda in media

Ladda upp en fil på [/images](/images) och bädda in den i en sida:

```
{{namespace:bild.png}}
{{namespace:bild.png|Alt-text}}
{{namespace:dokument.pdf|Ladda ner}}
```

Bilder (`png`, `jpg`, `gif`, `svg`, `webp` m.fl.) visas inbäddade —
övriga filtyper blir en nedladdningslänk.

Du kan också kopiera en bild eller skärmbild och trycka **Ctrl+V** direkt
i editorn. Bilden laddas upp till `images/` (i sidans namespace om det finns)
och infogas som `![Beskrivning av bilden](/images/bild-….png)`.
Byt beskrivningen till en passande alt-text. Spara-knapparna blir tillgängliga
när uppladdningen är klar. Vanlig text klistras in som vanligt.

## Taggar

Skriv en tagg per rad i artikelns YAML-block.

```yaml
tags:
- tag1
- tag2
```

Du kan också skriva `tags: [tag1, tag2]`. Båda formaten ger samma klickbara
taggar. Klicka på en tagg eller sök på `tag:tag1` för att hitta andra
artiklar med samma tagg. Vid sparning skrivs taggarna på separata rader.
Lämna `tags:` tomt om artikeln saknar taggar.

## Standard-Markdown

Tabeller får automatiskt en förstakolumn som är lika bred som dess
bredaste cell, inklusive rubriken. Om den behöver mer än 40 % av tabellens
bredd radbryts texten. Övriga kolumner delar resten lika. Ingen extra
Markdown-syntax behövs.

I editorn fortsätter **Enter** automatiskt punktlistor (`-`, `*`, `+`) och
checkboxar (`- [ ]`) på nästa rad, med samma indrag. En bockad checkbox
(`- [x]`) ger en ny tom checkbox. Tryck **Enter** på en tom listpunkt för
att avsluta listan. **Shift+Enter** ger en vanlig radbrytning.

**Fet text**, *kursiv text*, `inline-kod`, kodblock med språkmarkering,
punktlistor, numrerade listor och citat:

```php
echo "kodblock med syntax-markering";
```

- Punktlista
- Ännu en punkt

1. Numrerad lista
2. Andra punkten

> Ett citat.

### Tabeller

Använd kolon i avdelarraden för vänster-, höger- eller mittjustering:

| Område | Klart | Status |
| :--- | ---: | :---: |
| **Dokumentation** | 80 % | Pågår |
| Bilder | 100 % | Klar |

På små skärmar kan breda tabeller rullas i sidled. Skriv `\|` för ett
lodrätt streck i en cell. Wikilänkar och inline-kod fungerar också i tabeller.

### Checklistor och underlistor

- [x] Färdig uppgift
- [ ] Återstående uppgift
  - En underpunkt
  - Ytterligare en underpunkt

Ändra `[ ]` till `[x]` i editorn för att markera en uppgift som klar.
Du kan även skriva ~~överstruken text~~ och använda `_kursiv_` eller
`__fet__` text. Vanliga Markdown-bilder stöds: `![Alt-text](/images/bild.png)`.

## Informationsboxar

Skriv `::: typ` följt av innehåll och avsluta med `:::` på en egen rad.
En egen rubrik kan skrivas efter typen. Boxen stödjer samma Markdown som
resten av sidan: listor, tabeller, länkar, bilder, kodblock och Mermaid.
Tryck **Ctrl+Space** och skriv **box** i editorn för färdiga mallar.

````markdown
::: info Bra att veta
Här finns **viktig information** och en [[start|länk till startsidan]].

- Första punkten
- Andra punkten
:::

::: warning Innan du fortsätter
Säkerhetskopiera först.
:::
````

::: info Bra att veta
Boxar kan innehålla **Markdown**, listor och [[start|wikilänkar]].
:::

::: tip Tips
Använd en kort rubrik som förklarar innehållet.
:::

::: warning Innan du fortsätter
Läs instruktionerna innan du ändrar något.
:::

| Typ | Utseende / användning |
| --- | --- |
| `simple` | Neutral grå box, ingen standardrubrik |
| `info` | Blå information |
| `note` | Blågrå notering |
| `tip` | Gul ton för tips |
| `important`, `warning` | Orange, viktigt eller varning |
| `danger`, `caution` | Röd varning |
| `help` | Lila hjälp |
| `download`, `success` | Grön nedladdning eller klart |
| `todo` | Turkos att göra |

GitHub-stil fungerar också:

```markdown
> [!NOTE]
> En notering med **Markdown**.
>
> - En punkt
```

I GitHub-stil måste varje rad i boxen börja med `>`. För längre innehåll
är `:::`-formen enklare. Boxar kan ligga inuti andra boxar; varje box
behöver en egen avslutande `:::`. Färgerna anpassas till ljust och mörkt läge.

## Mermaid-diagram

Ett kodblock märkt `mermaid` renderas som ett riktigt diagram, både på
wikisidor och i AI-chatten:

```mermaid
flowchart LR
    A[Skriv Markdown] --> B{Sparar du?}
    B -- Ja --> C[Sidan cachas som HTML]
    B -- Nej --> A
```

På wikisidor kan du klicka på diagrammet (eller fokusera det och trycka Enter) för
att öppna diagramvisaren. Zooma med mushjulet eller knapparna **+ / −**,
och dra diagrammet för att panorera. **Anpassa** visar hela diagrammet.
Med tangentbordet fungerar piltangenterna, **+ / −**, **0** för att anpassa
och **Esc** för att stänga.


## Namngivna tabeller och export

```markdown
:::table produkter
| Artikelnummer | Namn | Pris |
| --- | --- | ---: |
| A100 | Exempel | 250 |
| A200 | Ett annat exempel | 400 |
:::
```

Under tabeller i artikeln finns diskreta kontroller för **CSV**, **JSON** och
**kopiera exportlänk** (CSV). Vanliga Markdown-tabeller kan också exporteras.
Namngivna tabeller får en stabil adress även om du flyttar dem i artikeln.
Ctrl+Space → **Tabell – namngiven export** ger ett exempel.

```text
/artikel?do=table&table=produkter&format=csv
/artikel?do=table&table=produkter&format=json
/artikel?do=table&table=1&format=csv
```

## Taxonomier och begreppsträd

Markera gärna artikeln med `taxonomy: true` i YAML-frontmatter och skriv:

```markdown
:::taxonomi Ämnen
- Teknik {#tech}
  - Programvara {#software}
  - Infrastruktur {#infra}
- Verksamhet {#business}
:::
```

Två blanksteg ger nästa nivå. `{#id}` ger ett beständigt begrepps-ID.
Ctrl+Space → **Taxonomi – begreppsträd** och **YAML – taxonomi** hjälper dig.
CSV/JSON-knapparna exporterar det aktuella blocket. Kopieringsknappen ger
CSV-länken till samma block. Länken innehåller ingen nyckel och följer
artikelns behörigheter även hos mottagaren.

```text
/artikel?do=taxonomy&block=1&format=csv
/artikel?do=taxonomy&block=1&format=tree
```

## Sidlistor med olika utseenden

```markdown
{{recent#10}}
{{recent#5|numbered|noheading}}
{{tag-[projekt]#10|compact}}
{{tag-[projekt]#6|cards}}
```

Standard är en vanlig punktlista. Välj `list`, `numbered`, `compact` eller
`cards`. `noheading` döljer rubriken. Endast läsbara sidor visas.

## Färgade länkknappar

```markdown
{{button:/team/start|Teamets handbok|blue}}
{{button:https://example.com|Öppna webbplatsen|green}}
```

Färger: `blue`, `green`, `red`, `purple`, `gray`. Öppnar i ny flik/nytt
fönster enligt webbläsarens inställningar. Finns i Ctrl+Space.

## TLDR och författaranteckningar

```markdown
:::tldr Kort sammanfattning
Det viktigaste läsaren behöver veta.
:::

<!-- Anteckning som inte visas i artikelns läsläge. -->
```

## Bildstorlek

```markdown
{{bilder:oversikt.png?300|Översikt}}
![Översikt](/images/bilder/oversikt.png?600x400)
```

`?300` anger bredd. `?600x400` anger bredd och höjd. Bilderna anpassas
också till tillgänglig skärmbredd.


## Taxonomins metadata och vyer

`{#teknik}` är ett stabilt ID och visas inte i begreppets etikett. Lägg till
synonymer och beskrivning i samma klammer:

```markdown
:::taxonomi Ämnesområden | view=cards
- Teknik {#teknik synonyms="IT;Teknologi" description="Tekniska ämnesområden"}
  - Programvara {#programvara synonyms="Mjukvara;Software" description="Program och applikationer"}
  - Infrastruktur {#infrastruktur description="Tekniska plattformar och nätverk"}
:::
```

Synonymer separeras med semikolon. Värden måste omges av dubbla citattecken;
använd JSON-escape `\"` för ett citattecken inuti värdet. Metadata är vanlig
text och kan inte köra HTML. ID ska behållas när etiketten ändras.

| Markdown-inställning | Vy |
| --- | --- |
| `view=tree` | Träd med indrag (standard) |
| `view=collapsible` | Utfällbart träd; öppna grenar med mus eller tangentbord |
| `view=horizontal` | Träd från vänster till höger med horisontell rullning |
| `view=cards` | Kort för rotbegreppen med deras underbegrepp |
| `view=table` | Tabell med begrepp, synonymer, beskrivning, sökväg och ID |

Välj standardvy i blockets öppningsrad. Läsaren kan sedan byta med **Vy**
i blocket utan att artikeln eller exportlänken ändras. Ctrl+Space har
**Taxonomi – vy och metadata**.

JSON/MCP lägger till `synonyms` (stränglista) och `description` (sträng) på
varje begrepp samt `view` på blocket. CSV får motsvarande nya kolumner sist;
CSV-kolumnen `synonyms` innehåller en JSON-lista. Markdown-export behåller
begreppens metadata. Äldre `{#id}` fortsätter fungera och får tomma fält.
Det här är tillägg till exportschema 1; ordinarie fält behåller sin betydelse.


### Helskärm och grafiska vyer

Klicka på **⛶ Helskärm** vid taxonomins vyväljare. Vyn fyller fönstret och
ritas om när fönstret ändras. Byt vy där precis som i artikeln; **Stäng**
eller **Esc** återgår till artikeln och behåller den valda vyn.

Tre ytterligare lägen finns i både Markdown och vyväljaren:

- `view=radial`: radiellt träd med linjer mellan begreppen.
- `view=treemap`: mosaik med nästlade rutor.
- `view=icicle`: nivådiagram där varje rad är en nivå i hierarkin.

Rutornas storlek och grenarnas utrymme bygger på antal lövbegrepp, inte
någon angiven mängd eller vikt. Håll musen över begrepp för detaljer; använd
Tabell för fullständiga etiketter och metadata. Radiella kartor med fler än
100 begrepp döljer etiketter för att minska överlappning. Ingen extern
visualiseringsserver används. Ctrl+Space har exempel för kunskapskarta,
tjänstekatalog och informationsstruktur.


### Tabell i helskärm med Markdown-kod

Klicka på **⛶ Förstora** under en tabell i artikeln. Lightboxen visar tabellen med kodpanelen dold från start. **Visa kod**
öppnar Markdown-koden bredvid (staplad på mobil). **Dölj kod** ger
hela bredden till tabellen; **Kopiera kod** kopierar Markdown, inklusive
`:::table namn` för namngivna tabeller. Koden är skrivskyddad.
Stäng med **Esc** eller **Stäng**. Endast innehåll du får läsa följer med.


### Formatera tabellen i lightboxen

Välj **Sortera efter**, stigande/fallande och **Gruppera efter**. Under
**Kolumner** kan du dölja kolumner och ändra deras ordning med pilarna.
**Återställ vy** återgår till ursprunglig ordning och visar alla kolumner.
Sortering jämför visad text med svensk, numerisk ordning; celler typas inte
om till datum eller tal.

**Exportera vy (CSV)** tar med synliga kolumner i vald ordning och sortering.
Grupprubriker är visuella; CSV innehåller dataraderna i grupperad ordning.
Exporten använder visad text, UTF-8/BOM och semikolon samt skydd mot formler.
Artikelns vanliga API/exportlänkar fortsätter ge hela ursprungstabellen.

**Spara format i artikeln** kräver redigeringsrätt och sparar en dold
`runewiki-table-view`-kommentar i Markdown. Rader och dolda kolumner raderas
inte. Formatet används i artikelvyn och lightboxen efter omladdning.
Sparning kontrollerar CSRF och artikelversion och skapar historik som vanlig
redigering. Identiska tabeller eller filtrerade tabeller som inte matchar
råfilen måste hanteras i artikelredigeraren. Om själva tabellinnehållet ändras
slutar dess gamla vyinställningar gälla; välj och spara formatet på nytt.


### Redigera celler och klistra in från Excel

Med redigeringsbehörighet kan du klicka på en cell eller kolumnrubrik i
lightboxen. **Enter** eller lämna cellen för att behålla ändringen i utkastet;
**Esc** avbryter cellredigeringen. Befintlig Markdown i celler kan redigeras
som källtext. **Spara tabell i artikeln** skriver ändringarna till filen och
laddar om artikeln. Samma behörighet, CSRF, versionskontroll och historik som
vanlig redigering gäller.

Kopiera ett cellområde i Excel, välj **Klistra in Excel** och tryck Ctrl+V.
Du kan också klistra in ett tabellområde direkt i tabellvyn. Välj om första
raden är rubriker och tryck **Ersätt hela tabellen**. Det ersätter utkastet;
filen ändras först när du sparar. Tomma celler och citerade värden stöds.
Radbrytningar inuti en Excel-cell blir blanksteg. Excel-formatering, formler
som körbar logik och sammanslagna celler importeras inte; textvärden används.

Verktygsraden har **+ Rad**, **+ Kolumn**, **Ta bort vald rad** och **Ångra**
för de senaste 30 dataändringarna. Klicka på en cell för att välja dess rad.
Varje kolumn har ett textfilter under rubriken; lämna filterfältet för att
uppdatera vyn. Filter sparas med formatet och används vid CSV-export av vyn.
Dolda/filtrerade rader finns kvar vid sparning av tabellen. Vid inklistring av
en helt ny tabell återställs sortering, gruppering och kolumnval.

Gränser: 100 kolumner, 10000 datarader och sidans vanliga storleksgräns.
Data sparas som Markdown, inte som en Excel-arbetsbok. Ändringar som inte
sparats försvinner om sidan laddas om.
