// Share a single undoable edit between the toolbar and Monaco completions.
window.WikiOkrEditor = function (editor, template, defaultDraft, key = 'okr') {
    const label = key === 'okr' ? 'OKR' : 'AI-skill';
    if (!template) return;
    const button = document.getElementById('editor-' + key + '-btn');
    const model = editor.getModel();
    const text = () => model.getValue(monaco.editor.EndOfLinePreference.LF);
    const original = text();
    const yaml = template.split('\n---\n')[0].slice(4);
    const title = template.match(/^# .+$/m)[0];
    const command = 'runewiki.' + key + '.' + editor.getId();

    function plan(source) {
        if (!source.trim() || (defaultDraft && source === original)) return { fresh: true, value: template };
        const header = /^(\s*---[ \t]*\n)([\s\S]*?)(^---[ \t]*(?:\n|$))/m.exec(source);
        const startsYaml = /^\s*---[ \t]*(?:\n|$)/.test(source);
        if (startsYaml && (!header || header.index !== 0)) return null;
        const body = startsYaml ? source.slice(header[0].length) : source;
        if (startsYaml && new RegExp('^["\']?' + key + '["\']?\\s*:', 'm').test(header[2])) return null;
        const prefix = startsYaml ? header[1] + yaml + '\n' + header[2] + header[3] : '---\n' + yaml + '\n---\n\n';
        const hasTitle = /^ {0,3}#[ \t]+\S/m.test(body.replace(/^ {0,3}(`{3,}|~{3,})[^\n]*\n[\s\S]*?^ {0,3}\1[ \t]*$/gm, '').replace(/<!--[\s\S]*?-->/g, ''));
        return { fresh: false, value: prefix + (hasTitle ? '' : '\n' + title + '\n\n') + body };
    }

    function apply() {
        const change = plan(text());
        if (!change) return;
        editor.pushUndoStop();
        editor.executeEdits(key, [{ range: model.getFullModelRange(), text: change.value }]);
        editor.pushUndoStop();
        editor.setPosition({ lineNumber: 3, column: 3 });
        editor.revealLine(3);
        editor.focus();
    }

    function refresh() {
        const change = plan(text());
        button.hidden = !change;
        button.disabled = !change;
        button.querySelector('span').textContent = change && change.fresh ? 'Mall – ' + label : 'Lägg till ' + label;
    }
    button.addEventListener('click', apply);
    refresh();
    let timer;
    editor.onDidChangeModelContent(() => {
        clearTimeout(timer);
        timer = setTimeout(refresh, 200);
    });
    const registration = monaco.editor.registerCommand(command, apply);
    const provider = monaco.languages.registerCompletionItemProvider('markdown', {
        provideCompletionItems(current, pos) {
            if (current !== model) return { suggestions: [] };
            const change = plan(text());
            if (!change) return { suggestions: [] };
            return { suggestions: [{
                label: key === 'skill' ? (change.fresh ? 'AI-skill – ny skill' : 'AI-skill – använd artikeln i chatten') : change.fresh ? 'OKR – nytt mål' : 'OKR – gör artikeln till ett mål',
                detail: key === 'skill' ? 'Använd första rubriken som namn och artikeltexten som instruktioner.' : change.fresh ? 'Skapa mål med exempel på mätetal' : 'Behåll artikel och metadata. Lägg till OKR i YAML.',
                kind: monaco.languages.CompletionItemKind.Snippet,
                sortText: '00-' + key,
                range: new monaco.Range(pos.lineNumber, pos.column, pos.lineNumber, pos.column),
                insertText: '',
                command: { id: command, title: 'Lägg till ' + label }
            }] };
        }
    });
    editor.onDidDispose(() => { clearTimeout(timer); provider.dispose(); registration.dispose(); });
};
