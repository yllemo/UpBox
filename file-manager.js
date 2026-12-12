(() => {
    const manager = document.getElementById('fileManager');
    const status = document.getElementById('fileManagerStatus');
    const tree = document.getElementById('fileTree');
    const title = document.getElementById('activeFile');
    const save = document.getElementById('saveFile');
    const rename = document.getElementById('renameFile');
    const host = document.getElementById('codeEditor');
    const plain = document.getElementById('plainEditor');
    const languages = {
        html: 'html', htm: 'html', css: 'css', js: 'javascript', mjs: 'javascript',
        json: 'json', webmanifest: 'json', map: 'json', xml: 'xml', svg: 'xml',
        md: 'markdown', env: 'ini'
    };
    const monacoBase = 'https://cdn.jsdelivr.net/npm/monaco-editor@0.52.2/min/';
    let active;
    let editor;
    let model;
    let busy = false;
    let monacoUnavailable = false;

    async function request(action, path, fields) {
        const url = new URL('index.php', window.location.href);
        url.search = new URLSearchParams({ file_api: action, file: path });
        const options = fields ? {
            method: 'POST',
            headers: { 'X-File-Token': manager.dataset.token },
            body: new URLSearchParams(fields)
        } : {};
        const response = await fetch(url, options);
        if (!response.headers.get('Content-Type')?.includes('application/json')) {
            throw new Error('The server could not process the request.');
        }
        const result = await response.json();
        if (!response.ok) throw new Error(result.message);
        return result;
    }

    function loadMonaco() {
        return new Promise((resolve, reject) => {
            const loader = document.createElement('script');
            loader.src = monacoBase + 'vs/loader.js';
            loader.onerror = reject;
            loader.onload = () => {
                const workerScript = 'self.MonacoEnvironment = { baseUrl: ' + JSON.stringify(monacoBase) +
                    ' }; importScripts(' + JSON.stringify(monacoBase + 'vs/base/worker/workerMain.js') + ');';
                window.MonacoEnvironment = {
                    getWorkerUrl: () => 'data:text/javascript;charset=utf-8,' + encodeURIComponent(workerScript)
                };
                window.require.config({ paths: { vs: monacoBase + 'vs' } });
                window.require(['vs/editor/editor.main'], resolve, reject);
            };
            document.head.append(loader);
        });
    }

    function currentText() {
        return model ? model.getValue(window.monaco.editor.EndOfLinePreference.TextDefined, true) : plain.value;
    }

    function dirty() {
        return active?.editable && currentText() !== active.baseline;
    }

    function updateButtons() {
        save.disabled = busy || !dirty();
        rename.disabled = busy || !active || dirty();
    }

    function select(node) {
        tree.querySelector('[aria-current="true"]')?.removeAttribute('aria-current');
        node.setAttribute('aria-current', 'true');
    }

    async function fillFolder(list, path) {
        const { entries } = await request('list', path);
        const children = entries.map(({ name, folder }) => {
            const childPath = path ? path + '/' + name : name;
            const item = document.createElement('li');
            if (folder) {
                const details = document.createElement('details');
                const label = document.createElement('summary');
                const nested = document.createElement('ul');
                label.textContent = name;
                details.append(label, nested);
                details.addEventListener('toggle', async () => {
                    if (!details.open || nested.dataset.loaded) return;
                    nested.dataset.loaded = 'true';
                    try {
                        await fillFolder(nested, childPath);
                    } catch (error) {
                        delete nested.dataset.loaded;
                        status.textContent = error.message;
                    }
                });
                item.append(details);
            } else {
                const button = document.createElement('button');
                button.type = 'button';
                button.textContent = name;
                button.addEventListener('click', () => openFile(childPath, button));
                item.append(button);
            }
            return item;
        });
        list.replaceChildren(...children);
        if (!children.length) {
            const empty = document.createElement('li');
            empty.textContent = 'Empty folder';
            list.append(empty);
        }
    }

    async function openFile(path, node) {
        if (busy || (dirty() && !window.confirm('Discard unsaved changes?'))) return;
        busy = true;
        updateButtons();
        status.textContent = 'Opening file…';
        try {
            const file = await request('read', path);
            if (file.editable && !editor && !monacoUnavailable) {
                try {
                    await loadMonaco();
                    editor = window.monaco.editor.create(host, {
                        model: null, automaticLayout: true, theme: 'vs-dark',
                        ariaLabel: 'File contents', minimap: { enabled: false }
                    });
                    editor.onDidChangeModelContent(updateButtons);
                    editor.addCommand(window.monaco.KeyMod.CtrlCmd | window.monaco.KeyCode.KeyS, saveFile);
                } catch {
                    monacoUnavailable = true;
                }
            }
            if (editor) editor.setModel(null);
            model?.dispose();
            model = null;
            active = { ...file, path, node };
            title.textContent = path;
            select(node);
            host.hidden = !file.editable || !editor;
            plain.hidden = !file.editable || Boolean(editor);
            if (file.editable && editor) {
                model = window.monaco.editor.createModel(file.text, languageFor(path));
                editor.setModel(model);
                editor.focus();
            } else if (file.editable) {
                plain.value = file.text;
                plain.focus();
            }
            active.baseline = file.editable ? currentText() : '';
            status.textContent = !file.editable ? 'This file can be renamed. Editing requires a supported UTF-8 text file up to 1 MB.'
                : monacoUnavailable ? 'Monaco is unavailable. You can still edit the file as plain text.' : '';
        } catch (error) {
            status.textContent = error.message;
        } finally {
            busy = false;
            updateButtons();
        }
    }

    function languageFor(path) {
        const extension = path.split('.').pop().toLowerCase();
        return Object.hasOwn(languages, extension) ? languages[extension] : 'plaintext';
    }

    async function changeFile(action, fields, onSuccess) {
        busy = true;
        updateButtons();
        try {
            onSuccess(await request(action, active.path, fields));
            return true;
        } catch (error) {
            status.textContent = error.message;
        } finally {
            busy = false;
            updateButtons();
        }
    }

    function saveFile() {
        if (busy || !dirty()) return;
        const value = currentText();
        // URL-encoded POST fields preserve the editor's exact line endings.
        changeFile('save', { text: value, version: active.version }, ({ version }) => {
            active.version = version;
            active.baseline = value;
            status.textContent = 'Saved.';
        });
    }

    save.addEventListener('click', saveFile);
    plain.addEventListener('input', updateButtons);
    plain.addEventListener('keydown', event => {
        if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's') {
            event.preventDefault();
            saveFile();
        }
    });
    rename.addEventListener('click', async () => {
        if (busy || !active || dirty()) return;
        const previous = active.path.split('/').pop();
        const name = window.prompt('New file name', previous);
        if (!name || name === previous) return;
        const renamed = await changeFile('rename', { name }, ({ path }) => {
            const node = active.node;
            const replacement = node.cloneNode();
            replacement.textContent = name;
            replacement.addEventListener('click', () => openFile(path, replacement));
            node.replaceWith(replacement);
            active.path = path;
            active.node = replacement;
            title.textContent = path;
        });
        if (renamed) await openFile(active.path, active.node);
    });
    window.addEventListener('beforeunload', event => {
        if (dirty()) {
            event.preventDefault();
            event.returnValue = '';
        }
    });
    fillFolder(tree, '').catch(error => { status.textContent = error.message; });
})();
