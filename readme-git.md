# Git för sidor och bilder

RuneWiki sparar direkt i en beständig lokal arbetskopia. Ett separat jobb
synkar den med en Git-gren. En sparad sida syns direkt på webbservern.
Den finns i fjärrrepot först efter en lyckad synk. Sidvisningar gör inga
Git-anrop. Om nätverket ligger nere finns lokala ändringar kvar till nästa
körning. Flera ändringar mellan körningar blir en gemensam commit.

## Installation

Följ [Sätt upp Git-synk i RuneWiki](readme-git-sync.md) för att välja
ett privat repo, ordna åtkomst och schemalägga jobbet. Ge bara betrodda
administratörer skrivrättigheter till grenen. Alla med läsåtkomst kan
se privata sidor och tidigare versioner.

## Vad som synkas

Jobbet hanterar `content/**/*.md` inklusive menyer och mediefiler med
ändelser från `config/media.php` i den konfigurerade mediamappen
(normalt `images/`). Sökvägarna är desamma i repot. Övriga filer i
fjärrrepot lämnas kvar. Använd ett separat innehållsrepo för att undvika att
hämta onödig historik. Konton, wikiinställningar, kommentarer och wikins
lokala versionshistorik ingår inte. Jobbet lagrar Git-objekt, filindex och
senast synkade commit i `data/git/`, separat från källkodens Git-repo.

Första synken förenar befintliga filer på båda sidor. Vid återställning
från Git till en ny installation ska båda lokala mapparna finnas och vara
tomma, även på exempelsidor. Återanvänd inte gammal synkstatus med en
tom arbetskopia eftersom saknade filer då räknas som raderingar.

## Synkstatus i admin

Öppna **Admin → Lagring** och välj **Uppdatera status** för att se senaste
försöket, om det startades manuellt eller via CLI, och eventuella fel.
Tiderna visas i UTC. Vid fel finns tid och commit-id från den senaste
lyckade synken kvar. **Testa anslutning** visar läsåtkomst och grenens
status utan att ändra synkresultatet.

**Synka nu** använder sparade inställningar och samma lås som det schemalagda
jobbet. Vänta tills en pågående körning är klar. För stora överföringar kan
du köra `php bin/git-sync.php` från terminalen för att undvika webbserverns
tidsgräns.

## Drift och konflikter

Efter första synken jämför jobbet varje fil med den senaste gemensamma
versionen. Ensidiga ändringar och raderingar förs över. Vid olika ändringar
av samma fil stannar hela körningen före filöverföring. Spara kopior av
båda versionerna, sammanfoga dem och lägg samma resultat på båda sidor
eller återställ ena sidan till den gemensamma versionen. Kör jobbet igen.
Jobbet använder aldrig force-push. En samtidig push kan kräva en ny körning.

Kontrollera tid och fel i **Admin → Lagring**. Övervaka jobbets returkod
och sätt en tidsgräns i schemaläggaren. Bara ett jobb åt gången får köras.
Välj **Lokal mapp** för att stoppa synkningen. Lokala filer och repots
historik finns kvar. Vid byte till ett annat repo följer alla lokala sidor
och bilder med till det nya repot.
