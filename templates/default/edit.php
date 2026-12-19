<?php
/**
 * templates/default/edit.php
 * Monaco Editor med fyra IntelliSense-providers:
 *   1. YAML-frontmatter (nycklar + värden inuti ---block)
 *   2. Markdown-snippets (rubriker, block, formatering, tabeller)
 *   3. Wiki-interlinks [[...]] med befintliga sid-ID:n
 *   4. Media-embeds {{...}} med befintliga uppladdade filer
 * Klistrar man in (Ctrl+V) eller drar-och-släpper en bild laddas den upp
 * till /images (samma namespace som sidan som redigeras) och ![alt](url)
 * skrivs in vid markören.
 */
$allPagesJson  = json_encode($allPages ?? [], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
$allMediaJson  = json_encode($allMedia ?? [], JSON_UNESCAPED_UNICODE);
$mediaNsJson   = json_encode($pageId->namespace(), JSON_UNESCAPED_UNICODE);
?>
<article class="wiki-page gbg-edit">
    <?php if (!empty($error)): ?><p class="gbg-login-error" role="alert"><?= Helpers::e($error) ?> Dina ändringar finns kvar i editorn.</p><?php endif; ?>
    <h1><?= $isNew ? 'Skapa sida' : 'Redigera sida' ?>: <code><?= Helpers::e($pageId->id()) ?></code></h1>
    <form method="post" action="<?= Helpers::e($pageId->url()) ?>?do=save" id="edit-form">
        <input type="hidden" name="csrf_token" value="<?= Helpers::e(Helpers::csrfToken()) ?>">
        <div class="gbg-editor-toolbar">
            <label for="monaco-container">Innehåll (Markdown)</label>
            <div class="gbg-editor-toolbar-actions">
                <?php if (!empty($okrTemplate)): ?>
                <button type="button" id="editor-skill-btn" class="okr-editor-action" disabled><span>AI-skill</span></button>
                <button type="button" id="editor-okr-btn" class="okr-editor-action" disabled>
                    <svg aria-hidden="true" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="5"/><circle cx="12" cy="12" r="1" fill="currentColor"/></svg>
                    <span><?= !empty($defaultDraft) ? 'Mall – OKR' : 'Lägg till OKR' ?></span>
                </button>
                <?php endif; ?>
                <button type="button" id="editor-import-btn" class="gbg-btn gbg-btn-outline" disabled>Importera fil</button>
                <button type="button" id="editor-fullscreen-btn" class="gbg-btn gbg-btn-outline" aria-pressed="false" disabled>Helskärm</button>
                <span id="media-upload-status" class="gbg-upload-inline-status" aria-live="polite"></span>
                <button type="button" id="media-upload-btn" class="gbg-btn gbg-btn-outline">Ladda upp bild</button>
                <input type="file" id="media-upload-file" accept=".png,.jpg,.jpeg,.gif,.webp,.svg" multiple hidden>
                <button type="button" id="media-picker-btn" class="gbg-btn gbg-btn-outline">🖼 Bläddra i media</button>
                <button type="submit" class="gbg-btn gbg-btn-primary">Spara</button>
            </div>
        </div>
        <textarea id="body" name="body" style="display:none"><?= Helpers::e($body) ?></textarea>
        <div id="monaco-container" class="gbg-monaco-container"></div>

        <div class="gbg-edit-actions">
            <button type="submit" class="gbg-btn gbg-btn-primary">Spara</button>
            <a class="gbg-btn gbg-btn-outline" href="<?= Helpers::e($pageId->url()) ?>">Avbryt</a>
            <?php if (!$isNew): ?><button type="submit" form="page-delete-form" class="gbg-btn gbg-btn-delete-subtle">Ta bort sidan</button><?php endif; ?>
            <span class="gbg-hint">
                <code>[[sida]]</code> wiki-länk &mdash;
                <code>[[wp&gt;Artikel]]</code> interwiki &mdash;
                <code>{{ns:bild.png}}</code> media &mdash;
                dra och släpp eller tryck <kbd>Ctrl+V</kbd> med en bild i urklipp för att ladda upp och infoga <code>![beskrivning](bildadress)</code> &mdash;
                Tryck <kbd>Ctrl+Space</kbd> för förslag
            </span>
        </div>
    </form>
    <?php if (!$isNew): ?>
    <form id="page-delete-form" method="post" action="<?= Helpers::e($pageId->url()) ?>?do=delete" onsubmit="return confirm('Ta bort sidan? Innehållet och osparade ändringar försvinner.');">
        <input type="hidden" name="csrf_token" value="<?= Helpers::e(Helpers::csrfToken()) ?>">
    </form>
    <?php endif; ?>
</article>

<dialog id="editor-import-dialog" class="gbg-import-dialog" aria-labelledby="editor-import-heading">
    <button type="button" id="editor-import-close" class="gbg-btn gbg-btn-outline" aria-label="Stäng import" style="float:right">✕</button>
    <h2 id="editor-import-heading">Importera till Markdown</h2>
    <p>Välj Markdown, text, HTML, Word (.docx) eller PDF, högst 25 MB. Filen konverteras i din webbläsare. Granska resultatet innan du infogar det.</p>
    <input type="file" id="editor-import-file" accept=".md,.markdown,.txt,.html,.htm,.docx,.pdf" aria-label="Fil att importera">
    <p id="editor-import-status" role="status" aria-live="polite"></p>
    <label for="editor-import-preview">Markdown att infoga</label>
    <textarea id="editor-import-preview" rows="14" spellcheck="false"></textarea>
    <div class="gbg-editor-toolbar-actions">
        <button type="button" id="editor-import-insert" class="gbg-btn gbg-btn-primary" disabled>Infoga vid markören</button>
        <button type="button" id="editor-import-replace" class="gbg-btn gbg-btn-outline" disabled>Ersätt hela innehållet</button>
    </div>
    <p class="gbg-hint">Word-bilder importeras inte. PDF läses som text; tabeller och spalter kan behöva justeras. Skannade PDF:er kräver OCR. Ändringen kan ångras med Ctrl+Z och sparas först när du väljer Spara.</p>
</dialog>
<script src="<?= Helpers::e($assetUrl('js/editor-tools.js')) ?>"></script>
<script src="<?= Helpers::e($assetUrl('js/editor-okr.js')) ?>"></script>
<?php $svgNamespace = $pageId->namespace(); include __DIR__ . '/svg-editor.php'; ?>

<script>
window.WIKI_PAGES     = <?= $allPagesJson ?>;
window.WIKI_MEDIA     = <?= $allMediaJson ?>;
window.WIKI_MEDIA_NS  = <?= $mediaNsJson ?>;
</script>
<script src="https://cdn.jsdelivr.net/npm/monaco-editor@0.52.0/min/vs/loader.js"></script>
<script>
(function () {
    var container = document.getElementById('monaco-container');
    var bodyField  = document.getElementById('body');
    var form       = document.getElementById('edit-form');
    if (!container || !bodyField) return;

    var allPages = window.WIKI_PAGES || [];
    var allMedia = window.WIKI_MEDIA || [];
    var mediaNs  = window.WIKI_MEDIA_NS || '';

    function getTheme() {
        return document.documentElement.getAttribute('data-theme') === 'dark' ? 'vs-dark' : 'vs';
    }

    require.config({ paths: { vs: 'https://cdn.jsdelivr.net/npm/monaco-editor@0.52.0/min/vs' } });

    require(['vs/editor/editor.main'], function () {

        // ── Editor ──────────────────────────────────────────────────────
        var editor = monaco.editor.create(container, {
            value: bodyField.value,
            language: 'markdown',
            theme: getTheme(),
            wordWrap: 'on',
            minimap: { enabled: false },
            lineNumbers: 'on',
            scrollBeyondLastLine: false,
            automaticLayout: true,
            fontSize: 14,
            fontFamily: "'Cascadia Code', 'Fira Code', 'Courier New', monospace",
            // Inga automatiska förslag medan man skriver löpande text — bara
            // på Ctrl+Space (manuellt) eller när wiki-länk-providern nedan
            // triggas av "[[" (se dess egna triggerCharacters). Annars poppar
            // hela snippet-menyn upp för varje mellanslag/bindestreck/etc.
            quickSuggestions: false,
        });

        var Snippet = monaco.languages.CompletionItemInsertTextRule.InsertAsSnippet;
        window.WikiEditorTools(editor);
        window.WikiOkrEditor(editor, <?= json_encode($skillTemplate ?? null, JSON_HEX_TAG | JSON_HEX_AMP) ?>, <?= !empty($defaultDraft) ? 'true' : 'false' ?>, 'skill');
        window.WikiOkrEditor(editor, <?= json_encode($okrTemplate ?? null, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>, <?= !empty($defaultDraft) ? 'true' : 'false' ?>);
        window.WikiSvgEditor.bindEditor(editor);
        var Kind    = monaco.languages.CompletionItemKind;

        // ── Helpers ─────────────────────────────────────────────────────

        /** Text från radstart till markören. */
        function lineBefore(model, pos) {
            return model.getLineContent(pos.lineNumber).substring(0, pos.column - 1);
        }

        /** Är markören inuti ---frontmatter---blocket längst upp? */
        function inFrontmatter(model, pos) {
            if (model.getLineContent(1).trim() !== '---') return false;
            for (var i = 2; i < pos.lineNumber; i++) {
                if (model.getLineContent(i).trim() === '---') return false;
            }
            return pos.lineNumber > 1;
        }

        // Fortsätt listor med Enter, men låt Monaco hantera förslag/snippets.
        var continueList = editor.createContextKey('wikiContinueList', false);
        function listAtCursor() {
            var model = editor.getModel();
            var selections = editor.getSelections();
            if (!model || !selections || selections.length !== 1 || !selections[0].isEmpty()) return null;
            var pos = editor.getPosition();
            var line = model.getLineContent(pos.lineNumber);
            var match = line.match(/^([ \t]*)([-+*])([ \t]+)(?:\[([ xX])\]([ \t]+|$))?/);
            if (!match || pos.column <= match[0].length || inFrontmatter(model, pos)) return null;
            // Listliknande text i fenced code (även Mermaid) ska lämnas orörd.
            var fence = null;
            for (var i = 1; i < pos.lineNumber; i++) {
                var codeLine = model.getLineContent(i);
                var marker = codeLine.match(/^\s*(`{3,}|~{3,})(.*)$/);
                if (!marker) continue;
                if (!fence) {
                    fence = marker[1];
                } else if (marker[1][0] === fence[0] && marker[1].length >= fence.length && !marker[2].trim()) {
                    fence = null;
                }
            }
            if (fence || /^\s*(?:\*\s*){3,}$/.test(line) || /^\s*(?:-\s*){3,}$/.test(line)) return null;
            return { pos: pos, line: line, match: match };
        }
        function updateListContext() {
            continueList.set(!!listAtCursor());
        }
        editor.onDidChangeCursorSelection(updateListContext);
        editor.onDidChangeModelContent(updateListContext);
        updateListContext();
        editor.addCommand(monaco.KeyCode.Enter, function () {
            var item = listAtCursor();
            if (!item) {
                editor.trigger('keyboard', 'type', { text: '\n' });
                return;
            }
            var pos = item.pos;
            var match = item.match;
            var empty = !item.line.substring(match[0].length).trim();
            var prefix = match[1] + match[2] + ' ' + (match[4] !== undefined ? '[ ] ' : '');
            var range = empty
                ? new monaco.Range(pos.lineNumber, 1, pos.lineNumber, item.line.length + 1)
                : new monaco.Range(pos.lineNumber, pos.column, pos.lineNumber, pos.column);
            editor.pushUndoStop();
            editor.executeEdits('continue-list', [{ range: range, text: empty ? match[1] : '\n' + prefix }], [
                new monaco.Selection(
                    empty ? pos.lineNumber : pos.lineNumber + 1, (empty ? match[1].length : prefix.length) + 1,
                    empty ? pos.lineNumber : pos.lineNumber + 1, (empty ? match[1].length : prefix.length) + 1
                ),
            ]);
            editor.pushUndoStop();
            editor.revealPositionInCenterIfOutsideViewport(editor.getPosition());
        }, 'editorTextFocus && wikiContinueList && !suggestWidgetVisible && !inSnippetMode && !editorReadonly');

        /** Nycklar som redan finns i frontmatter (för att undvika dubletter). */
        function existingFmKeys(model) {
            var keys = [];
            for (var i = 2; i <= model.getLineCount(); i++) {
                var line = model.getLineContent(i);
                if (line.trim() === '---') break;
                var m = line.match(/^(\w+)\s*:/);
                if (m) keys.push(m[1]);
            }
            return keys;
        }

        /** Är markören inuti [[... eller {{...? */
        function inWikiLink(model, pos) {
            var before = lineBefore(model, pos);
            return /\[\[([^\][]*)$/.test(before) || /\{\{([^{}|]*)$/.test(before);
        }

        /**
         * Ersättningsintervall: från senaste icke-blanksteg tillbaka till markören.
         * Gör att snippet-insättning ersätter det som användaren nyss skrivit.
         */
        function tokenRange(model, pos) {
            var before = lineBefore(model, pos);
            var m = before.match(/(\S+)$/);
            return {
                startLineNumber: pos.lineNumber, endLineNumber: pos.lineNumber,
                startColumn: m ? pos.column - m[1].length : pos.column,
                endColumn: pos.column,
            };
        }

        /** Konverterar snippet-text till läsbar förhandsvisning för tooltip. */
        function preview(text) {
            return text
                .replace(/\$\{\d+\|([^,|]+)[^}]*\}/g, '$1')
                .replace(/\$\{\d+:([^}]*)\}/g, '$1')
                .replace(/\$\{\d+\}/g, '…')
                .replace(/\$\d+/g, '');
        }

        // ── Provider 1: YAML-frontmatter ────────────────────────────────

        var FM_KEYS = <?= json_encode(Metadata::snippets($metadataSettings ?? Metadata::settings(dirname(__DIR__, 2))), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;

        var FM_VALUES = {
            status: ['draft', 'stable', 'deprecated', 'Publicerad', 'Utkast', 'Arkiverad'],
            type: ['Reference', 'Playbook', 'API Endpoint', 'Metric', 'Attested Computation'],
            draft:  ['false', 'true'],
        };

        monaco.languages.registerCompletionItemProvider('markdown', {
            provideCompletionItems: function (model, pos) {
                if (!inFrontmatter(model, pos)) return { suggestions: [] };

                var before = lineBefore(model, pos);

                // Root-field snippets must not create misplaced keys inside OKF mappings.
                if (/^\s/.test(before)) return { suggestions: [] };

                // Värdeförslag: "nyckel: del"
                var vCtx = before.match(/^(\w+)\s*:\s*(\S*)$/);
                if (vCtx && FM_VALUES[vCtx[1]] && FM_KEYS.some(function (field) { return field.key === vCtx[1]; })) {
                    var partial = vCtx[2];
                    var range = {
                        startLineNumber: pos.lineNumber, endLineNumber: pos.lineNumber,
                        startColumn: pos.column - partial.length, endColumn: pos.column,
                    };
                    return {
                        suggestions: FM_VALUES[vCtx[1]].map(function (v) {
                            return { label: v, kind: Kind.Value, insertText: v, range: range };
                        })
                    };
                }

                // Nyckelförslag (undvik dubletter)
                var range   = tokenRange(model, pos);
                var current = existingFmKeys(model);
                return {
                    suggestions: FM_KEYS
                        .filter(function (k) { return current.indexOf(k.key) === -1; })
                        .map(function (k) {
                            return {
                                label: k.key,
                                kind: Kind.Property,
                                insertText: k.text,
                                insertTextRules: k.snip ? Snippet : undefined,
                                detail: k.detail,
                                documentation: { value: '`' + preview(k.text) + '`' },
                                sortText: '0' + k.key,
                                range: range,
                            };
                        })
                };
            },
        });

        // ── Provider 2: Wiki-interlinks [[...]] ─────────────────────────

        monaco.languages.registerCompletionItemProvider('markdown', {
            // Öppnar automatiskt bara på "[" (dvs. när man skriver "[["
            // — provideCompletionItems nedan returnerar ändå inga förslag
            // förrän det verkligen är en dubbel hakparentes). Widgeten
            // fortsätter sedan uppdatera sig live medan man skriver vidare
            // (t.ex. efter ":"), oavsett triggerCharacters.
            triggerCharacters: ['['],
            provideCompletionItems: function (model, pos) {
                var before = lineBefore(model, pos);
                var match  = before.match(/\[\[([^\][]*)$/);
                if (!match) return { suggestions: [] };

                var partial = match[1];

                // Editorn auto-stänger hakparenteser — när man skriver "[["
                // har den redan lagt till "]]" direkt efter markören. Vår
                // egen insertText nedan lägger själv till "]]", så utan att
                // utöka ersättningsintervallet hit skulle den autostängda
                // "]]" bli kvar OCH vår egen läggas till, vilket ger fyra
                // "]" istället för två. Sträcker vi ut endColumn över den
                // redan befintliga "]]" (om den finns) ersätts den istället.
                var afterCursor = model.getLineContent(pos.lineNumber).substring(pos.column - 1);
                var extraClose  = afterCursor.match(/^\]{1,2}/);
                var endColumn   = pos.column + (extraClose ? extraClose[0].length : 0);

                var range = {
                    startLineNumber: pos.lineNumber, endLineNumber: pos.lineNumber,
                    startColumn: pos.column - partial.length, endColumn: endColumn,
                };
                var lower = partial.toLowerCase();

                return {
                    suggestions: allPages
                        .filter(function (p) { return (p.id + ' ' + p.title).toLowerCase().indexOf(lower) !== -1; })
                        .map(function (page) {
                            // Dessa tecken avslutar annars wikilänkens syntax.
                            var title = page.title.replace(/[&|\[\]{}\\`]/g, function (ch) { return '&#' + ch.charCodeAt(0) + ';'; });
                            return {
                                label: page.id,
                                filterText: page.id + ' ' + page.title,
                                kind: Kind.File,
                                insertText: page.id + '|' + title + ']]',
                                range: range,
                                detail: page.title,
                                documentation: { value: '`[[' + page.id + '|' + title + ']]`' },
                                sortText: (page.id.toLowerCase().startsWith(lower) ? '0' : '1') + page.id,
                            };
                        })
                };
            },
        });

        // ── Provider 3: Media-embeds {{...}} ─────────────────────────────

        monaco.languages.registerCompletionItemProvider('markdown', {
            // Samma mönster som wiki-interlink-providern ovan, fast för "{{"
            // och befintliga uppladdade mediefiler istället för sidor.
            triggerCharacters: ['{'],
            provideCompletionItems: function (model, pos) {
                var before = lineBefore(model, pos);
                var match  = before.match(/\{\{([^{}|]*)$/);
                if (!match) return { suggestions: [] };

                var partial = match[1];

                // Samma logik som för [[...]]: ersätt en redan autostängd
                // "}}" istället för att lägga till en egen ovanpå den.
                var afterCursor = model.getLineContent(pos.lineNumber).substring(pos.column - 1);
                var extraClose  = afterCursor.match(/^\}{1,2}/);
                var endColumn   = pos.column + (extraClose ? extraClose[0].length : 0);

                var range = {
                    startLineNumber: pos.lineNumber, endLineNumber: pos.lineNumber,
                    startColumn: pos.column - partial.length, endColumn: endColumn,
                };
                var lower = partial.toLowerCase();

                return {
                    suggestions: allMedia
                        .filter(function (m) { return m.toLowerCase().indexOf(lower) !== -1; })
                        .map(function (media) {
                            return {
                                label: media,
                                kind: Kind.File,
                                insertText: media + '}}',
                                range: range,
                                detail: 'Media',
                                documentation: { value: '`{{' + media + '}}`' },
                                sortText: (media.toLowerCase().startsWith(lower) ? '0' : '1') + media,
                            };
                        })
                };
            },
        });

        // ── Provider 4: Markdown-snippets ───────────────────────────────

        var MD = [
            { label: 'Tabell – namngiven export', ins: ':::table ${1:produkter}\n| Artikelnummer | Namn | Pris |\n| --- | --- | --- |\n| A100 | Exempel | 250 |\n:::\n${0}', detail: 'Namngiven tabell för CSV/JSON via ?do=table&table=produkter&format=csv och MCP/API' },
            { label: 'Taxonomi – vy och metadata', ins: ':::taxonomi ${1:Ämnesområden} | view=${2|tree,collapsible,horizontal,cards,table,radial,treemap,icicle|}\n- Teknik {#teknik synonyms="IT;Teknologi" description="Tekniska ämnesområden"}\n  - Programvara {#programvara synonyms="Mjukvara;Software" description="Program och applikationer"}\n:::\n${0}', detail: 'Välj vy, synonymer och beskrivning; metadata följer med i exporten' },
            { label: 'Taxonomi – radiell kunskapskarta', ins: ':::taxonomi Kunskapsområden | view=radial\n- Teknik {#tech}\n  - Utveckling {#dev synonyms="Programmering;Kod"}\n  - Infrastruktur {#infra}\n- Verksamhet {#business}\n  - Processer {#process}\n  - Organisation {#org}\n:::\n${0}', detail: 'Radiellt träd med kopplingar; kan öppnas i helskärm' },
            { label: 'Taxonomi – mosaik över tjänster', ins: ':::taxonomi Tjänstekatalog | view=treemap\n- IT-tjänster {#it description="Digitala tjänster"}\n  - Arbetsplats {#workplace}\n    - Dator {#computer}\n    - Telefoni {#phone}\n  - Plattform {#platform}\n    - Databas {#database}\n- Stödtjänster {#support}\n  - HR {#hr}\n  - Ekonomi {#finance}\n:::\n${0}', detail: 'Mosaik med nästlade rutor; storlek motsvarar antal lövbegrepp' },
            { label: 'Taxonomi – nivådiagram', ins: ':::taxonomi Informationsstruktur | view=icicle\n- Information {#information}\n  - Styrande {#governance}\n    - Policy {#policy}\n    - Riktlinje {#guideline}\n  - Stödjande {#guidance}\n    - Guide {#guide}\n    - Mall {#template}\n:::\n${0}', detail: 'Hierarkin visas i horisontella nivåer' },
            { label: 'Taxonomi – begreppsträd', ins: ':::taxonomi ${1:Ämnesområden}\n- ${2:Teknik} {#teknik}\n  - ${3:Programvara} {#programvara}\n  - Infrastruktur {#infrastruktur}\n:::\n${0}', detail: 'Taxonomiträd för visning och MCP/API-export. Två blanksteg per nivå.' },
            { label: 'YAML – taxonomi', ins: 'taxonomy: true', detail: 'Markera artikeln som taxonomi i befintlig YAML-frontmatter' },
            { label: 'OKR – nyckelresultat (ja/nej)', ins: '- [ ] ${1:Nyckelresultat}', detail: 'Markera med [x] när resultatet är uppnått' },
            { label: 'OKR – mätetal (utfall/mål)', ins: '- [${1:0}/${2:20}] ${3:Antal genomförda intervjuer}', detail: 'Exempel: [12/20] ger 60 %' },
            { label: 'OKR – nyckelresultat med delsteg', ins: '## KR: ${1:Nyckelresultat}\n- [ ] ${2:Första delsteget}\n- [ ] ${3:Andra delsteget}', detail: 'Kryssrutorna ger tillsammans ett resultat' },
            { label: 'OKR – översikt', ins: '{{okr}}', detail: 'Alla läsbara mål. Filtrera med {{okr|period=2027-Q1|team=Produkt}}' },
            { label: 'OKR – endast sammanfattning', ins: '{{okr|view=summary}}', detail: 'Samlat resultat utan målkort. Lägg till |groupBy=team för en grupptabell.' },
            { label: 'OKR – kompakt lista', ins: '{{okr|view=compact|summary=false|limit=${1:5}|sort=${2|progress,title,period,owner,team,status,id|}|order=${3|asc,desc|}}}', detail: 'Visa ett urval med titel och procent. Lägst måluppfyllelse först som standard i exemplet.' },
            { label: 'OKR – målkort med urval', ins: '{{okr|limit=${1:3}|details=${2|open,closed,hidden|}}}', detail: 'Välj antal mål och hur nyckelresultaten visas.' },
            { label: 'Button – länkknapp', ins: '{{button:${1:https://example.com}|${2:Öppna sidan}|${3|blue,green,red,purple,gray|}}}${0}', detail: 'Knapp i vald färg, öppnas i ny flik. Intern länk: /namespace/sida' },
            { label: 'iframe inbäddad sida', ins: '{{iframe:${1:https://example.com}|${2:Sidans titel}|${3:600}}}\n${0}', detail: 'Inbäddad sida med höjd i pixlar och länk till ny flik' },
            // Rubriker
            { label: '# H1',               ins: '# ${1:Rubrik}',                                                     detail: 'Rubrik nivå 1' },
            { label: '## H2',              ins: '## ${1:Rubrik}',                                                    detail: 'Rubrik nivå 2' },
            { label: '### H3',             ins: '### ${1:Rubrik}',                                                   detail: 'Rubrik nivå 3' },
            { label: '#### H4',            ins: '#### ${1:Rubrik}',                                                  detail: 'Rubrik nivå 4' },
            // Inline-formatering
            { label: '**fet**',            ins: '**${1:text}**',                                                     detail: 'Fet text' },
            { label: '*kursiv*',           ins: '*${1:text}*',                                                       detail: 'Kursiv text' },
            { label: '`inlinekod`',        ins: '`${1:kod}`',                                                        detail: 'Inlinekod' },
            // Block
            { label: 'HTML-kommentar', ins: '<!--\n${1:Stödanteckning}\n-->\n${0}', detail: 'Kommentar som bara syns i Markdown-källan' },
            { label: 'ifAuth — bara för inloggade', ins: '<ifAuth>\n${1:Innehåll för inloggade}\n</ifAuth>\n${0}', detail: 'Visar Markdown-innehållet bara för inloggade användare' },
            { label: '```kodblock',        ins: '```${1:language}\n${2:kod}\n```',                                  detail: 'Kodblock med språkval' },
            { label: '> citat',            ins: '> ${1:text}',                                                       detail: 'Blockcitat' },
            { label: '---',                ins: '\n---\n',                                                            detail: 'Horisontell linje' },
            // Listor
            { label: '- lista',            ins: '- ${1:objekt}',                                                     detail: 'Oordnad lista' },
            { label: '1. numrerad',        ins: '1. ${1:objekt}',                                                    detail: 'Ordnad lista' },
            { label: '- [ ] uppgift',      ins: '- [ ] ${1:uppgift}',                                               detail: 'Checklista' },
            // Länkar och media
            { label: '[länk](url)',        ins: '[${1:text}](${2:https://})',                                        detail: 'Extern Markdown-länk' },
            { label: '![bild](url)',       ins: '![${1:alt-text}](${2:url})',                                        detail: 'Extern bild (Markdown)' },
            // Wiki-syntax
            { label: '[[wiki-länk]]',      ins: '[[${1:namespace:sida}]]',                                           detail: 'Wiki-intern länk' },
            { label: '[[länk|etikett]]',   ins: '[[${1:namespace:sida}|${2:Etikett}]]',                             detail: 'Wiki-länk med etikett' },
            { label: '[[wp>Wikipedia]]',   ins: '[[wp>${1:Artikel}]]',                                               detail: 'Wikipedia interwiki' },
            { label: '{{media}}',          ins: '{{${1:namespace:fil.png}}}',                                        detail: 'Media-embed (bild/fil)' },
            { label: '{{media|alt}}',      ins: '{{${1:namespace:fil.png}|${2:alt-text}}}',                         detail: 'Media-embed med alt-text' },
            { label: '{{bild?bredd}}',     ins: '{{${1:namespace:bild.png}?${2:300}|${3:Beskrivning}}}', detail: 'Bild med bredd i pixlar' },
            { label: 'Sidor med tagg – visningsläge', ins: '{{tag-[${1:projekt}]#${2:10}|${3|list,numbered,compact,cards|}}}\n${0}', detail: 'Punktlista, numrerad lista, kompakta länkar eller kort; lägg till |noheading vid behov' },
            { label: 'Senast ändrat – visningsläge', ins: '{{recent#${1:10}|${2|list,numbered,compact,cards|}}}\n${0}', detail: 'Välj listans layout; lägg till |noheading vid behov' },
            { label: 'Sidor med tagg', ins: '{{tag-[${1:projekt}]#${2:10}}}\n${0}', detail: 'Lista sidor med en viss tagg (1–100)' },
            { label: 'Senast ändrat utan rubrik', ins: '{{recent#${1:10}|noheading}}\n${0}', detail: 'Lista utan synlig rubrik' },
            { label: 'Senast ändrat', ins: '{{recent#${1:10}}}\n${0}', detail: 'Lista nyligen ändrade sidor (1–100)' },
            { label: 'SVG informationsruta', ins: '```svg\n<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 480 160" width="480" height="160">\n  <rect x="2" y="2" width="476" height="156" rx="16" fill="#e8f4fc" stroke="#0077bc"/>\n  <text x="24" y="85" font-family="sans-serif" font-size="26">${1:Rubrik}</text>\n</svg>\n```\n${0}', detail: 'SVG-bild direkt i Markdown' },
            { label: 'SVG ikon', ins: '```svg\n<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64" width="128" height="128">\n  <circle cx="32" cy="32" r="28" fill="${1:#0077bc}"/>\n  <path d="M18 32 L28 42 L46 22" fill="none" stroke="#fff" stroke-width="5"/>\n</svg>\n```\n${0}', detail: 'SVG-ikon med färgval' },
            { label: '{{bild?breddxhöjd}}', ins: '{{${1:namespace:bild.png}?${2:300}x${3:200}|${4:Beskrivning}}}', detail: 'Bild inom angiven bredd och höjd' },
            // Byråkrazy: formulär på sidan och formulär som skapar en sida från mall.
            { label: 'Byråkrazy: lägg till på sidan',
              ins: '<form>\naction pagemod . add_down\nfieldset "Nytt objekt"\ntextbox "Item"\nfieldset ""\nsubmit "Lägg till"\n</form>\n\n<pagemod add_down output_after>\n* @@Item@@\n</pagemod>\n${0}',
              detail: 'Formulär som lägger till en punkt på den här sidan' },
            { label: 'Byråkrazy: skapa sida från mall',
              ins: '<form>\naction template ${1:mallar:artikel} artiklar:@@Rubrik@@\nfieldset "Ny artikel"\ntextbox "Rubrik"\ntextarea "Text"\nhidden "Taggar" "${2:wiki, nyhet}"\nfieldset ""\nsubmit "Skapa sida"\n</form>\n${0}',
              detail: 'Skapar en ny sida från en mall med @@Rubrik@@, @@Text@@ och @@Taggar@@' },
            // Tabell
            { label: 'tabell',             ins: '| ${1:Kolumn 1} | ${2:Kolumn 2} |\n|---|---|\n| ${3:cell} | ${4:cell} |', detail: 'Markdown-tabell (2×2)' },
            // Frontmatter-startblock
            { label: 'yaml frontmatter OKF', ins: <?= json_encode(Metadata::frontmatterSnippet($metadataSettings ?? Metadata::settings(dirname(__DIR__, 2))), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>, detail: 'OKF-frontmatter enligt valda metadatafält i admin', frontmatter: true },
            { label: 'mermaid flödesschema', ins: '```mermaid\nflowchart LR\n    A[${1:Start}] --> B[${2:Slut}]\n```\n${0}', detail: 'Mermaid: flödesschema' },
            { label: 'mermaid sekvensdiagram', ins: '```mermaid\nsequenceDiagram\n    participant A as ${1:Användare}\n    participant B as ${2:System}\n    A->>B: ${3:Förfrågan}\n    B-->>A: ${4:Svar}\n```\n${0}', detail: 'Mermaid: sekvensdiagram' },
            { label: 'mermaid klassdiagram', ins: '```mermaid\nclassDiagram\n    class ${1:Exempel} {\n        +String ${2:namn}\n        +${3:metod}()\n    }\n```\n${0}', detail: 'Mermaid: klassdiagram' },
        ];

        [
            ['simple', 'Enkel box'], ['info', 'Information'], ['note', 'Notering'],
            ['tip', 'Tips'], ['important', 'Viktigt'], ['warning', 'Varning'],
            ['danger', 'Fara'], ['help', 'Hjälp'], ['download', 'Nedladdning'],
            ['todo', 'Att göra'], ['success', 'Klart'], ['tldr', 'TLDR – summering'],
        ].forEach(function (box) {
            MD.push({ label: 'box ' + box[0] + ' — ' + box[1],
                ins: '::: ' + box[0] + ' ${1:' + box[1] + '}\n${2:Innehåll med **Markdown**}\n:::\n${0}',
                detail: 'Färgad Markdown-box: ' + box[1] });
        });
        MD.push({ label: 'box GitHub alert', ins: '> [!${1|NOTE,TIP,IMPORTANT,WARNING,CAUTION|}]\n> ${2:Innehåll}\n${0}', detail: 'GitHub-kompatibel informationsruta' });

        monaco.languages.registerCompletionItemProvider('markdown', {
            // Inga triggerCharacters — den här listan (rubriker, fetstil,
            // kodblock m.m.) ska bara visas när man uttryckligen ber om det
            // med Ctrl+Space, inte poppa upp för varje mellanslag/tecken
            // man skriver i löpande text.
            provideCompletionItems: function (model, pos) {
                if (inFrontmatter(model, pos)) return { suggestions: [] };
                if (inWikiLink(model, pos))    return { suggestions: [] };

                var range = tokenRange(model, pos);
                return {
                    suggestions: MD.filter(function (s) {
                        // Frontmatter belongs at the start and must not be duplicated.
                        return !s.frontmatter || (pos.lineNumber === 1 && model.getLineContent(1).trim() !== '---');
                    }).map(function (s) {
                        return {
                            label: s.label,
                            kind: Kind.Snippet,
                            insertText: s.ins,
                            insertTextRules: Snippet,
                            detail: s.detail,
                            documentation: { value: '```markdown\n' + preview(s.ins) + '\n```' },
                            range: range,
                        };
                    })
                };
            },
        });

        // ── Klistra in (Ctrl+V) eller dra-och-släpp en bild → ladda upp till
        // /images, skriv in ![alt](url) — två oberoende sätt att trigga samma
        // uppladdningsfunktion, så det ena fungerar även om det andra av
        // någon anledning inte gör det (t.ex. urklipps-behörighet i
        // webbläsaren, eller att OS/skärmdumpsverktyget inte lägger en
        // bild på urklipp som webbläsaren känner igen).

        var uploadStatusEl    = document.getElementById('media-upload-status');
        var uploadStatusTimer = null;
        /** Synlig statustext bredvid "Bläddra i media" — INTE bara alert()/console, så man ser något händer även utan devtools öppna. */
        function setUploadStatus(text, isError) {
            if (!uploadStatusEl) return;
            uploadStatusEl.textContent = text || '';
            uploadStatusEl.classList.toggle('is-error', !!isError);
            clearTimeout(uploadStatusTimer);
            if (text && !isError && !pendingUploads) {
                uploadStatusTimer = setTimeout(function () { uploadStatusEl.textContent = ''; }, 5000);
            }
        }

        var pendingUploads = 0;
        function updateUploadState(delta) {
            pendingUploads += delta;
            form.querySelectorAll('button[type="submit"]').forEach(function (button) {
                button.disabled = pendingUploads > 0;
            });
        }

        /** Upload a clipboard/drop image and insert the URL returned by the server. */
        async function uploadImageFile(file) {
            var model = editor.getModel();
            var selection = editor.getSelection();
            if (!model || !selection) return;
            var originalText = model.getValueInRange(selection);
            var placeholderText = '![Laddar upp bild…]()';
            editor.pushUndoStop();
            editor.executeEdits('image-upload', [{ range: selection, text: placeholderText }]);
            var placeholderRange = new monaco.Range(
                selection.startLineNumber, selection.startColumn,
                selection.startLineNumber, selection.startColumn + placeholderText.length
            );
            editor.setPosition({ lineNumber: placeholderRange.endLineNumber, column: placeholderRange.endColumn });
            var decorationIds = model.deltaDecorations([], [{
                range: placeholderRange,
                options: { stickiness: monaco.editor.TrackedRangeStickiness.NeverGrowsWhenTypingAtEdges },
            }]);
            editor.pushUndoStop();

            function replacePlaceholder(text) {
                if (model.isDisposed() || editor.getModel() !== model) return false;
                var liveRange = model.getDecorationRange(decorationIds[0]);
                // Never replace unrelated text if the user deleted/edited/undid the placeholder.
                if (!liveRange || model.getValueInRange(liveRange) !== placeholderText) return false;
                editor.pushUndoStop();
                editor.executeEdits('image-upload', [{ range: liveRange, text: text }]);
                editor.pushUndoStop();
                return true;
            }

            updateUploadState(1);
            setUploadStatus('Laddar upp bild…');
            try {
                var csrfInput = form.querySelector('input[name="csrf_token"]');
                var mimeExtensions = { 'image/png': 'png', 'image/jpeg': 'jpg', 'image/gif': 'gif',
                    'image/webp': 'webp', 'image/svg+xml': 'svg' };
                var ext = mimeExtensions[file.type] || (file.name || '').split('.').pop().toLowerCase();
                if (!/^(png|jpe?g|gif|webp|svg)$/.test(ext)) throw new Error('Bildformatet stöds inte. Använd PNG, JPG, GIF, WEBP eller SVG.');
                var unique = Array.from(crypto.getRandomValues(new Uint8Array(12)), function (b) {
                    return b.toString(16).padStart(2, '0');
                }).join('');
                var filename = 'bild-' + unique + '.' + ext;
                var fd = new FormData();
                fd.append('csrf_token', csrfInput ? csrfInput.value : '');
                fd.append('ajax', '1');
                fd.append('upload', file, filename);
                var uploadUrl = mediaNs
                    ? '/images/' + mediaNs.split(':').map(encodeURIComponent).join('/') + '/?do=upload'
                    : '/images/?do=upload';
                var response = await fetch(uploadUrl, {
                    method: 'POST', body: fd, credentials: 'same-origin',
                    headers: { 'Accept': 'application/json' },
                });
                var data;
                try { data = await response.json(); }
                catch (_) { throw new Error('Servern svarade inte med uppladdningsdata (HTTP ' + response.status + ').'); }
                if (!response.ok || !data.ok) throw new Error(data.error || 'Uppladdningen misslyckades.');
                if (typeof data.url !== 'string' || !data.url.startsWith('/images/')) throw new Error('Servern returnerade ingen giltig bildadress.');
                var markdown = '![Beskrivning av bilden](' + data.url.replace(/[()]/g, function (ch) {
                    return '%' + ch.charCodeAt(0).toString(16);
                }) + ')';
                var inserted = replacePlaceholder(markdown);
                if (allMedia.indexOf(data.id) === -1) allMedia.push(data.id);
                setUploadStatus(inserted ? '✓ Bild uppladdad och infogad.'
                    : 'Bilden laddades upp till ' + data.url + ', men infogningsplatsen har ändrats.', !inserted);
            } catch (err) {
                replacePlaceholder(originalText);
                setUploadStatus('Kunde inte ladda upp bilden: ' + err.message, true);
            } finally {
                if (!model.isDisposed()) model.deltaDecorations(decorationIds, []);
                updateUploadState(-1);
            }
        }

        // ── Dra-och-släpp ────────────────────────────────────────────────
        // Byggs dynamiskt (inte statisk HTML i mallen) och läggs till EFTER
        // att Monaco redan initierats — monaco.editor.create() äger sin
        // container och kan tömma/skriva över befintligt innehåll i den
        // vid start, vilket annars skulle riskera att radera ett statiskt
        // dropzone-element innan vi ens hunnit koppla in lyssnare på det.
        var dropzone = document.createElement('div');
        dropzone.id = 'media-dropzone';
        dropzone.className = 'gbg-editor-dropzone';
        dropzone.hidden = true;
        dropzone.innerHTML = '<span>📎 Släpp bilden här för att ladda upp</span>';
        container.appendChild(dropzone);

        function eventHasFiles(e) {
            return !!(e.dataTransfer && Array.prototype.indexOf.call(e.dataTransfer.types || [], 'Files') !== -1);
        }
        var dragDepth = 0;
        container.addEventListener('dragenter', function (e) {
            if (!eventHasFiles(e)) return;
            e.preventDefault();
            dragDepth++;
            dropzone.hidden = false;
        }, true);
        container.addEventListener('dragover', function (e) {
            if (!eventHasFiles(e)) return;
            e.preventDefault(); // krävs för att webbläsaren ska tillåta ett drop-event alls
            e.dataTransfer.dropEffect = 'copy';
        }, true);
        container.addEventListener('dragleave', function (e) {
            if (!eventHasFiles(e)) return;
            dragDepth = Math.max(0, dragDepth - 1);
            if (dragDepth === 0) dropzone.hidden = true;
        }, true);
        container.addEventListener('drop', function (e) {
            if (!eventHasFiles(e)) return;
            e.preventDefault();
            e.stopPropagation(); // hindra Monaco från att själv försöka hantera droppet
            dragDepth = 0;
            dropzone.hidden = true;
            var files  = Array.prototype.slice.call(e.dataTransfer.files || []);
            var images = files.filter(function (f) { return f.type && f.type.indexOf('image/') === 0; });
            console.log('[RuneWiki] Fil(er) släppta:', files.map(function (f) { return f.name + ' (' + f.type + ')'; }));
            if (!images.length) {
                setUploadStatus('✗ Släppt fil är ingen bild.', true);
                return;
            }
            images.forEach(uploadImageFile);
        }, true);

        // Capture at document level, before Monaco's container-level paste controller.
        // Text-only pastes and pastes outside this editor remain untouched.
        function pasteImages(e) {
            if (!editor.hasTextFocus() || !container.contains(e.target)) return;
            var cd = e.clipboardData;
            if (!cd) return;
            var images = Array.from(cd.files || []).filter(function (file) {
                return file.type.indexOf('image/') === 0;
            });
            if (!images.length) {
                images = Array.from(cd.items || []).filter(function (item) {
                    return item.kind === 'file' && item.type.indexOf('image/') === 0;
                }).map(function (item) { return item.getAsFile(); }).filter(Boolean);
            }
            if (!images.length) return;
            e.preventDefault();
            e.stopImmediatePropagation();
            images.forEach(uploadImageFile);
        }
        document.addEventListener('paste', pasteImages, true);
        editor.onDidDispose(function () { document.removeEventListener('paste', pasteImages, true); });

        // ── "Bläddra i media" — inbäddad bildväljare (modal) ──────────────
        // Ett mindre, centrerat dialogfönster (inte en popup/nytt fönster)
        // byggt direkt från $allMedia — visar bara bildfiler (samma
        // filändelse-lista som MediaId::isImage() i PHP). Val infogar
        // {{namespace:fil.png}} — den relativa embed-syntax Parser.php
        // löser upp till /images/... (flyttar sig alltså inte om sajten
        // byter domän). Markörens position kommer ihåg (samma sticky-
        // decoration-teknik som klistra-in-bild ovan) så infogningen
        // hamnar rätt även om man hunnit klicka någon annanstans i
        // editorn medan dialogen var öppen.
        var IMAGE_EXTENSIONS = ['png', 'jpg', 'jpeg', 'gif', 'svg', 'webp', 'avif', 'bmp', 'ico'];
        function isImageMediaId(id) {
            var m = /\.([a-z0-9]+)$/i.exec(id);
            return !!m && IMAGE_EXTENSIONS.indexOf(m[1].toLowerCase()) !== -1;
        }
        /** "ns:fil.png" -> "/images/ns/fil.png", "fil.png" -> "/images/fil.png". */
        function mediaThumbUrl(id) {
            var i = id.indexOf(':');
            if (i === -1) return '/images/' + encodeURIComponent(id);
            return '/images/' + id.slice(0, i).split(':').map(encodeURIComponent).join('/')
                + '/' + encodeURIComponent(id.slice(i + 1));
        }

        var pickerModal = document.createElement('div');
        pickerModal.className = 'gbg-media-picker-modal';
        pickerModal.hidden = true;
        pickerModal.innerHTML =
            '<div class="gbg-media-picker-dialog" role="dialog" aria-modal="true" aria-label="Välj en bild">' +
              '<div class="gbg-media-picker-header">' +
                '<input type="search" class="gbg-media-picker-search" placeholder="Sök bland bilder…" aria-label="Sök bland bilder">' +
                '<div class="gbg-media-picker-actions">' +
                '<button type="button" class="gbg-btn gbg-btn-outline" data-picker-upload>Ladda upp bild</button>' +
                '<button type="button" class="gbg-btn gbg-btn-outline" data-picker-svg>Redigera SVG</button>' +
                '</div>' +
                '<button type="button" class="gbg-media-picker-close" aria-label="Stäng">' +
                  '<svg viewBox="0 0 24 24" aria-hidden="true"><line x1="5" y1="5" x2="19" y2="19"/><line x1="19" y1="5" x2="5" y2="19"/></svg>' +
                '</button>' +
              '</div>' +
              '<div class="gbg-media-picker-grid"></div>' +
            '</div>';
        document.body.appendChild(pickerModal);

        var pickerGrid    = pickerModal.querySelector('.gbg-media-picker-grid');
        var pickerSearch  = pickerModal.querySelector('.gbg-media-picker-search');
        var pickerRangeIds = null;

        function escapeAttr(s) { return s.replace(/&/g, '&amp;').replace(/"/g, '&quot;'); }

        function renderPickerGrid(filter) {
            var lower  = (filter || '').toLowerCase();
            var images = allMedia.filter(isImageMediaId);
            var shown  = lower ? images.filter(function (id) { return id.toLowerCase().indexOf(lower) !== -1; }) : images;

            if (!images.length) {
                pickerGrid.innerHTML = '<p class="gbg-media-picker-empty">Inga bilder uppladdade ännu. Välj Ladda upp bild för att ladda upp och infoga en bild.</p>';
            } else if (!shown.length) {
                pickerGrid.innerHTML = '<p class="gbg-media-picker-empty">Inga bilder matchar sökningen.</p>';
            } else {
                pickerGrid.innerHTML = shown.map(function (id) {
                    return '<button type="button" class="gbg-media-picker-item" data-id="' + escapeAttr(id) + '" title="' + escapeAttr(id) + '">'
                        + '<img src="' + mediaThumbUrl(id) + '" alt="" loading="lazy">'
                        + '</button>';
                }).join('');
            }
        }

        /** "ns:skarmavbild-2024.png" -> "Skarmavbild 2024" — en rimlig startpunkt för alt-texten. */
        function altTextFromId(id) {
            var filename = id.indexOf(':') === -1 ? id : id.slice(id.lastIndexOf(':') + 1);
            var base = filename.replace(/\.[a-z0-9]+$/i, '').replace(/[_-]+/g, ' ').trim();
            return base ? base.charAt(0).toUpperCase() + base.slice(1) : 'bild';
        }

        function insertMediaId(id) {
            var model = editor.getModel();
            var range = (pickerRangeIds && model.getDecorationRange(pickerRangeIds[0])) || editor.getSelection();

            // Alt-text skrivs alltid med — dels för tillgänglighet, dels så
            // AI:n som läser sidans innehåll (t.ex. /chat) faktiskt vet vad
            // bilden föreställer, inte bara filnamnet. Bildväljaren använder
            // wiki-syntax; urklippsuppladdningar använder ![alt](url).
            var alt  = altTextFromId(id);
            var text = '{{' + id + '|' + alt + '}}';
            editor.executeEdits('media-picker', [{ range: range, text: text }]);
            if (pickerRangeIds) { model.deltaDecorations(pickerRangeIds, []); pickerRangeIds = null; }
            pickerModal.hidden = true;
            editor.focus();

            // Markerar den infogade alt-texten direkt så man kan skriva
            // över den med en riktig beskrivning utan att behöva leta upp
            // och markera den för hand.
            var altStartCol = range.startColumn + ('{{' + id + '|').length;
            editor.setSelection(new monaco.Range(
                range.startLineNumber, altStartCol,
                range.startLineNumber, altStartCol + alt.length
            ));
        }

        function openPickerModal() {
            var selection = editor.getSelection();
            var model     = editor.getModel();
            pickerRangeIds = model.deltaDecorations(pickerRangeIds || [], [{
                range: selection,
                options: { stickiness: monaco.editor.TrackedRangeStickiness.NeverGrowsWhenTypingAtEdges },
            }]);
            pickerSearch.value = '';
            renderPickerGrid('');
            pickerModal.hidden = false;
            pickerSearch.focus();
        }

        var mediaPickerBtn = document.getElementById('media-picker-btn');
        if (mediaPickerBtn) mediaPickerBtn.addEventListener('click', openPickerModal);

        var uploadFileInput = document.getElementById('media-upload-file');
        function chooseImageFiles() {
            if (!pickerModal.hidden && pickerRangeIds) {
                var model = editor.getModel();
                var range = model.getDecorationRange(pickerRangeIds[0]);
                if (range) editor.setSelection(range);
                model.deltaDecorations(pickerRangeIds, []);
                pickerRangeIds = null;
                pickerModal.hidden = true;
            }
            uploadFileInput.value = '';
            uploadFileInput.click();
        }
        document.getElementById('media-upload-btn').addEventListener('click', chooseImageFiles);
        pickerModal.querySelector('[data-picker-upload]').addEventListener('click', chooseImageFiles);
        pickerModal.querySelector('[data-picker-svg]').addEventListener('click', function () {
            var model = editor.getModel();
            var range = pickerRangeIds && model.getDecorationRange(pickerRangeIds[0]);
            if (range) editor.setSelection(range);
            if (pickerRangeIds) model.deltaDecorations(pickerRangeIds, []);
            pickerRangeIds = null;
            pickerModal.hidden = true;
            window.WikiSvgEditor.open();
        });
        uploadFileInput.addEventListener('change', async function () {
            var files = Array.from(uploadFileInput.files || []);
            editor.focus();
            for (var file of files) await uploadImageFile(file);
            uploadFileInput.value = '';
        });

        pickerSearch.addEventListener('input', function () { renderPickerGrid(pickerSearch.value); });
        pickerModal.addEventListener('click', function (e) {
            var item = e.target.closest('.gbg-media-picker-item');
            if (item) { insertMediaId(item.dataset.id); return; }
            if (e.target === pickerModal || e.target.closest('.gbg-media-picker-close')) {
                pickerModal.hidden = true;
            }
        });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && !pickerModal.hidden) pickerModal.hidden = true;
        });

        // ── Form + tema-sync ────────────────────────────────────────────
        form.addEventListener('submit', function (e) {
            if (pendingUploads > 0) {
                e.preventDefault();
                setUploadStatus('Vänta tills bilduppladdningen är klar.');
                return;
            }
            if (!editor.getValue().trim() && !confirm('All text är borttagen. Om du sparar tas sidan bort. Fortsätt?')) { e.preventDefault(); return; }
            bodyField.value = editor.getValue();
        });

        new MutationObserver(function () {
            monaco.editor.setTheme(getTheme());
        }).observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme'] });
    });
})();
</script>
