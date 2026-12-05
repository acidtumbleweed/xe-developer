// One app: run (and stop), build, doctor, Composer, plugins.
import { api, get, toast, watchJob, qs, qsa, load, save } from './ui.js';
import { loadGit } from './git.js';

const root = qs('[data-project]');
const p = root.dataset.project;
const runBtn = qs('[data-run]');
const stopBtn = qs('[data-stop]');
let runningId = root.dataset.running || '';

// region tabs

const tabs = qsa('[data-tab]');
function showTab(name) {
  tabs.forEach((t) => t.setAttribute('aria-selected', String(t.dataset.tab === name)));
  qsa('[data-panel]').forEach((panel) => { panel.hidden = panel.dataset.panel !== name; });
  save('xe-developer.tab', name);
  if (name === 'plugins') loadPlugins();
  if (name === 'git') loadGit();
}
tabs.forEach((t) => t.addEventListener('click', () => showTab(t.dataset.tab)));
showTab(tabs.some((t) => t.dataset.tab === load('xe-developer.tab', '')) ? load('xe-developer.tab', '') : 'overview');

// endregion

// region running it

function showRunning() {
  runBtn.hidden = !!runningId;
  stopBtn.hidden = !runningId;
}
showRunning();

runBtn.addEventListener('click', async () => {
  runBtn.disabled = true;
  try {
    const r = await api('/api/projects/run', { p });
    runningId = r.job;
    showRunning();
    toast('It opens in its own window: it reloads when you save files, and F12 opens the inspector.');
    watchJob(r.job, { onDone: () => { runningId = ''; showRunning(); } });
  } catch (err) {
    toast(err.message, 'error');
  } finally {
    runBtn.disabled = false;
  }
});

stopBtn.addEventListener('click', async () => {
  stopBtn.disabled = true;
  try { await api('/api/jobs/stop', { id: runningId }); } catch (err) { toast(err.message, 'error'); }
  runningId = '';
  showRunning();
  stopBtn.disabled = false;
});

if (runningId) watchJob(runningId, { onDone: () => { runningId = ''; showRunning(); } }).then(() => {});

async function job(url, body, reloadAfter = true) {
  try {
    const r = await api(url, body);
    const done = await watchJob(r.job);
    if (done?.state === 'ok' && reloadAfter) setTimeout(() => location.reload(), 600);
  } catch (err) {
    toast(err.message, 'error');
  }
}

qs('[data-build]').addEventListener('click', () => job('/api/projects/build', { p }));
qs('[data-doctor]').addEventListener('click', () => job('/api/tool/doctor', { p }, false));
qsa('[data-composer]').forEach((b) => b.addEventListener('click', () => job('/api/projects/' + b.dataset.composer, { p })));
qsa('[data-open-folder]').forEach((b) => b.addEventListener('click', () => api('/api/open-folder', { p, what: b.dataset.openFolder }).catch((err) => toast(err.message, 'error'))));
qs('[data-forget-project]').addEventListener('click', async () => {
  if (!confirm('Take this app off your list? Its folder and files stay where they are.')) return;
  await api('/api/projects/remove', { path: p });
  location.href = '/';
});

// endregion

// region plugins

let pluginsLoaded = false;
const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

async function loadPlugins(force = false) {
  if (pluginsLoaded && !force) return;
  pluginsLoaded = true;
  const installedBox = qs('[data-installed]');
  const catBox = qs('[data-catalogue]');
  let data;
  try {
    data = await get('/api/plugins?p=' + encodeURIComponent(p));
  } catch (err) {
    installedBox.innerHTML = `<p class="bad">${esc(err.message)}</p>`;
    return;
  }
  installedBox.innerHTML = data.installed.length ? data.installed.map((pl) => `
    <div class="plugin-row">
      <div class="plugin-head">
        <strong>${esc(pl.name)}</strong> <span class="tag">${esc(pl.version)}</span>
        ${pl.prefix ? `<span class="muted small">prefix <code>${esc(pl.prefix)}</code></span>` : ''}
        ${pl.direct ? `<button type="button" class="small danger-text link-button" data-remove-plugin="${esc(pl.name)}">Remove</button>` : '<span class="muted small">(brought in by another package)</span>'}
      </div>
      ${pl.description ? `<p class="muted small">${esc(pl.description)}</p>` : ''}
      <ul class="chips">${pl.components.map((c) => `<li><span class="chip plugin">&lt;${esc(c)}&gt;</span></li>`).join('') || '<li class="muted small">No components</li>'}</ul>
    </div>`).join('') : '<p class="muted">No phpxe plugins in this app yet.</p>';
  catBox.innerHTML = `<ul class="catalogue">${data.catalogue.map((pl) => `
    <li>
      <span><strong>${esc(pl.icon)} ${esc(pl.title)}</strong> <span class="muted small mono">${esc(pl.name)}</span> <span class="tag">${esc(pl.source)}</span><br><span class="muted small">${esc(pl.description)}</span></span>
      ${pl.installed ? '<span class="good small">Added ✓</span>' : `<button type="button" data-add-plugin-name="${esc(pl.name)}">Add</button>`}
    </li>`).join('') || '<li class="muted">Your sources list no plugins.</li>'}</ul>
    <p class="small"><a href="/plugins">Browse the marketplace and manage its sources →</a></p>`;
}

