// The editor: the app's files on the left, CodeMirror in the middle (one document per open tab), phpxe's syntax
// picked out on top of HTML, components from the app and its plugins to insert or complete, and a compile check on
// every save of a template, with the problem lines marked.
import { api, get, toast, qs, qsa, load, save } from './ui.js';
import { wireRun } from './run.js';

const root = qs('.ide');
if (root.dataset.running !== undefined && qs('[data-run]')) wireRun(root);
const p = root.dataset.project;
const hints = JSON.parse(root.dataset.hints || '{}');
const treeBox = qs('[data-tree]');
const host = qs('[data-code-host]');
const tabsBox = qs('[data-open-tabs]');
const saveBtn = qs('[data-save]');
const saveState = qs('[data-save-state]');
const problems = qs('[data-problems]');
const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const openKey = 'xe-developer.open:' + p;
const foldKey = 'xe-developer.folders:' + p;

// region CodeMirror

function loadScript(src) {
  return new Promise((ok, fail) => { const s = document.createElement('script'); s.src = src; s.onload = ok; s.onerror = fail; document.head.append(s); });
}
function loadStyle(href) {
  const l = document.createElement('link'); l.rel = 'stylesheet'; l.href = href; document.head.append(l);
}

loadStyle('/vendor/codemirror/codemirror.css');
loadStyle('/editor-theme.css');
await loadScript('/vendor/codemirror/codemirror.min.js');
const CM = window.CodeMirror;

