# Målstyrning med OKR

Följ [den praktiska guiden](guide-okr.md) för ett helt kvartalsexempel,
mallar, Ctrl+Space och konvertering av befintliga artiklar.

Ett mål (Objective) är en vanlig Markdown-sida. Ett nyckelresultat
(Key Result, KR) beskriver något som går att kontrollera.

Med redigeringsrätt kan du ändra resultaten direkt på målsidan.
Kryssrutor sparas vid varje klick. För mätetal ändrar du **Utfall**
eller **Mål** och väljer **Spara** eller trycker på **Enter**.
Ändringen skrivs till Markdown och uppdaterar YAML och målets
sammanställning. Versionshistoriken följer wikins vanliga inställningar.
Från en översikt klickar du på målets titel för att öppna målsidan.

## Skapa det första målet

Öppna **Admin → OKR**, ange ett nytt sid-ID som `mal:introduktion` och
välj **Öppna mål i editorn**. Mallen föreslår innevarande kvartal och
ditt användarnamn. Filen skapas när du sparar. Om sidan redan finns
öppnas dess befintliga innehåll.

Du kan också klistra in exemplet på en tom sida eller använda redigeringsförslaget
**OKR – nytt mål** på första raden i en tom fil.

```markdown
---
okr:
  period: 2027-Q1
  team: Produkt
  owner: Alex
  status: aktiv
---

# Gör det lättare att komma igång

- [x] Minst 80 % klarar introduktionen utan hjälp

## KR: Halvera väntetiden i båda supportkanalerna

- [x] Chattens median är högst 2 minuter
- [ ] E-postens median är högst 4 timmar
```

För en befintlig sida räcker det att lägga till `okr: true` i dess
YAML-block. Period, team, ansvarig och status är valfria och anges som
enkla värden. Välj gemensamma benämningar, exempelvis `planerad`, `aktiv`
och `avslutad`. Statusen `avslutad` undantar målet från alla OKR-rapporter
och beräkningar. Knappen **Avsluta mål** sparar även `closed_at` i UTC
och `previous_status`. Den senaste YAML-summeringen behålls tills målet
öppnas igen. Under **Admin → OKR → Visa avslutade mål** visas läsbara
arkiverade artiklar utan summering.

**Öppna igen** återställer föregående status eller väljer `aktiv` om
status saknades. **Ta bort OKR från artikeln** tar bort YAML-fältet
`okr` och behåller artikelns innehåll. Båda åtgärderna finns på den
avslutade målsidan.

## Så räknar RuneWiki

Ett numeriskt resultat skrivs som `- [12/20] Intervjuer`. Utfallet
delas med målvärdet och bidrar med högst 100 %. Ett numeriskt resultat
avslutar en föregående delstegsgrupp. Målvärdet ska vara positivt.

Första synliga `#`-rubriken ger målet dess titel och uppdaterar YAML-fältet
`title`. Varje fristående kryssruta efter rubriken är ett resultat som ger
0 eller 100 procent. Under `## KR: Namn` bildar rutorna ett gemensamt resultat
fram till nästa rubrik på nivå ett eller två. En vanlig `##`-rubrik återgår
till fristående resultat. Kodblock och HTML-kommentarer räknas inte.

I exemplet är första resultatet klart och det andra halvvägs.
De väger lika, så målets framsteg är **75 %**. När du sparar uppdaterar
RuneWiki följande del av `okr` automatiskt.

```yaml
  summary:
    total: 2
    completed: 1
    progress: 75
```

Varje mätbart mål väger lika i översiktens snitt. Ett mål utan kryssrutor
visas med `progress: null` och ingår inte i snittet. Nyckelresultatens texter
ligger kvar i Markdown. Om du ändrar en fil direkt i Git eller importerar
den räknar vyerna på det aktuella innehållet. Den lagrade sammanställningen
uppdateras nästa gång sidan sparas i wikin.

## Översikt i Markdown och admin

Skriv ett uttryck på en egen rad på valfri sida.

