# Använd RuneWiki som OKR-system

Med den här guiden kan ett team planera ett kvartal, uppdatera sina mätetal
varje vecka och följa flera mål på en gemensam sida. Exemplet handlar om
att hjälpa nya kunder att komma igång.

## Läs eller skriv ut inför en avstämning

Öppna målsidan i **Läs- och exportläge**. Under rubriken ser du måluppfyllelse,
period, team och ansvarig. Nyckelresultaten visar sparade kryss, utfall och mål.
Gå tillbaka till artikeln för att uppdatera dem.

Välj **Skriv ut** eller tryck **Ctrl+P** direkt i artikeln. På en översikt
fälls nyckelresultaten ut i utskriften. Använd `{{okr|view=summary}}` om du
bara vill skriva ut sammanställningen.

I RuneWiki är ett **Objective** en sida med ett mål som första
`#`-rubrik. Ett **Key Result** är ett nyckelresultat som visar hur nära
ni är målet. Skriv ett mål per sida och samla länkar, underlag och
beslut på samma sida som resultatet.

## 1. Bestäm var målen ska ligga

Använd gärna ett gemensamt namespace, exempelvis `mal`. Ge varje mål ett
eget sid-ID med period och ämne så att ni kan behålla förra kvartalets utfall.

| Sid-ID | Användning |
| --- | --- |
| `mal:oversikt` | Teamets gemensamma översikt |
| `mal:2027-q1-kundstart` | Målet i den här guiden |
| `mal:2027-q1-support` | Ett andra mål som kan jämföras med det första |

Kom överens om hur ni skriver perioder, teamnamn och status. Filtren
matchar exakt. Använd till exempel `2027-Q1`, `Produkt` och status
`planerad`, `aktiv` eller `avslutad`.

## 2. Skapa ett nytt mål

Välj den väg som passar dig.

| Du befinner dig i | Gör så här |
| --- | --- |
| Admin | Öppna **OKR**, ange `mal:2027-q1-kundstart` och välj **Öppna mål i editorn**. |
| En sida som ännu saknas | Klicka på **Skapa OKR-mål**. |
| Editorn för en ny, orörd sida | Klicka på **Mall – OKR** eller tryck **Ctrl+Space** och välj **OKR – nytt mål**. |

Mallen föreslår innevarande kvartal, ditt användarnamn och status
`planerad`. Ändra rubriken, fyll i team och ersätt exempelresultaten.
Sidan skapas först när du väljer **Spara**. Om sid-ID:t redan används
öppnar RuneWiki det befintliga innehållet.

### Ett komplett exempel att klistra in

Ersätt innehållet på en **tom eller ny sida** med följande Markdown.
Om du vill behålla en befintlig artikel följer du steg 3 i stället.

```markdown
---
okr:
  period: 2027-Q1
  team: Produkt
  owner: Alex
  status: aktiv
---

# Hjälp nya kunder att komma igång på egen hand

Vi följer de första 20 pilotkunderna. Varje fredag kontrollerar
Alex hur många som har slutfört introduktionen utan support.

## Nyckelresultat

- [12/20] Pilotkunder som klarar introduktionen utan hjälp
- [x] Första inloggningen fungerar med skärmläsare i acceptanstestet

## KR: Nya kunder kan själva lösa de två vanligaste problemen

- [x] Testgruppen kan återställa lösenordet utan support
- [ ] Testgruppen kan byta administratör utan support

## Veckologg

2027-01-15 – 12 av 20 kunder klarade introduktionen.
Nästa vecka undersöker vi var övriga kunder fastnar.
```

Efter sparning visar sidan **70 %**. Mätetalet ger 60 %, ja/nej-resultatet
ger 100 % och det sista resultatet ger 50 %. Alla tre väger lika.
Ett av tre nyckelresultat är helt klart.

## 3. Gör en befintlig artikel till ett mål

Öppna **Redigera sida**. Klicka på **Lägg till OKR** eller tryck
**Ctrl+Space** och välj **OKR – gör artikeln till ett mål**. RuneWiki
behåller artikeltexten och befintliga metadata. Om YAML saknas lägger
editorn till ett block överst. Kontrollera rubriken och ändra period,
team och ansvarig innan du sparar. Du kan ångra infogningen med **Ctrl+Z**.

### Gör det manuellt

Har artikeln redan YAML mellan två rader med `---` lägger du till
`okr: true` på en egen rad utan indrag i det befintliga blocket. Du kan
också ange alla fält direkt. Här är ett exempel som behåller artikelns taggar.

```markdown
---
tags: [produkt, kundresa]
okr:
  period: 2027-Q1
  owner: Alex
  team: Produkt
  status: aktiv
---

# Hjälp nya kunder att komma igång på egen hand

Den befintliga artikeltexten ligger kvar här.

- [12/20] Pilotkunder som klarar introduktionen utan hjälp
```

Om artikeln saknar YAML kan du lägga följande tre rader allra överst.

```yaml
---
okr: true
---
```

Kontrollera att det finns en synlig `#`-rubrik. Vid sparning blir den
även sidans `title`. Läs igenom gamla checklistor. Alla fristående
kryssrutor efter rubriken räknas som resultat. Använd vanliga listpunkter
för mötesanteckningar eller flytta fristående att göra-listor till en
annan sida. För att sluta följa upp ett mål kan du ta bort hela
`okr`-fältet med dess indragna rader.

## 4. Lägg till mätetal med Ctrl+Space

Ställ markören på en tom rad i artikeltexten under rubriken. Tryck
**Ctrl+Space**, skriv `okr` för att filtrera och välj ett förslag.
Använd **Tab** för att flytta mellan mallens fält.

