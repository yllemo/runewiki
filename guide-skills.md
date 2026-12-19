# AI-chatt och skills i RuneWiki

En skill är en återanvändbar instruktion till AI-chatten. En wiki-skill är en vanlig Markdown-artikel. Den följer sidans behörigheter, historik och eventuell Git-synk.

## Skapa en veckorapport

1. Öppna **AI-chatt** och välj **Ny skill** i sidopanelen. På mobilen öppnar du panelen med menyknappen.
2. Ange sid-ID `skills:veckorapport` och välj **Öppna i editorn**. Välj ett ledigt ID. Om sidan redan finns öppnas den befintliga artikeln.
3. Anpassa mallen och spara. Byt ut referenserna i exemplet mot riktiga sid-ID:n i din wiki.

```markdown
---
skill:
  enabled: true
  description: Sammanfattar veckans beslut och nästa steg.
  include:
    - "team:veckomote"
    - "team:planering"
---

# Veckorapport

Sammanfatta veckans viktigaste beslut i högst fem punkter.
Lista nästa steg i en tabell med aktivitet, ansvarig och datum.
Ange källa för varje beslut. Skriv ”saknas” när underlaget är otydligt.
```

Den första rubriken på nivå ett ger skillen dess namn. Artikeltexten blir instruktioner. `include` är valfritt och hämtar enskilda läsbara sidor med exakt sid-ID, ett steg djupt. Du kan också lägga till underlag direkt i chatten.

## Använd en befintlig artikel

Öppna artikeln för redigering och välj **Lägg till AI-skill** eller tryck **Ctrl+Space** och sök efter **skill**. Editorn behåller brödtext och befintliga YAML-fält. Du kan också själv lägga till `skill: true` i sidans YAML. Kontrollera rubriken och läs igenom instruktionerna innan du sparar.

För att pausa en skill, sätt `enabled: false` under `skill`. Ta bort hela fältet `skill` för att återgå till en vanlig artikel. Artikeln är fortfarande läsbar enligt sina ordinarie behörigheter. Använd sidans eller mappens åtkomstinställningar för känsligt material.

## Använd chatten

Välj **Veckorapport** under **Färdiga skills** eller skriv `/skill skills:veckorapport`. Valet ersätter filerna i kontexten. Kontrollera filerna och skriv exempelvis *Vad behöver vi följa upp på måndag?* När du skickar frågan går markerade filer och konversationshistorik till den modell du har konfigurerat. Välj bara skills vars innehåll och författare du litar på.

Klicka på **Färdiga skills** för att fälla ihop eller visa listan. Webbläsaren kommer ihåg valet. Från sex skills visas ett sökfält som filtrerar på namn, beskrivning och ID. Antalet träffar visas vid rubriken.

Bokikonen **Visa artikel** öppnar sidan. Pennan **Redigera** visas om du får ändra artikeln. Efter en ändring väljer du skillen på nytt för att ladda den sparade versionen. Befintliga mappar under `skills/<namn>/SKILL.md` fungerar fortfarande och hanteras på servern.

Skriv `/` för att filtrera kommandon. Använd ↑ och ↓ för att markera ett kommando medan du skriver. Tryck Enter för att välja eller Escape för att stänga listan. Tab flyttar fokus till förslagen.

| Kommando | Funktion |
| --- | --- |
| `/help` | Visa kommandon |
| `/skills rapport` | Sök bland färdiga skills |
| `/skill Veckorapport` | Välj en skill med namn eller ID. Använd `wiki:skills:veckorapport` vid namnkrock. |
| `/recent` | Visa senast ändrade sidor |
| `/add team:planering` | Lägg till en sida i kontexten |
| `/files`, `/search beslut`, `/tag`, `/namespace` | Hitta underlag |
| `/context` | Granska och ta bort filer |
| `/clear` | Ta bort filerna. Historiken finns kvar. |
| `/settings` | Välj modell och anslutning |
| `/mm integrationskarta` | Skapa ett diagram med AI |

## Läs wiki-skills via MCP och HTTP

Använd en [personlig MCP-nyckel](readme-mcp.md). Båda gränssnitten är skrivskyddade och visar aktiva wiki-skills som nyckeln får läsa. Lokala SKILL.md-mappar och uppladdningar ingår inte.

| MCP-verktyg | HTTP med GET |
| --- | --- |
| `list_skills` med `{"namespace":"skills","limit":20,"offset":0}` | `/api/skills?namespace=skills&limit=20&offset=0` |
| `read_skill` med `{"id":"skills:veckorapport"}` | `/api/skills?id=skills%3Aveckorapport` |

Skicka nyckeln i HTTP-huvudet `Authorization: Bearer <nyckel>`. Listningen returnerar `skills` och `nextOffset`. Utelämna namespace för hela wikin. Läsanropet ger `id`, `name`, `description`, `instructions` och `references`. Varje referens kontrolleras för sig. Innehåll i `<ifAuth>` följer nyckelns inställning.