| Urval | Markdown |
| --- | --- |
| Alla läsbara mål | `{{okr}}` |
| Jämför team under ett kvartal | `{{okr|period=2027-Q1|groupBy=team}}` |
| Följ ett team över tid | `{{okr|team=Produkt|groupBy=period}}` |
| Aktiva mål för en ansvarig | `{{okr|owner=Alex|status=aktiv}}` |
| Ett namespace | `{{okr|namespace=projekt}}` |
| Ett mål | `{{okr|id=projekt:introduktion}}` |

Filtren kombineras med OCH och matchar exakt, även stora och små bokstäver.
Under **Admin → OKR** kan du byta urval, gruppera efter period, team,
ansvarig eller status och fälla ut enskilda resultat. **Admin → Metadata**
styr om fältet `okr` erbjuds i YAML-editorn och visas i sidans metadatalista.

### Visningsparametrar

Kombinera visningsparametrar med filtren ovan i samma `{{okr}}`-block.
Utan parametrar visas sammanfattningen och alla läsbara, öppna mål
som kort i sid-ID-ordning.

| Parameter | Värden och effekt |
| --- | --- |
| `view` | `cards` (standard), `compact` för titlar och framsteg, `summary` för enbart sammanfattningen och eventuell grupptabell. |
| `summary` | `false` döljer den översta sammanfattningen i kort- och kompaktvyn. Standard är `true`. |
| `limit` | Högsta antal mål som visas. Utelämna för alla mål. `0` ger enbart sammanfattningen. |
| `offset` | Antal mål att hoppa över efter sortering. Standard är `0`. |
| `sort` | `id` (standard), `title`, `progress`, `period`, `team`, `owner` eller `status`. |
| `order` | `asc` (stigande, standard) eller `desc` (fallande). Vid sortering på framsteg hamnar mål utan mätvärden alltid sist. |
| `details` | Nyckelresultat i kortvyn kan vara `closed` (hopfällda, standard), `open` (utfällda) eller `hidden` (dolda). |
| `groupBy` | Visa en grupptabell per `period`, `team`, `owner` eller `status`. |

`{{okr|summary}}` och `{{okr|compact}}` är kortformer för motsvarande
`view`. Ange `limit` och `offset` som heltal mellan 0 och 999999.

**Snittet och grupptabellen gäller hela det filtrerade urvalet.**
Om 12 mätbara mål matchar `{{okr|team=Produkt|sort=progress|limit=3}}`
visas snittet för alla 12 följt av de tre mål som har lägst måluppfyllelse.

## MCP och HTTP-API

Anropa MCP-verktyget `list_okrs` med `{}` för en översikt eller ange filter.

```json
{"period":"2027-Q1","groupBy":"team","offset":0,"limit":25}
```

Samma fråga över HTTPS med en [personlig MCP-nyckel](readme-mcp.md) ser ut så här.

```sh
curl -H "Authorization: Bearer $RUNEWIKI_KEY" \
  'https://wiki.example.org/api/okr?period=2027-Q1&groupBy=team&offset=0&limit=25'
```

Svaret innehåller `summary` för hela urvalet, `objectives` med respektive
måls `summary` och `keyResults` samt `groups` om du anger `groupBy`.
Numeriska resultat innehåller även `current` och `target` för utfall
och mål. De räknas som ett uppnått resultat när utfallet når målet.
På resultatnivå anger `completed` och `total` antalet klara respektive
samtliga delsteg. På målnivå avser de nyckelresultat. Varje svar innehåller
normalt högst 50 mål. Ange `limit` mellan 1 och 100 och använd `nextOffset`
som nästa `offset` tills värdet är `null`. Summeringar gäller hela urvalet.

## Behörighet

Översikterna följer läsarens sid- och namespacebehörigheter.
MCP och HTTP-API använder nyckelägarens rättigheter. Lägg målets rubrik
utanför `<ifAuth>`. Den sparade YAML-sammanställningen utelämnar delsteg
inom sådana block. Inloggade läsare och nycklar med ifAuth-åtkomst kan
därför se fler resultat och ett annat snitt. Skydda hela sidan med
`require_login: true` om även mål och metadata behöver vara privata.
