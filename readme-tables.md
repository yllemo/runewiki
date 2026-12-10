# Tabeller som data: CSV, JSON och MCP

Vanliga Markdown-tabeller kan exporteras med ordningsnummer från 1.
För en beständig adress, ge tabellen ett namn:

```markdown
:::table produkter
| Artikelnummer | Namn | Pris |
| --- | --- | ---: |
| A100 | Exempel | 250 |
| A200 | Ett annat exempel | 400 |
:::
```

Ctrl+Space → **Tabell – namngiven export** infogar ett färdigt exempel.
Tabellen visas med wikins vanliga tabellutseende och namnet ovanför.
Blocket ska innehålla exakt en tabell. Namn är skiftlägeskänsliga, unika per
artikel, högst 64 tecken och börjar med A–Z/a–z. Därefter tillåts även
siffror, bindestreck och understreck. Ett namn behålls när tabellen flyttas.

## Direktlänk

```text
/artikel?do=table&table=produkter&format=csv
/artikel?do=table&table=produkter&format=json
/artikel?do=table&table=1&format=csv
```

Utan `table` väljs första tabellen; utan `format` används JSON. Ordningsnumret
gäller de tabeller besökaren får se, så använd namn i integrationer.
Direktlänken följer artikelns läsbehörigheter och webbläsarinloggning.
Excel ärver inte automatiskt webbläsarens inloggning.

## API och MCP

Använd `Authorization: Bearer DIN_PERSONLIGA_MCP_NYCKEL` eller `API-Token`:

```text
GET /api/table?id=artikel
GET /api/table?id=artikel&table=produkter&format=json
GET /api/table?id=artikel&table=produkter&format=csv
```

Första anropet listar artikelns tabeller med namn, index, kolumner och antal
rader. Med `table` eller `format` hämtas tabellen. Även `/api/table.php`
fungerar. Sid-ID använder kolon, t.ex. `team:produkter` (URL-kodat `%3A`).

MCP-verktygen är:

- `list_tables`: obligatoriskt `id`, listar tabeller i en läsbar artikel.
- `read_table`: obligatoriskt `id`, valfritt `table` (namn eller nummer som
  sträng, standard `"1"`) och `format` (`json` eller `csv`, standard `json`).

MCP levererar JSON som `structuredContent` och text. CSV levereras i fältet
`csv` i MCP-svaret; HTTP-API:t levererar en faktisk CSV-fil.

Samma nyckelkontroller, namespace-ACL, `require_login`, skyddade namespaces,
HTTPS- och origin-regler som för taxonomier gäller. `<ifAuth>` filtreras
före upptäckt och export. Nyckeln måste tillåta inloggat innehåll för att ta
med dessa tabeller/rader. Webbläsarsession ersätter inte API-nyckeln.

## Exportformat

JSON bevarar kolumnordning, dubbla kolumnrubriker och cellvärden som strängar:

```json
{
  "schemaVersion": 1,
  "pageId": "artikel",
  "title": "Produkter",
  "table": {
    "index": 1,
    "name": "produkter",
    "columns": ["Artikelnummer", "Namn", "Pris"],
    "rows": [["A100", "Exempel", "250"]]
  }
}
```

Celler innehåller Markdown-källtext, inte HTML. Escapade avgränsare `\|`
blir `|`; pipes i inline-kod och wikilänkar hålls inom samma cell. Saknade
celler fylls med tom sträng; extra celler utanför rubrikens kolumner ignoreras,
precis som i artikelvisningen. Exporten gäller tabeller på blocknivå, inte
kodexempel, HTML-tabeller eller tabeller inuti citat/listpunkter.

CSV använder UTF-8 med BOM, semikolon och en rubrikrad. Formelliknande celler
får ett inledande apostroftecken för att behandlas som text i kalkylprogram.
Importera som UTF-8/semikolon och välj texttyp för kolumner där exempelvis
inledande nollor ska bevaras. För exakta maskinvärden används JSON.

Max 10000 datarader per tabell; API/MCP:s befintliga sidstorleksgräns gäller.
Felaktiga namngivna block eller dubbla namn ger fel vid export. Saknad eller
otillgänglig tabell ger 404 i API:t; ogiltiga parametrar ger 400.

I artikelvyn finns diskreta CSV/JSON-länkar och en kopieringsknapp under
exporterbara tabeller. Kopieringsknappen kopierar CSV-länken. Kontrollerna
visas inte vid utskrift eller i separat läs-/presentationsläge.
