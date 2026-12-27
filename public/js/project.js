// One app: run (and stop), build, doctor, Composer, plugins.
import { api, get, toast, watchJob, qs, qsa, load, save, truthy } from './ui.js';
import { loadGit } from './git.js';
import { wireRun } from './run.js';
import { esc, KIND_ICON, card, detailHead, removeQuestion, searchText, xepressHow } from './listing.js';

const root = qs('[data-project]');
const p = root.dataset.project;
const isConsole = !!root.dataset.console && root.dataset.console !== 'false';
const isSite = truthy(root.dataset.site);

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

// endregion

const runner = wireRun(root);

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
// Installed on this computer from this folder, as xe-market would install it (the card says what's allowed).
qsa('[data-install-app]').forEach((b) => b.addEventListener('click', () => {
  const how = b.dataset.installApp;
  const name = root.dataset.name;
  if (how === 'reinstall' && !confirm(`Reinstall ${name} fresh? The installed copy goes first, with its data folder and cache (everything it has saved on this computer), then the new build is installed.`)) return;
  if (how === 'uninstall' && !confirm(`Uninstall ${name} from this computer? Its data stays (Reinstall is the way to start it fresh).`)) return;
  job('/api/projects/install-app', { p, how });
}));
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
qs('[data-release-files]')?.addEventListener('click', async (e) => {
  e.target.disabled = true;
  try {
    const r = await api('/api/projects/release-files', { p });
    toast(r.done.join(' '));
    setTimeout(() => location.reload(), 1200);
  } catch (err) {
    toast(err.message, 'error');
    e.target.disabled = false;
  }
});
qsa('[data-open-folder]').forEach((b) => b.addEventListener('click', () => api('/api/open-folder', { p, what: b.dataset.openFolder }).catch((err) => toast(err.message, 'error'))));
qs('[data-forget-project]').addEventListener('click', async () => {
  if (!confirm('Take this app off your list? Its folder and files stay where they are.')) return;
  await api('/api/projects/remove', { path: p });
  location.href = '/';
});

// endregion

// region plugins: the marketplace as this app sees it (only the kinds it can take), what's in it and what isn't

let pdata = null;
let ppicked = '';
let pshow = load('xd-plugins-show', 'installed');
const pgrid = qs('[data-pgrid]');
const pdetail = qs('[data-pdetail]');
const pkind = qs('[data-pkind]');
const psearch = qs('[data-psearch]');

async function loadPlugins(force = false) {
  if (pdata && !force) return;
  try {
    pdata = await get('/api/plugins?p=' + encodeURIComponent(p));
  } catch (err) {
    pgrid.innerHTML = `<li class="bad">${esc(err.message)}</li>`;
    return;
  }
  const k = pkind.value;
  pkind.innerHTML = '<option value="">Every kind</option>' + pdata.fits.map((x) => `<option value="${esc(x)}">${KIND_ICON[x] || ''} ${esc(pdata.kinds[x])}</option>`).join('');
  pkind.value = pdata.fits.includes(k) ? k : '';
  pkind.hidden = pdata.fits.length < 2;
  const note = qs('[data-pnote]');
  note.hidden = pdata.installed;
  note.textContent = pdata.installed ? '' : 'Its packages aren\'t installed yet (Overview → composer install): Composer plugins can be added after that.';
  if (!pdata.plugins.some((x) => x.have) && pshow === 'installed') pshow = 'available';
  drawPlugins();
}

function pshown() {
  const words = psearch.value.toLowerCase().split(/\s+/).filter(Boolean);
  return pdata.plugins.filter((x) => (pshow === 'installed' ? !!x.have : !x.have)
    && (!pkind.value || x.kind === pkind.value)
    && words.every((w) => searchText(x, pdata.kinds).includes(w)));
}

function drawPlugins() {
  qsa('[data-pshow]').forEach((t) => t.setAttribute('aria-selected', String(t.dataset.pshow === pshow)));
  const n = pdata.plugins.filter((x) => x.have).length;
  qs('[data-pcount="installed"]').textContent = n;
  qs('[data-pcount="available"]').textContent = pdata.plugins.length - n;
  const list = pshown();
  pgrid.innerHTML = list.map((x) => card(x, pdata.kinds, {
    picked: x.key === ppicked,
    badge: x.have ? `<span class="tag good-tag">${esc(x.have.version || 'in it')} ✓</span>` : '',
  })).join('') || `<li class="muted">${pshow === 'installed' ? 'Nothing here yet: see Available.' : 'Nothing else to add from your sources.'}</li>`;
  qsa('[data-pick]', pgrid).forEach((b) => b.addEventListener('click', () => { ppicked = ppicked === b.dataset.pick ? '' : b.dataset.pick; drawPlugins(); }));
  drawPluginDetail();
}

