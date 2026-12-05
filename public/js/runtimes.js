// PHP runtimes: the ones to bundle (with download / pack / import), and this computer's PHPs.
import { api, get, toast, watchJob, qs, qsa, desktop } from './ui.js';

const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const mb = (n) => (n / 1048576).toFixed(1) + ' MB';
let data = null;

async function load(fresh = false) {
  try {
    data = await get('/api/runtimes' + (fresh ? '?fresh=1' : ''));
  } catch (err) {
    qs('[data-bundling]').innerHTML = `<li class="bad">${esc(err.message)}</li>`;
    return;
  }
  draw();
}

function draw() {
  qs('[data-bundling]').innerHTML = data.bundling.map((r) => `
    <li class="runtime">
      <span class="runtime-icon ${esc(r.kind)}" aria-hidden="true">⬢</span>
      <div class="runtime-text">
        <span><strong>${esc(r.name)}</strong> <span class="tag">PHP ${esc(r.version)}</span> <span class="tag">${esc(r.kind || 'runtime')}</span> <span class="muted small">${mb(r.size)} · ${esc(r.target)}</span></span>
        <details><summary class="muted small">${r.extensions.length} extensions</summary><p class="small mono ext-list">${r.extensions.map(esc).join(' ')}</p></details>
      </div>
      <button type="button" class="small link-button danger-text" data-remove="${esc(r.name)}">Remove</button>
    </li>`).join('') || `<li class="empty-runtimes"><strong>None yet.</strong> <span class="muted">Builds can't bundle PHP until there's one: download a static PHP or pack this computer's (below).</span></li>`;

  qs('[data-system]').innerHTML = data.system.map((r) => `
    <li class="runtime">
      <span class="runtime-icon" aria-hidden="true">⬢</span>
      <div class="runtime-text">
        <span><strong>${esc(r.name)}</strong> ${r.version ? `<span class="tag">PHP ${esc(r.version)}</span>` : '<span class="tag warn">missing</span>'} ${r.default ? '<span class="tag good-tag">default</span>' : ''}
          <span class="muted small mono">${esc(r.php)}</span> <span class="muted small">(for ${esc(r.scope)})</span></span>
      </div>
      ${r.default ? '' : `<button type="button" class="small" data-default="${esc(r.name)}">Make default</button>`}
      ${r.scope === 'you' ? `<button type="button" class="small link-button danger-text" data-remove="${esc(r.name)}">Remove</button>` : ''}
    </li>`).join('') || '<li class="muted">None set up: press Find them.</li>';
  const fresh = data.found.filter((f) => !f.known);
  qs('[data-found]').innerHTML = fresh.length ? `<p class="small">Found here but not set up: ${fresh.map((f) => `<code>${esc(f.php)}</code> (${esc(f.version)})`).join(', ')}. Find them adds them.</p>` : '';

  const pack = qs('[data-pack-php]');
  pack.innerHTML = data.found.map((f) => `<option value="${esc(f.php)}">${esc(f.php)} (PHP ${esc(f.version)})</option>`).join('') || '<option value="">No PHP found</option>';

  const sel = qs('[data-static]');
  const note = qs('[data-static-note]');
  const builds = data.static.list || [];
  sel.innerHTML = builds.map((b) => `<option value="${esc(b.url)}">PHP ${esc(b.version)}</option>`).join('') || '<option value="">—</option>';
  qs('[data-download]').disabled = !builds.length;
  note.className = 'small ' + (data.static.error ? 'bad' : 'muted');
  note.innerHTML = data.static.error
    ? `${esc(data.static.error)} Download one from <a href="https://dl.static-php.dev/static-php-cli/common/" target="_blank" rel="noopener" data-external>static-php.dev</a> in your browser and import the file.`
    : (builds.length ? `${builds.length} versions. Already added ones are replaced.` : 'No builds for this machine listed.');
  qs('[data-workflow]').hidden = !data.gh;
  wire();
}

async function job(action, body = {}) {
  try {
    const r = await api('/api/runtimes/' + action, body);
    if (r.message) toast(r.message);
    if (r.job) {
      const j = await watchJob(r.job);
      if (j?.state === 'ok') toast(action === 'workflow' ? 'Started: it takes a while (about 20 minutes). Then Download and add works.' : 'Done.');
      else if (j?.state === 'failed' && action === 'fetch') toast('Not there yet? The Static PHP workflow has to have run once: start it, or download from static-php.dev instead.', 'error');
    }
  } catch (err) {
    toast(err.message, 'error');
  }
  load();
}

function wire() {
  qsa('[data-remove]').forEach((b) => b.addEventListener('click', () => {
    if (confirm(`Remove ${b.dataset.remove}? Apps you already built keep theirs.`)) job('remove', { name: b.dataset.remove });
  }));
  qsa('[data-default]').forEach((b) => b.addEventListener('click', () => job('default', { name: b.dataset.default })));
}

qs('[data-refresh]').addEventListener('click', () => load(true));
qs('[data-detect]').addEventListener('click', () => job('detect'));
qs('[data-download]').addEventListener('click', () => job('download', { url: qs('[data-static]').value }));
qs('[data-fetch]').addEventListener('click', () => job('fetch', { minor: qs('[data-minor]').value }));
qs('[data-workflow]').addEventListener('click', () => {
  if (confirm('Start phpxe-desktop\'s Static PHP workflow on GitHub? It builds static PHPs (about 20 minutes) and publishes them as the "runtimes" release.')) job('workflow');
});
qs('[data-pack]').addEventListener('click', () => { const php = qs('[data-pack-php]').value; if (php) job('pack', { php }); });
qs('[data-import]').addEventListener('submit', (e) => {
  e.preventDefault();
  const f = e.currentTarget.elements;
  job('import', { source: f.source.value.trim(), name: f.name.value.trim() });
});
qs('[data-pick-file]').addEventListener('click', async () => {
  const f = qs('[data-import]').elements.source;
  if (desktop()) {
    const paths = await window.phpxe.dialog.open({ title: 'A PHP runtime, static-php.dev download or php program' });
    if (paths?.length) f.value = paths[0];
  } else {
    const typed = prompt('The file (full path)', f.value);
    if (typed) f.value = typed.trim();
  }
});

load();