async function pluginJob(url, body) {
  try {
    const r = await api(url, { p, ...body });
    const done = await watchJob(r.job);
    if (done?.state === 'ok') { toast('Done: the app is built again with it.'); loadPlugins(true); }
  } catch (err) {
    toast(err.message, 'error');
  }
}

document.addEventListener('click', (e) => {
  const add = e.target.closest('[data-add-plugin-name]');
  if (add) { add.disabled = true; pluginJob('/api/plugins/add', { name: add.dataset.addPluginName }); }
  const remove = e.target.closest('[data-remove-plugin]');
  if (remove && confirm(`Remove ${remove.dataset.removePlugin}? Pages that use its components won't build until you change them.`)) {
    pluginJob('/api/plugins/remove', { name: remove.dataset.removePlugin });
  }
});

qs('[data-add-plugin]').addEventListener('submit', (e) => {
  e.preventDefault();
  const f = e.target.elements;
  pluginJob('/api/plugins/add', { name: f.name.value.trim(), repository: f.repository.value.trim(), constraint: f.constraint.value.trim() });
});

// endregion

// region run and build options

const dialog = qs('[data-options-dialog]');
const oform = qs('[data-options-form]');
let optionsFor = 'run';
let optData = null;

function preview() {
  const f = oform.elements;
  const quote = (x) => (/^[\w./=:@-]+$/.test(x) ? x : `'${x}'`);
  let cmd;
  if (optionsFor === 'run') {
    cmd = ['phpxe-desktop', 'run', '.'];
    if (f.runRuntime.value) cmd.push('--runtime', f.runRuntime.value);
    if (f.runArgs.value.trim()) cmd.push(f.runArgs.value.trim());
  } else {
    const mode = f.mode.value;
    cmd = ['phpxe-desktop', 'build', '.'];
    if (mode) cmd.push('--mode', mode);
    if (f.buildRuntime.value && mode !== 'system') cmd.push('--runtime', f.buildRuntime.value);
    if (f.out.value.trim()) cmd.push('-o', f.out.value.trim());
    if (f.skipBefore.checked) cmd.push('--skip-before');
    const effective = mode || optData.manifest.mode;
    qs('[data-build-runtime]').hidden = effective === 'system';
  }
  qs('[data-command-preview]').textContent = cmd.map((x, i) => (i < 3 || x.startsWith('-') ? x : quote(x))).join(' ');
}

async function openOptions(kind) {
  optionsFor = kind;
  try {
    optData = await get('/api/projects/options?p=' + encodeURIComponent(p));
  } catch (err) {
    return toast(err.message, 'error');
  }
  const { options, manifest, runtimes } = optData;
  const f = oform.elements;
  qs('[data-options-title]').textContent = kind === 'run' ? 'Run options' : 'Build options';
  qs('[data-run-fields]').hidden = kind !== 'run';
  qs('[data-build-fields]').hidden = kind !== 'build';
  qs('[data-options-go]').textContent = kind === 'run' ? 'Save and run' : 'Save and build';
  qs('[data-manifest-mode]').textContent = manifest.mode + (manifest.runtime ? `, ${manifest.runtime}` : '');
  qs('[data-default-out]').textContent = 'dist/' + optData.name.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '');
  const opts = (first) => `<option value="">${first}</option>` + runtimes.map((r) => `<option value="${esc(r.name)}">${esc(r.name)} (PHP ${esc(r.version)}, ${esc(r.kind || 'runtime')})</option>`).join('');
  f.runRuntime.innerHTML = opts('This computer\'s PHP');
  f.buildRuntime.innerHTML = opts(manifest.runtime ? `As phpxe-desktop.json says (${manifest.runtime})` : 'The first one that fits the app');
  for (const [sel, val] of [[f.runRuntime, options.run.runtime], [f.buildRuntime, options.build.runtime]]) {
    if (val && ![...sel.options].some((o) => o.value === val)) sel.insertAdjacentHTML('beforeend', `<option value="${esc(val)}">${esc(val)}</option>`);
    sel.value = val;
  }
  f.runArgs.value = options.run.args;
  f.mode.value = options.build.mode;
  f.out.value = options.build.out;
  f.skipBefore.checked = options.build.skipBefore;
  f.install.checked = options.build.install;
  f.saveToManifest.checked = false;
  preview();
  dialog.showModal();
}

qsa('[data-options]').forEach((b) => b.addEventListener('click', () => openOptions(b.dataset.options)));
qs('[data-options-close]').addEventListener('click', () => dialog.close());
oform.addEventListener('input', preview);
oform.addEventListener('change', preview);
oform.addEventListener('submit', async (e) => {
  e.preventDefault();
  const f = oform.elements;
  const go = e.submitter?.value === 'go';
  try {
    await api('/api/projects/options', {
      p,
      run: { runtime: f.runRuntime.value, args: f.runArgs.value },
      build: { mode: f.mode.value, runtime: f.buildRuntime.value, out: f.out.value, skipBefore: f.skipBefore.checked, install: f.install.checked },
      saveToManifest: f.saveToManifest.checked,
    });
  } catch (err) {
    return toast(err.message, 'error');
  }
  dialog.close();
  toast('Saved.');
  if (go) (optionsFor === 'run' ? (runningId ? null : runBtn) : qs('[data-build]'))?.click();
});

// endregion