function drawPluginDetail() {
  const x = pdata.plugins.find((y) => y.key === ppicked);
  pdetail.hidden = !x;
  if (!x) return;
  let action;
  if (x.kind === 'xepress') action = xepressHow(x);
  else if (x.have) action = x.have.direct
    ? `<p class="good small">In this app: ${esc(x.have.version)} ✓</p><button type="button" class="danger" data-premove>Remove</button>`
    : '<p class="muted small">In this app through another package.</p>';
  else if (x.kind !== 'service' && !pdata.installed) action = '<p class="muted small">Run composer install first (Overview).</p>';
  else action = `<button type="button" class="primary" data-padd>Add to this app</button>`;
  pdetail.innerHTML = detailHead(x, pdata.kinds) + `<div class="detail-actions">${action}</div>`;
  qs('[data-close]', pdetail).addEventListener('click', () => { ppicked = ''; drawPlugins(); });
  qs('[data-padd]', pdetail)?.addEventListener('click', (e) => pluginChange('/api/plugins/add', x, e.currentTarget));
  qs('[data-premove]', pdetail)?.addEventListener('click', (e) => { if (confirm(removeQuestion(x))) pluginChange('/api/plugins/remove', x, e.currentTarget); });
}

async function pluginChange(url, x, btn) {
  btn.disabled = true;
  try {
    const r = await api(url, { p, name: x.name, kind: x.kind });
    if (r.message) toast(r.message);
    else {
      const done = await watchJob(r.job);
      if (done?.state !== 'ok') return;
      toast(url.endsWith('add') ? `${x.title} is in the app, and it's built again.` : 'Removed, and the app is built again.');
    }
    pshow = url.endsWith('add') ? 'installed' : pshow;
    await loadPlugins(true);
  } catch (err) {
    toast(err.message, 'error');
  } finally {
    btn.disabled = false;
  }
}

qsa('[data-pshow]').forEach((t) => t.addEventListener('click', () => { pshow = t.dataset.pshow; save('xd-plugins-show', pshow); drawPlugins(); }));
pkind.addEventListener('change', drawPlugins);
psearch.addEventListener('input', drawPlugins);

qs('[data-add-plugin]')?.addEventListener('submit', async (e) => {
  e.preventDefault();
  const f = e.currentTarget.elements;
  const btn = qs('button', e.currentTarget);
  btn.disabled = true;
  try {
    const r = await api('/api/plugins/add', { p, name: f.name.value.trim(), repository: f.repository.value.trim(), constraint: f.constraint.value.trim() });
    const done = await watchJob(r.job);
    if (done?.state === 'ok') { toast('Added, and the app is built again.'); e.target.reset(); pshow = 'installed'; loadPlugins(true); }
  } catch (err) {
    toast(err.message, 'error');
  } finally {
    btn.disabled = false;
  }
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
  const line = (c) => c.map((x, i) => (i < 3 || x.startsWith('-') ? x : quote(x))).join(' ');
  let cmd;
  let web = null;
  if (optionsFor === 'run' && isSite) {
    cmd = ['php', '-S', `127.0.0.1:${f.runPort.value || optData.port}`, '-t', optData.docroot || '.'];
    if (optData.router) cmd.push(optData.router);
  } else if (optionsFor === 'run') {
    cmd = ['phpxe-desktop', 'run', '.'];
    if (f.runRuntime.value) cmd.push('--runtime', f.runRuntime.value);
    if (isConsole) cmd.push('--');
    if (f.runArgs.value.trim()) cmd.push(f.runArgs.value.trim());
    if (optData.web) {
      // Its web side too (🌐 Serve): PHP's own server on it.
      web = ['php', ...Object.entries(optData.web.ini || {}).flatMap(([k, v]) => ['-d', `${k}=${v}`]), '-S', `127.0.0.1:${f.runPort.value || optData.port}`, '-t', optData.web.docroot || '.'];
      if (optData.web.entry) web.push(optData.web.entry);
    }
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
  qs('[data-command-preview]').textContent = line(cmd) + (web ? '\n🌐 ' + line(web) : '');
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
  if (go) (optionsFor === 'run' ? (runner.running() ? null : qs('[data-run]')) : qs('[data-build]'))?.click();
});

// endregion

// Last, so everything the first tab needs is set up.
showTab(tabs.some((t) => t.dataset.tab === load('xe-developer.tab', '')) ? load('xe-developer.tab', '') : 'overview');
