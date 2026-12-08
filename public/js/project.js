// One app: run (and stop), build, doctor, Composer, plugins.
import { api, get, toast, watchJob, qs, qsa, load, save } from './ui.js';
import { loadGit } from './git.js';
import { runInTerminal } from './terminal.js';

const root = qs('[data-project]');
const p = root.dataset.project;
const isConsole = !!root.dataset.console && root.dataset.console !== 'false';
const isSite = root.dataset.site === '1';
let siteUrl = root.dataset.siteUrl || '';
const openSiteBtn = qs('[data-open-site]');
const previewSiteBtn = qs('[data-preview-site]');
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
  if (openSiteBtn) openSiteBtn.hidden = !runningId;
  if (previewSiteBtn) previewSiteBtn.hidden = !runningId;
}

/** A site in the browser: the desktop's own (phpxe-desktop opens other addresses there), else a new tab. */
function openSite() {
  if (window.phpxe?.shell) window.phpxe.shell.open(siteUrl).catch((err) => toast(err.message, 'error'));
  else window.open(siteUrl, '_blank', 'noopener');
}
openSiteBtn?.addEventListener('click', openSite);

/**
 * A site in a preview window: phpxe-desktop's browser window (another site, no bridge), one per address; asked again =
 * that window reloaded and brought forward. An older phpxe-desktop (no browser windows) or a browser tab: the browser.
 */
async function previewSite() {
  const w = window.phpxe?.window;
  if (!w) return openSite();
  const label = 'site-' + (new URL(siteUrl).port || '80');
  try {
    if ((await w.list()).some((x) => x.label === label)) {
      await w.reload({ label });
      await w.focus({ label });
      return;
    }
    await w.open(siteUrl, { browser: true, label, title: root.dataset.name || siteUrl, width: 1200, height: 820 });
  } catch (err) {
    toast('This phpxe-desktop can\'t show other sites in a window (0.5.11 or newer can): opening your browser.');
    openSite();
  }
}
previewSiteBtn?.addEventListener('click', previewSite);

/** Waits for PHP's server to answer (up to ~6 s), then shows the site as the Run options say. */
async function showWhenUp(show) {
  if (show === 'none') return;
  for (let i = 0; i < 40; i++) {
    try {
      await fetch(siteUrl, { mode: 'no-cors', cache: 'no-store' });
      return show === 'browser' ? openSite() : previewSite();
    } catch {
      await new Promise((ok) => setTimeout(ok, 150));
    }
    if (!runningId) return;
  }
}
qs('[data-open-site-link]')?.addEventListener('click', (e) => { e.preventDefault(); if (runningId) openSite(); else toast('Serve it first (▶ Serve).'); });
qs('[data-make-desktop]')?.addEventListener('submit', async (e) => {
  e.preventDefault();
  const f = e.target.elements;
  try {
    await api('/api/projects/make-desktop', { p, name: f.name.value, id: f.id.value });
    toast('It\'s a desktop app now: phpxe-desktop.json is written.');
    setTimeout(() => location.reload(), 700);
  } catch (err) {
    toast(err.message, 'error');
  }
});
showRunning();