| Förslag | Exempel | Beräkning |
| --- | --- | --- |
| **OKR – mätetal (utfall/mål)** | `- [12/20] Pilotkunder` | 12 delat med 20 ger 60 %. |
| **OKR – nyckelresultat (ja/nej)** | `- [ ] Acceptanstest godkänt` | Tom ruta ger 0 %. Ändra till `[x]` för 100 %. |
| **OKR – nyckelresultat med delsteg** | `## KR: Självservice` följt av kryssrutor | En av två klara ger 50 % för hela resultatet. |
| **OKR – översikt** | `{{okr}}` | Visar läsbara mål och deras resultat. |

**Numeriska mätetal** passar när ett högre utfall är bättre. Målvärdet
ska vara större än noll. Decimaler kan ha komma eller punkt. Vid
`[22/20]` syns det faktiska utfallet, men resultatet bidrar med högst
100 % till snittet. Om lägre är bättre, använd till exempel
`- [ ] Medianväntetiden är högst två minuter` och dokumentera det
uppmätta värdet i veckologgen.

**Delsteg** hör till samma resultat fram till nästa `##`- eller
`#`-rubrik eller ett numeriskt mätetal. Skriv exempelvis
`## Övriga resultat` innan du fortsätter med fristående ja/nej-rutor.

## 5. Skapa en gemensam översikt

Öppna en vanlig artikel med sid-ID `mal:oversikt`. Skriv följande.

```markdown
# Våra mål för första kvartalet

{{okr|period=2027-Q1|view=summary|groupBy=team}}

## Aktiva mål i produktteamet

{{okr|period=2027-Q1|team=Produkt|status=aktiv|summary=false|limit=5|sort=progress}}
```

Spara och fäll ut **Visa nyckelresultat** under ett mål för att se
utfall och delsteg. Varje mätbart mål väger lika i snittet, även om
antalet nyckelresultat skiljer sig. Mål utan resultat syns men ingår
inte i snittet. Under **Admin → OKR** kan du prova olika filter och
gruppera efter team, period, ansvarig eller status.

Överst i exemplet syns kvartalets snitt och en tabell per team. Under
tabellen visas högst fem aktiva mål för Produkt med lägst måluppfyllelse
först. Ändra `limit=5` för att visa fler eller färre kort.

### Välj hur mycket som ska synas

| Jag vill visa … | Skriv på en egen rad |
| --- | --- |
| Bara sammanfattningen | `{{okr|view=summary}}` |
| Sammanfattningen och tre mål | `{{okr|limit=3}}` |
| Bara fem titlar med förloppsstaplar | `{{okr|view=compact|summary=false|limit=5}}` |
| De tre mål som kommit längst | `{{okr|sort=progress|order=desc|limit=3}}` |
| Mål 6–10 i titelordning | `{{okr|sort=title|offset=5|limit=5}}` |
| Två målkort med öppna nyckelresultat | `{{okr|limit=2|details=open}}` |

Tryck **Ctrl+Space** på en tom rad och skriv **OKR** för att välja
en färdig vy. [OKR-referensen](readme-okr.md#visningsparametrar) beskriver
alla visningsparametrar.

## 6. Följ upp varje vecka och avsluta kvartalet

1. Öppna översikten tillsammans och välj ett mål som behöver uppmärksamhet.
2. På målsidan kan den som har redigeringsrätt bocka i eller ur
   nyckelresultat och delsteg. Varje klick sparas direkt. Vänta på **Sparat**.
3. Ändra **Utfall** från 12 till 16 och låt **Mål** stå kvar på 20.
   Klicka på **Spara** vid mätetalet eller tryck **Enter**. I exemplet
   stiger målet från **70 % till 76,67 %**. RuneWiki skriver `[16/20]`
   i Markdown och räknar om `okr.summary` i YAML. Öppna editorn om du
   även vill anteckna datum, underlag och nästa beslut i veckologgen.
4. Vid kvartalsslut skriver ni en kort slutsats och väljer **Avsluta mål**
   på målsidan. Skapa en ny sida om målet ska leva vidare nästa period.

Om någon hann ändra sidan sedan du öppnade den stoppas sparningen.
Ladda om, kontrollera de nya värdena och gör din ändring igen.

## 7. Avsluta, öppna igen eller ta bort OKR

Med redigeringsrätt hittar du två åtgärder under sammanställningen.

- **Avsluta mål** sparar det faktiska resultatet, även om målet bara nådde
  70 %. Målet försvinner från översikter, grupper och snitt, även i MCP
  och HTTP-API. Artikeln finns kvar på samma adress. Välj **Admin → OKR →
  Visa avslutade mål** för att hitta den igen.
- **Ta bort OKR från artikeln** tar bort hela YAML-fältet `okr`, inklusive
  summeringen. Rubriken, texten, kryssrutorna och mätetalen finns kvar som
  Markdown. Artikeln ingår inte längre i OKR-arkivet.

Vill du återuppta ett avslutat mål öppnar du artikeln och väljer
**Öppna igen**. RuneWiki återställer tidigare status och räknar om
resultatet från sidans aktuella Markdown. Att nå 100 % stänger inte målet
automatiskt.

## Dela resultat och ställ frågor

En läsare ser de mål som läsaren har åtkomst till. För ett internt mål
kan du lägga `require_login: true` på samma nivå som `okr` i YAML.
Delsteg i `<ifAuth>` utelämnas från den lagrade publika summeringen
och räknas med för läsare med åtkomst.

Med en ansluten MCP-klient kan du exempelvis fråga *Vilka aktiva mål
har Produkt under 2027-Q1, och vilka resultat återstår?* Verktyget
`list_okrs` tar då argumenten
`{"team":"Produkt","period":"2027-Q1","status":"aktiv"}`.

För HTTP-API, autentisering, svarsfält och fler filter, se
[OKR-referensen](readme-okr.md).