const CONTROL = ['if', 'elseif', 'else', 'foreach', 'is_first', 'is_last', 'is_at', 'children', 'slot'];
const allComponents = [...new Set([...(hints.components || []), ...(hints.plugins || []).map((c) => c.name)])];
const componentRe = allComponents.length
  ? new RegExp('^</?(?:' + allComponents.map((n) => n.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')).sort((a, b) => b.length - a.length).join('|') + ')(?=[\\s>/])')
  : null;

// phpxe on top of HTML: {variables}, control tags, the app's and plugins' components, class: toggles.
CM.defineMode('phpxe', (config) => CM.overlayMode(CM.getMode(config, 'htmlmixed'), {
  token(stream) {
    if (stream.match(/^\\\{/)) return null;
    if (stream.match(/^\{\.\.\.[A-Za-z_][\w.\-]*\}/) || stream.match(/^\{[A-Za-z_][\w.\-]*(?:\[[^\]{}\s]*\])*\??\}/)) return 'phpxe-var';
    if (stream.match(new RegExp('^</?(?:' + CONTROL.join('|') + ')(?=[\\s>/])'))) return 'phpxe-flow';
    if (componentRe && stream.match(componentRe)) return 'phpxe-component';
    if (stream.match(/^class:[\w-]+(?==)/)) return 'phpxe-attr';
    stream.next();
    while (!stream.eol() && !/[{<c\\]/.test(stream.peek())) stream.next();
    return null;
  },
}));

const MODES = {
  html: 'phpxe', htm: 'phpxe', php: 'application/x-httpd-php', phtml: 'application/x-httpd-php',
  js: 'javascript', mjs: 'javascript', json: { name: 'javascript', json: true }, lock: { name: 'javascript', json: true },
  css: 'css', md: 'markdown', sh: 'shell', xml: 'xml', svg: 'xml',
};

// Completion: after "<", the app's and plugins' components and phpxe's control tags.
function completeTag(cm) {
  const cur = cm.getCursor();
  const line = cm.getLine(cur.line).slice(0, cur.ch);
  const m = /<\/?([\w-]*)$/.exec(line);
  if (!m) return null;
  const word = m[1].toLowerCase();
  const closing = line.endsWith('</' + m[1]);
  const names = [...allComponents.map((n) => ({ n, k: 'component' })), ...CONTROL.map((n) => ({ n, k: 'phpxe' }))]
    .filter(({ n }) => n.toLowerCase().includes(word))
    .sort((a, b) => (a.n.startsWith(word) ? 0 : 1) - (b.n.startsWith(word) ? 0 : 1) || a.n.localeCompare(b.n));
  return {
    list: names.map(({ n, k }) => ({
      text: closing ? n + '>' : n,
      displayText: `${n}  ·  ${k}`,
    })),
    from: CM.Pos(cur.line, cur.ch - m[1].length),
    to: cur,
  };
}

const cm = CM(host, {
  value: '',
  lineNumbers: true,
  indentUnit: 4, tabSize: 4, indentWithTabs: false,
  autoCloseTags: true,
  matchTags: { bothTags: true },
  matchBrackets: true,
  autoCloseBrackets: true,
  styleActiveLine: true,
  readOnly: 'nocursor',
  extraKeys: {
    Tab: (c) => (c.somethingSelected() ? c.indentSelection('add') : c.replaceSelection('    ', 'end')),
    'Shift-Tab': (c) => c.indentSelection('subtract'),
    'Ctrl-/': 'toggleComment', 'Cmd-/': 'toggleComment',
    'Ctrl-S': () => saveFile(), 'Cmd-S': () => saveFile(),
    'Ctrl-F': 'findPersistent', 'Cmd-F': 'findPersistent',
    'Ctrl-G': 'jumpToLine',
    'Ctrl-Space': (c) => c.showHint({ hint: completeTag, completeSingle: false }),
    'Ctrl-P': () => focusFilter(), 'Cmd-P': () => focusFilter(),
  },
});
cm.getWrapperElement().classList.add('code');
// Typing a tag name: suggest as you go.
cm.on('inputRead', (c, change) => {
  if (current && MODES[current.ext] === 'phpxe' && /^[<\w-]$/.test(change.text[0] || '') && completeTag(c)?.list.length) {
    c.showHint({ hint: completeTag, completeSingle: false });
  }
});

// endregion

// region open files (tabs)

/** path → { path, ext, doc, mtime, clean } */
const files = new Map();
let current = null;

function isDirty(f) { return f && !f.doc.isClean(f.clean); }

function renderTabs() {
  tabsBox.innerHTML = [...files.values()].map((f) => `
    <div class="tab-file${f === current ? ' active' : ''}${isDirty(f) ? ' dirty' : ''}" data-tab-file="${esc(f.path)}" title="${esc(f.path)}">
      <span>${esc(f.path.split('/').pop())}</span><button type="button" class="close" data-close-file="${esc(f.path)}" aria-label="Close">×</button>
    </div>`).join('');
  saveBtn.disabled = !isDirty(current);
  save(openKey, { files: [...files.keys()], current: current?.path || null });
}

async function openFile(path, { quiet = false } = {}) {
  if (!path) return;
  let f = files.get(path);
  if (!f) {
    let data;
    try {
      data = await get(`/api/file?p=${encodeURIComponent(p)}&f=${encodeURIComponent(path)}`);
    } catch (err) {
      if (!quiet) toast(err.message, 'error');
      return;
    }
    const mode = MODES[data.ext] ?? null;
    const doc = CM.Doc(data.content, mode);
    f = { path: data.path, ext: data.ext, doc, mtime: data.mtime, clean: doc.changeGeneration(), marks: [] };
    files.set(path, f);
  }
  show(f);
}

function show(f) {
  current = f;
  cm.swapDoc(f.doc);
  cm.setOption('readOnly', false);
  cm.setOption('autoCloseTags', ['html', 'htm', 'xml', 'svg', 'php'].includes(f.ext));
  qs('.code-empty', host)?.remove();
  qs('[data-file-name]').textContent = f.path.split('/').pop();
  qs('[data-file-path]').textContent = f.path;
  document.title = f.path.split('/').pop() + ' · ' + document.title.split(' · ').slice(-3).join(' · ');
  const url = new URL(location.href);
  url.searchParams.set('f', f.path);
  history.replaceState(null, '', url);
  saveState.textContent = '';
  markTree();
  renderTabs();
  cm.refresh();
  cm.focus();
}

function closeFile(path) {
  const f = files.get(path);
  if (!f) return;
  if (isDirty(f) && !confirm(`${path} has changes you haven't saved. Close it anyway?`)) return;
  files.delete(path);
  if (current === f) {
    const next = [...files.values()].pop();
    if (next) show(next);
    else {
      current = null;
      cm.swapDoc(CM.Doc(''));
      cm.setOption('readOnly', 'nocursor');
      qs('[data-file-name]').textContent = 'No file open';
      qs('[data-file-path]').textContent = '';
      markTree();
    }
  }
  renderTabs();
}

tabsBox.addEventListener('click', (e) => {
  const close = e.target.closest('[data-close-file]');
  if (close) { e.stopPropagation(); closeFile(close.dataset.closeFile); return; }
  const tab = e.target.closest('[data-tab-file]');
  if (tab) show(files.get(tab.dataset.tabFile));
});
tabsBox.addEventListener('auxclick', (e) => { const tab = e.target.closest('[data-tab-file]'); if (tab && e.button === 1) closeFile(tab.dataset.tabFile); });

cm.on('changes', () => { renderTabsSoon(); if (current) saveState.textContent = isDirty(current) ? 'Not saved' : ''; });
let tabsTimer = 0;
function renderTabsSoon() { clearTimeout(tabsTimer); tabsTimer = setTimeout(renderTabs, 80); }

window.addEventListener('beforeunload', (e) => {
  if ([...files.values()].some(isDirty)) { e.preventDefault(); e.returnValue = ''; }
});

// endregion

// region saving and checking

let saving = null;
async function saveFile(force = false) {
  const f = current;
  if (!f) return;
  // One save at a time: a second Ctrl+S waits for the first (its mtime is the one to send).
  if (saving) { await saving; if (f.doc.isClean(f.clean)) return; }
  saving = doSave(f, force);
  try { await saving; } finally { saving = null; }
}

async function doSave(f, force) {
  saveBtn.disabled = true;
  saveState.textContent = 'Saving…';
  const content = f.doc.getValue();
  const generation = f.doc.changeGeneration();
  try {
    const r = await api('/api/file', { p, f: f.path, content, mtime: force ? null : f.mtime });
    f.mtime = r.mtime;
    f.clean = generation;
    saveState.textContent = 'Saved';
    if (r.check) showCheck(r.check);
  } catch (err) {
    saveState.textContent = 'Not saved';
    if (err.data?.conflict) {
      if (confirm(err.message + '\n\nOK = save yours over it, Cancel = leave it.')) return doSave(f, true);
    } else {
      toast(err.message, 'error');
    }
  } finally {
    renderTabs();
  }
}

function clearMarks() {
  for (const f of files.values()) {
    for (const line of f.marks) f.doc.removeLineClass(line, 'background', 'cm-error-line');
    f.marks = [];
  }
}

function showCheck(check) {
  clearMarks();
  if (check.ok === true) {
    problems.hidden = true;
    saveState.textContent = saveState.textContent === 'Saved' ? 'Saved and built ✓' : 'Builds ✓';
    return;
  }
  if (check.ok === null) {
    saveState.textContent += saveState.textContent ? ' (not checked)' : '';
    problems.hidden = false;
    qs('[data-problems-title]').textContent = 'Not checked';
    qs('[data-problems-out]').textContent = check.out;
    return;
  }
  saveState.textContent = saveState.textContent === 'Saved' ? 'Saved, but it doesn\'t build' : 'Doesn\'t build';
  problems.hidden = false;
  qs('[data-problems-title]').textContent = check.errors.length ? `Problems (${check.errors.length})` : 'The build failed';
  const out = qs('[data-problems-out]');
  out.innerHTML = '';
  const errorsByLine = new Map(check.errors.map((e) => [e.message, e]));
  for (const line of check.out.split('\n')) {
    const e = errorsByLine.get(line.trim());
    const div = document.createElement(e ? 'button' : 'div');
    div.textContent = line;
    if (e) {
      div.type = 'button';
      div.className = 'problem-link';
      div.addEventListener('click', () => goTo(e));
    }
    out.append(div);
  }
  for (const e of check.errors) {
    const f = files.get(e.file);
    if (f && e.line > 0) {
      f.doc.addLineClass(e.line - 1, 'background', 'cm-error-line');
      f.marks.push(e.line - 1);
    }
  }
  if (check.errors[0]) goTo(check.errors[0], true);
}

async function goTo(e, onlyIfOpen = false) {
  if (onlyIfOpen && current?.path !== e.file) return;
  await openFile(e.file);
  if (current?.path === e.file && e.line > 0) {
    cm.setCursor({ line: e.line - 1, ch: Math.max(0, e.column - 1) });
    cm.scrollIntoView(null, 120);
    if (!current.marks.includes(e.line - 1)) { current.doc.addLineClass(e.line - 1, 'background', 'cm-error-line'); current.marks.push(e.line - 1); }
  }
}

saveBtn.addEventListener('click', () => saveFile());
qs('[data-check]')?.addEventListener('click', async (e) => {
  e.currentTarget.disabled = true;
  saveState.textContent = 'Checking…';
  try { saveState.textContent = ''; showCheck(await api('/api/check', { p })); } catch (err) { toast(err.message, 'error'); saveState.textContent = ''; }
  e.currentTarget.disabled = false;
});
qs('[data-problems-close]').addEventListener('click', () => { problems.hidden = true; });
document.addEventListener('keydown', (e) => {
  if (e.defaultPrevented) return;   // CodeMirror already did it
  if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') { e.preventDefault(); saveFile(); }
  if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'p') { e.preventDefault(); focusFilter(); }
});

// endregion

// region the file tree

let tree = [];
const openFolders = new Set(load(foldKey, ['pages', 'components', 'src', 'public']));
const filterIn = qs('[data-filter]');

function focusFilter() { filterIn.focus(); filterIn.select(); }

async function loadTree() {
  try { tree = (await get('/api/files?p=' + encodeURIComponent(p))).tree; } catch (err) { toast(err.message, 'error'); return; }
  renderTree();
}

const ICONS = { html: '◇', php: '⟨⟩', js: 'JS', mjs: 'JS', css: '#', json: '{}', md: '¶', png: '▣', jpg: '▣', svg: '◈', sh: '$' };

function renderTree() {
  const q = filterIn.value.trim().toLowerCase();
  const rows = [];
  const walk = (nodes, depth) => {
    for (const n of nodes) {
      if (n.dir) {
        const inside = [];
        const open = q ? true : openFolders.has(n.path);
        const before = rows.length;
        rows.push(null);
        if (open) walk(n.children, depth + 1);
        const hasMatch = rows.length > before + 1;
        if (q && !hasMatch && !n.name.toLowerCase().includes(q)) { rows.length = before; continue; }
        rows[before] = `<div class="node dir${open ? ' open' : ''}" style="--depth:${depth}" data-dir="${esc(n.path)}" role="treeitem" aria-expanded="${open}">
            <span class="twisty">${open ? '▾' : '▸'}</span><span class="node-name">${esc(n.name)}</span>
            <span class="node-acts"><button type="button" class="icon-button" data-rename="${esc(n.path)}" title="Rename">✎</button><button type="button" class="icon-button" data-delete="${esc(n.path)}" title="Delete (when empty)">🗑</button></span></div>`;
        void inside;
      } else {
        if (q && !n.path.toLowerCase().includes(q)) continue;
        rows.push(`<div class="node file${n.text ? '' : ' binary'}${current?.path === n.path ? ' active' : ''}" style="--depth:${depth}" data-open="${esc(n.path)}" data-text="${n.text ? 1 : 0}" role="treeitem" title="${esc(n.path)}">
            <span class="file-icon ext-${esc(n.ext)}">${esc(ICONS[n.ext] || '·')}</span><span class="node-name">${esc(n.name)}</span>
            <span class="node-acts"><button type="button" class="icon-button" data-rename="${esc(n.path)}" title="Rename">✎</button><button type="button" class="icon-button" data-delete="${esc(n.path)}" title="Delete">🗑</button></span></div>`);
      }
    }
  };
  walk(tree, 0);
  treeBox.innerHTML = rows.join('') || '<p class="muted small">Nothing matches.</p>';
}

function markTree() {
  qsa('.node.file', treeBox).forEach((n) => n.classList.toggle('active', n.dataset.open === current?.path));
}

treeBox.addEventListener('click', async (e) => {
  const rename = e.target.closest('[data-rename]');
  if (rename) {
    const from = rename.dataset.rename;
    const to = prompt('Rename (or move) to:', from);
    if (!to || to === from) return;
    try {
      tree = (await api('/api/files/rename', { p, from, to })).tree;
      const f = files.get(from);
      if (f) { files.delete(from); f.path = to; files.set(to, f); if (current === f) show(f); }
      renderTree();
    } catch (err) { toast(err.message, 'error'); }
    return;
  }
  const del = e.target.closest('[data-delete]');
  if (del) {
    const path = del.dataset.delete;
    if (!confirm(`Delete ${path}? It goes for good (not to the bin).`)) return;
    try {
      tree = (await api('/api/files/delete', { p, f: path })).tree;
      if (files.has(path)) { files.get(path).doc.markClean(); closeFile(path); }
      renderTree();
    } catch (err) { toast(err.message, 'error'); }
    return;
  }
  const dir = e.target.closest('[data-dir]');
  if (dir) {
    const path = dir.dataset.dir;
    openFolders.has(path) ? openFolders.delete(path) : openFolders.add(path);
    save(foldKey, [...openFolders]);
    renderTree();
    return;
  }
  const file = e.target.closest('[data-open]');
  if (file) {
    if (file.dataset.text !== '1') { toast('That isn\'t a text file the editor opens.'); return; }
    openFile(file.dataset.open);
  }
});

filterIn.addEventListener('input', renderTree);
filterIn.addEventListener('keydown', (e) => {
  if (e.key === 'Enter') { const first = qs('[data-open][data-text="1"]', treeBox); if (first) { openFile(first.dataset.open); filterIn.value = ''; renderTree(); } }
  if (e.key === 'Escape') { filterIn.value = ''; renderTree(); cm.focus(); }
});

async function newThing(folder) {
  const base = current?.path.includes('/') ? current.path.split('/').slice(0, -1).join('/') + '/' : (folder ? '' : 'components/');
  const path = prompt(folder ? 'New folder (path in the app):' : 'New file (path in the app, e.g. components/card.html):', base);
  if (!path || path.endsWith('/')) return;
  try {
    tree = (await api('/api/files/create', { p, f: path, folder })).tree;
    path.split('/').slice(0, -1).reduce((acc, part) => { const d = acc ? acc + '/' + part : part; openFolders.add(d); return d; }, '');
    if (folder) openFolders.add(path);
    save(foldKey, [...openFolders]);
    renderTree();
    if (!folder) openFile(path);
  } catch (err) { toast(err.message, 'error'); }
}
qs('[data-new-file]').addEventListener('click', () => newThing(false));
qs('[data-new-folder]').addEventListener('click', () => newThing(true));
qs('[data-refresh]').addEventListener('click', loadTree);

// endregion

// region the component palette

function renderPalette() {
  const own = (hints.components || []).map((n) => ({ n, from: 'this app' }));
  const plug = (hints.plugins || []).map((c) => ({ n: c.name, from: c.plugin }));
  const all = [...own, ...plug, ...CONTROL.map((n) => ({ n, from: 'phpxe' }))];
  const groups = {};
  for (const c of all) (groups[c.from] ||= []).push(c.n);
  qs('[data-palette]').innerHTML = Object.entries(groups).map(([from, names]) => `
    <p class="palette-group">${esc(from)}</p>
    <div class="chips">${names.map((n) => `<button type="button" class="chip${from === 'phpxe' ? ' flow' : from === 'this app' ? '' : ' plugin'}" data-insert="${esc(n)}">&lt;${esc(n)}&gt;</button>`).join('')}</div>`).join('')
    || '<p class="muted small">No components yet.</p>';
}

const SNIPPETS = {
  if: '<if cond="{x}">\n    \n</if>',
  elseif: '<elseif cond="{x}" />',
  else: '<else />',
  foreach: '<foreach collection="{items}" as="item">\n    {item}\n</foreach>',
  children: '<children />',
  slot: '<slot name="" />',
};

qs('[data-palette]').addEventListener('click', (e) => {
  const b = e.target.closest('[data-insert]');
  if (!b || !current) { if (b) toast('Open a file first.'); return; }
  const n = b.dataset.insert;
  const sel = cm.getSelection();
  const text = SNIPPETS[n] || (sel ? `<${n}>${sel}</${n}>` : `<${n}></${n}>`);
  cm.replaceSelection(text, 'around');
  const from = cm.getCursor('from');
  // Put the cursor inside the new tag.
  const inside = text.indexOf('></') >= 0 && !sel ? text.indexOf('></') + 1 : text.indexOf('{x}') >= 0 ? text.indexOf('{x}') + 1 : text.length;
  cm.setCursor(cm.posFromIndex(cm.indexFromPos(from) + inside));
  cm.focus();
});

// endregion

// The assistant changed or deleted files of this app, or asks to open one.
window.addEventListener('xe:files-changed', async (e) => {
  if (e.detail.p !== p) return;
  await loadTree();
  for (const path of e.detail.paths) {
    const f = files.get(path);
    if (!f) continue;
    if (e.detail.deleted) {
      if (!isDirty(f)) closeFile(path);
      else toast(`${path} was deleted; your unsaved copy is still open.`, 'error');
      continue;
    }
    if (isDirty(f)) { toast(`${path} was changed by the assistant: your unsaved changes are still here, and saving now would replace its version.`, 'error'); continue; }
    try {
      const data = await get(`/api/file?p=${encodeURIComponent(p)}&f=${encodeURIComponent(path)}`);
      const cursor = f === current ? cm.getCursor() : null;
      f.doc.setValue(data.content);
      f.mtime = data.mtime;
      f.clean = f.doc.changeGeneration();
      if (cursor) cm.setCursor(cursor);
    } catch (err) { toast(err.message, 'error'); }
  }
  if (e.detail.check) showCheck(e.detail.check);
  renderTabs();
});
window.addEventListener('xe:open-file', (e) => { if (e.detail.p === p) openFile(e.detail.f); });

renderPalette();
await loadTree();
const remembered = load(openKey, { files: [], current: null });
for (const path of remembered.files || []) await openFile(path, { quiet: true });
if (root.dataset.file) await openFile(root.dataset.file);
else if (remembered.current && files.has(remembered.current)) show(files.get(remembered.current));
