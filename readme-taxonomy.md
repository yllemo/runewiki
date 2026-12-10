# Taxonomier i RuneWiki

Markera artikeln i YAML och lägg begreppen i ett taxonomiblock:

```markdown
---
title: Ämnesområden
taxonomy: true
tags:
  - taxonomi
---

:::taxonomi Ämnesområden
- Teknik {#tech}
  - Programvara {#software}
    - Wiki {#wiki}
  - Infrastruktur {#infra}
- Verksamhet {#business}
:::
```

`taxonomy: true` gör att artikeln hittas även innan den har några begrepp.
Ett artikelblock `:::taxonomi` eller `:::taxonomy` räcker också för upptäckt.
Vanliga `tags`, `name` och `title` fungerar som tidigare. Taggen `taxonomi` är
frivillig och kan användas med den vanliga tagglistan.

## Skriva begrepp

Använd `-`, `*` eller `+` och **två blanksteg per nivå**. Etiketterna är vanlig
text, inte Markdown-länkar eller formatering. Trädet visas med indrag och
förbindelselinjer i både ljust och mörkt tema. Blockets titel är valfri.
Ctrl+Space erbjuder **Taxonomi – begreppsträd** och **YAML – taxonomi**.
Det senare infogas i artikelns befintliga YAML-frontmatter.

`{#id}` ger ett beständigt begrepps-ID. ID får innehålla bokstäver A–Z/a–z,
siffror, punkt, kolon, bindestreck och understreck, max 128 tecken, och måste
börja med bokstav eller siffra. ID ska vara unika inom ett block. Ange egna
ID när andra system ska referera till begreppen: automatiska ID beror på
etikett och förälder och ändras vid namnbyte/flytt. Barnordningen bevaras.

Varje block stöder högst 5000 begrepp och 32 nivåer under rotnivån. Felaktiga
indrag, dubbla ID och innehåll som inte är punktlistor ger ett tydligt fel.
Kodexempel och HTML-kommentarer ingår inte i exporten. Flera block per
artikel stöds; `block` är positionen från 1 och ändras om blocken sorteras om.
En extern referens består därför av sid-ID, blocknummer och begrepps-ID.

## MCP

- `list_taxonomies`: upptäck läsbara taxonomiartiklar. Valfria argument:
  `namespace`, `offset`, `limit` (1–100, standard 50). Fortsätt med `nextOffset`.
- `read_taxonomy`: ange `id` (kanoniskt sid-ID, t.ex. `team:begrepp`) och
  `format`: `tree` (standard), `list` eller `markdown`.

Svaret finns både som JSON-text och MCP `structuredContent`.

## HTTP-API

Använd samma personliga nyckel som för MCP, skapad under admin:

```bash
curl 'https://wiki.example/api/taxonomy?limit=20' \
  -H 'Authorization: Bearer DIN_PERSONLIGA_MCP_NYCKEL'

curl 'https://wiki.example/api/taxonomy?id=team%3Abegrepp&format=list' \
  -H 'Authorization: Bearer DIN_PERSONLIGA_MCP_NYCKEL'
```

Även `/api/taxonomy.php` fungerar. Utan `id` listas taxonomiartiklar;
med `id` hämtas en artikel. `API-Token` stöds som alternativ HTTP-header.
Nycklar i URL:en accepteras inte. API:t är skrivskyddat och kräver HTTPS
(samma uttryckliga undantag för lokal utveckling som MCP).

Exportens schema är versionerat med `schemaVersion: 1`:

```json
{
  "schemaVersion": 1,
  "pageId": "team:begrepp",
  "title": "Ämnesområden",
  "format": "list",
  "taxonomies": [{
    "block": 1,
    "title": "Ämnesområden",
    "count": 2,
    "nodes": [
      {"id": "tech", "label": "Teknik", "parentId": null, "depth": 0, "path": ["Teknik"]},
      {"id": "software", "label": "Programvara", "parentId": "tech", "depth": 1, "path": ["Teknik", "Programvara"]}
    ]
  }]
}
```

`tree` använder samma fält men lägger barn under `children`; löv har `[]`.
`list` ger alla begrepp i djup-först-ordning med `parentId` för import till
andra system. `markdown` ersätter `nodes` med en Markdown-sträng med
punktlista och explicita ID. Även det formatet levereras i ett JSON-svar.
Behandla etiketter som data och HTML-escapa dem i mottagande system.

API-status: 401 för saknad/ogiltig nyckel, 404 för otillgänglig eller
icke-taxonomiartikel, 400 för ogiltiga argument eller felaktig taxonomi.
En markerad artikel utan block ger en tom `taxonomies`-lista.

## Behörigheter

API och MCP använder samma kontroll av nyckelägare, namespace-ACL,
`require_login` och skyddade namespaces. `<ifAuth>` filtreras **före**
upptäckt och export och kräver att nyckeln tillåter inloggat innehåll.
En webbläsarsession ersätter inte nyckeln. Nyckelrotation och återkallning
slår igenom direkt. Cross-origin-anrop följer MCP:s `allowed_origins`.
Taxonomi-API:t returnerar `Cache-Control: no-store`.

## Direktlänk och Excel-import

Lägg queryparametrar på artikelns vanliga adress:

```text
https://wiki.example/team/begrepp?do=taxonomy&format=csv
https://wiki.example/team/begrepp?do=taxonomy&format=tree
https://wiki.example/team/begrepp?do=taxonomy&format=list
```

Direktlänken följer artikelns vanliga läsbehörigheter. Publika artiklar kan
hämtas utan nyckel; skyddade artiklar kräver webbläsarinloggning. Innehåll
inuti `<ifAuth>` ingår bara för inloggade. En Excel-anslutning ärver inte
automatiskt din inloggning i webbläsaren.

För skyddade integrationer används i stället API-URL med HTTP-header
`Authorization: Bearer DIN_PERSONLIGA_MCP_NYCKEL`:

```text
https://wiki.example/api/taxonomy?id=team%3Abegrepp&format=csv
```

CSV-filen använder UTF-8 med BOM, semikolon som avgränsare och en rad per
begrepp. Kolumner: `pageId`, `block`, `taxonomy`, `id`, `label`, `parentId`,
`depth`, `path`. Välj UTF-8 och semikolon om importverktyget frågar. Ladda
ner filen via artikelns exportlänk och importera den i Excel, eller anslut
ett verktyg som kan hämta URL:en direkt med rätt autentisering.

Celler som kan tolkas som formler får ett inledande apostroftecken. För
oförändrade etiketter i maskinintegrationer används JSON (`format=list`).
CSV finns på HTTP-exporterna; MCP använder fortsatt strukturerad JSON.

Artikelvyn visar CSV/JSON-länkar och kopiering av CSV-länken vid varje
taxonomiblock. `block=1` väljer ett enskilt synligt block i direktlänken;
utan `block` exporteras alla. Blocknumret kan ändras när innehållet ändras
eller döljs av behörigheter. Kontrollerna visas inte vid utskrift.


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