runBtn.addEventListener('click', async () => {
  runBtn.disabled = true;
  try {
    const r = await api('/api/projects/run', { p });
    if (r.terminal) {
      // A command-line app: typed into a new terminal, where it reads and writes and you can stop it with Ctrl+C.
      await runInTerminal(r.terminal, r.title);
      return;
    }
    runningId = r.job;
    showRunning();
    if (r.url) {
      siteUrl = r.url;
      toast(`Serving at ${r.url}: 🗔 Preview shows it in a window, Browser ↗ in your browser. Save a file and reload the page.`);
      showWhenUp(r.show || 'window');
    } else toast('It opens in its own window: it reloads when you save files, and F12 opens the inspector.');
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

// The assistant ran or stopped this app.
window.addEventListener('xe:run', (e) => {
  if (e.detail.p !== p) return;
  runningId = e.detail.job || '';
  showRunning();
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

qs('[data-build]')?.addEventListener('click', () => job('/api/projects/build', { p }));
qs('[data-doctor]')?.addEventListener('click', () => job('/api/tool/doctor', { p }, false));
qsa('[data-composer]').forEach((b) => b.addEventListener('click', () => job('/api/projects/' + b.dataset.composer, { p })));
qs('[data-deploy]')?.addEventListener('click', async (e) => {
  e.target.disabled = true;
  try {
    await api('/api/deploy', { p });
    toast('Opening it in xe-deploy…');
  } catch (err) {
    toast(err.message, 'error');
  }
  setTimeout(() => { e.target.disabled = false; }, 1500);
});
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

// Your signing key (phpxe-desktop's default key file): its public key, or a button to make one.
function showSigning(s) {
  const box = qs('[data-signing]');
  const f = oform.elements;
  f.protect.disabled = f.sign.disabled = !s.supported;
  if (!s.supported) {
    box.innerHTML = `Protect and Sign need phpxe-desktop ${esc(s.since)} or newer: update it on <a href="/">Setup</a>.`;
    return;
  }
  if (!s.exists) {
    f.sign.disabled = true;
    f.sign.checked = false;
    box.innerHTML = `You have no signing key yet. <button type="button" class="small" data-make-key>Make one</button>
      <br>It goes in <code>${esc(s.key)}</code>: keep it secret and backed up, a lost key can't sign updates people's installs accept.`;
    box.querySelector('[data-make-key]').addEventListener('click', async (e) => {
      e.target.disabled = true;
      try {
        const r = await api('/api/signing/new', {});
        optData.signing = { ...optData.signing, ...r.signing };
        showSigning(optData.signing);
        toast('Your signing key is made.');
      } catch (err) {
        e.target.disabled = false;
        toast(err.message, 'error');
      }
    });
    return;
  }
  box.innerHTML = `Your public key (publish it where people get your apps, e.g. a marketplace listing):
    <code class="public-key" title="Click to copy">${esc(s.public || '(missing ' + s.key.replace(/\.key$/, '.pub') + ')')}</code>`;
  box.querySelector('.public-key').addEventListener('click', () => navigator.clipboard?.writeText(s.public || '').then(() => toast('Copied.')));
}

function preview() {
  const f = oform.elements;
  const quote = (x) => (/^[\w./=:@-]+$/.test(x) ? x : `'${x}'`);
  let cmd;
  if (optionsFor === 'run' && isSite) {
    cmd = ['php', '-S', `127.0.0.1:${f.runPort.value || optData.port}`, '-t', optData.docroot || '.'];
    if (optData.router) cmd.push(optData.router);
  } else if (optionsFor === 'run') {
    cmd = ['phpxe-desktop', 'run', '.'];
    if (f.runRuntime.value) cmd.push('--runtime', f.runRuntime.value);
    if (isConsole) cmd.push('--');
    if (f.runArgs.value.trim()) cmd.push(f.runArgs.value.trim());
  } else {
    const mode = f.mode.value;
    cmd = ['phpxe-desktop', 'build', '.'];
    if (mode) cmd.push('--mode', mode);
    if (f.buildRuntime.value && mode !== 'system') cmd.push('--runtime', f.buildRuntime.value);
    if (f.out.value.trim()) cmd.push('-o', f.out.value.trim());
    if (f.skipBefore.checked) cmd.push('--skip-before');
    if (f.protect.value) cmd.push('--protect', f.protect.value);
    if (f.sign.checked) cmd.push('--sign', optData.signing.key.replace(/^\/(home\/[^/]+|root)\//, '~/'));
    const effective = mode || optData.manifest.mode;
    qs('[data-build-runtime]').hidden = effective === 'system' || effective === 'script';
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
  qs('[data-default-out]').textContent = 'dist/' + optData.command;
  const opts = (first) => `<option value="">${first}</option>` + runtimes.map((r) => `<option value="${esc(r.name)}">${esc(r.name)} (PHP ${esc(r.version)}, ${esc(r.kind || 'runtime')})</option>`).join('');
  f.runRuntime.innerHTML = opts('This computer\'s PHP');
  f.buildRuntime.innerHTML = opts(manifest.runtime ? `As phpxe-desktop.json says (${manifest.runtime})` : 'The first one that fits the app');
  for (const [sel, val] of [[f.runRuntime, options.run.runtime], [f.buildRuntime, options.build.runtime]]) {
    if (val && ![...sel.options].some((o) => o.value === val)) sel.insertAdjacentHTML('beforeend', `<option value="${esc(val)}">${esc(val)}</option>`);
    sel.value = val;
  }
  f.runArgs.value = options.run.args;
  if (f.runPort) f.runPort.value = options.run.port || '';
  if (f.runShow) f.runShow.value = options.run.show || 'window';
  qsa('[data-app-only]', oform).forEach((el) => { el.hidden = isSite; });
  f.mode.value = options.build.mode;
  f.out.value = options.build.out;
  f.skipBefore.checked = options.build.skipBefore;
  f.install.checked = options.build.install;
  f.protect.value = options.build.protect;
  f.sign.checked = options.build.sign;
  qs('[data-manifest-protect]').textContent = `As phpxe-desktop.json says (${optData.protect})`;
  showSigning(optData.signing);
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
      run: { runtime: f.runRuntime.value, args: f.runArgs.value, port: f.runPort ? Number(f.runPort.value || 0) : 0, show: f.runShow ? f.runShow.value : 'window' },
      build: { mode: f.mode.value, runtime: f.buildRuntime.value, out: f.out.value, skipBefore: f.skipBefore.checked, install: f.install.checked, protect: f.protect.value, sign: f.sign.checked },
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
