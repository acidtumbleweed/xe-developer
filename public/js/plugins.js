// The plugin marketplace: every source's plugins, search and filters, a plugin's details with Add/Remove for each of
// your apps; the Sources tab manages where plugins come from.
import { api, get, toast, watchJob, qs, qsa, load, save } from './ui.js';

const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
let data = null;
let picked = '';
let tag = '';
const search = qs('[data-search]');
const sourceSel = qs('[data-source-filter]');
const appSel = qs('[data-app-filter]');
const grid = qs('[data-grid]');
const detail = qs('[data-detail]');

// region tabs

function tab(name) {
  qsa('[data-mtab]').forEach((t) => t.setAttribute('aria-selected', String(t.dataset.mtab === name)));
  qsa('[data-mpanel]').forEach((p) => { p.hidden = p.dataset.mpanel !== name; });
  save('xd-market-tab', name);
}
qsa('[data-mtab]').forEach((t) => t.addEventListener('click', () => tab(t.dataset.mtab)));
tab(load('xd-market-tab', 'browse') === 'sources' ? 'sources' : 'browse');

// endregion

async function refresh(fresh = false) {
  try {
    data = await get('/api/market' + (fresh ? '?fresh=1' : ''));
  } catch (err) {
    grid.innerHTML = `<li class="bad">${esc(err.message)}</li>`;
    return;
  }
  const s = sourceSel.value;
  sourceSel.innerHTML = '<option value="">Every source</option>' + data.sources.map((x) => `<option value="${esc(x.name)}">${esc(x.name)}</option>`).join('')
    + (data.plugins.some((p) => p.source === 'Your apps') ? '<option>Your apps</option>' : '');
  sourceSel.value = s;
  const a = appSel.value;
  appSel.innerHTML = '<option value="">Any app</option><option value="*">In my apps</option>' + data.apps.map((x) => `<option value="${esc(x.path)}">In ${esc(x.name)}</option>`).join('');
  appSel.value = a;
  drawTags();
  draw();
  drawSources();
}

function drawTags() {
  const count = {};
  data.plugins.forEach((p) => p.tags.forEach((t) => { count[t] = (count[t] || 0) + 1; }));
  const tags = Object.keys(count).sort((x, y) => count[y] - count[x] || x.localeCompare(y)).slice(0, 24);
  qs('[data-tags]').innerHTML = tags.map((t) => `<button type="button" class="chip${t === tag ? ' on' : ''}" data-tag="${esc(t)}">${esc(t)}</button>`).join('');
  qsa('[data-tag]').forEach((b) => b.addEventListener('click', () => { tag = tag === b.dataset.tag ? '' : b.dataset.tag; drawTags(); draw(); }));
}

function shown() {
  const words = search.value.toLowerCase().split(/\s+/).filter(Boolean);
  return data.plugins.filter((p) => {
    if (tag && !p.tags.includes(tag)) return false;
    if (sourceSel.value && p.source !== sourceSel.value) return false;
    if (appSel.value === '*' && !p.apps.length) return false;
    if (appSel.value && appSel.value !== '*' && !p.apps.some((a) => a.path === appSel.value)) return false;
    const text = [p.name, p.title, p.description, p.author, ...p.tags, ...p.components].join(' ').toLowerCase();
    return words.every((w) => text.includes(w));
  });
}

function draw() {
  const list = shown();
  grid.innerHTML = list.map((p) => `
    <li><button type="button" class="market-card${p.name === picked ? ' picked' : ''}" data-pick="${esc(p.name)}">
      <span class="market-icon" aria-hidden="true">${esc(p.icon || p.title.slice(0, 1))}</span>
      <span class="market-text">
        <span class="market-title"><strong>${esc(p.title)}</strong>${p.apps.length ? ` <span class="tag good-tag">in ${p.apps.length} app${p.apps.length === 1 ? '' : 's'}</span>` : ''}</span>
        <span class="muted small mono">${esc(p.name)}</span>
        <span class="market-desc small">${esc(p.description) || '<span class="muted">No description.</span>'}</span>
        <span class="muted small">${esc(p.source)}${p.components.length ? ` · ${p.components.length} components` : ''}${p.downloads ? ` · ${p.downloads.toLocaleString()} installs` : ''}</span>
      </span>
    </button></li>`).join('') || '<li class="muted">No plugins match.</li>';
  qsa('[data-pick]', grid).forEach((b) => b.addEventListener('click', () => { picked = b.dataset.pick; draw(); }));
  drawDetail();
}

function drawDetail() {
  const p = data.plugins.find((x) => x.name === picked);
  detail.hidden = !p;
  if (!p) return;
  const have = new Map(p.apps.map((a) => [a.path, a]));
  detail.innerHTML = `
    <div class="card-head">
      <h2><span aria-hidden="true">${esc(p.icon)}</span> ${esc(p.title)}</h2>
      <button type="button" class="icon-button" data-close title="Close">✕</button>
    </div>
    <p class="mono small">${esc(p.name)}</p>
    ${p.description ? `<p>${esc(p.description)}</p>` : ''}
    <dl class="facts">
      <dt>From</dt><dd>${esc(p.source)}</dd>
      ${p.author ? `<dt>By</dt><dd>${esc(p.author)}</dd>` : ''}
      ${p.license ? `<dt>License</dt><dd>${esc(p.license)}</dd>` : ''}
      <dt>Installs from</dt><dd>${p.repository ? `<span class="mono small">${esc(p.repository)}</span>${p.constraint ? ` (${esc(p.constraint)})` : ''}` : 'Packagist'}</dd>
      ${Object.entries(p.requires).map(([k, v]) => `<dt>Needs</dt><dd>${esc(k)} ${esc(v)}</dd>`).join('')}
      <dt>More</dt><dd><a href="${esc(p.homepage)}" target="_blank" rel="noopener" data-external>${esc(p.homepage.replace(/^https:\/\//, ''))} ↗</a></dd>
    </dl>
    ${p.components.length ? `<h3>Components</h3><ul class="chips">${p.components.map((c) => `<li><span class="chip plugin">&lt;${esc(c)}&gt;</span></li>`).join('')}</ul>` : ''}
    <h3>Your apps</h3>
    ${data.apps.length ? `<ul class="market-apps">${data.apps.map((a) => {
      const h = have.get(a.path);
      return `<li>
        <a href="/project?p=${encodeURIComponent(a.path)}">${esc(a.name)}</a>
        ${h ? `<span class="good small">${esc(h.version)} ✓</span>${h.direct ? `<button type="button" class="small link-button danger-text" data-remove="${esc(a.path)}">Remove</button>` : '<span class="muted small">(through another package)</span>'}`
          : (a.installed ? `<button type="button" class="small" data-add="${esc(a.path)}">Add</button>` : '<span class="muted small">run composer install first</span>')}
      </li>`;
    }).join('')}</ul>` : '<p class="muted">Make or open an app first.</p>'}`;
  qs('[data-close]', detail).addEventListener('click', () => { picked = ''; draw(); });
  qsa('[data-add]', detail).forEach((b) => b.addEventListener('click', () => change('/api/plugins/add', b.dataset.add, p, b)));
  qsa('[data-remove]', detail).forEach((b) => b.addEventListener('click', () => {
    if (confirm(`Remove ${p.name} from this app? Pages using its components stop building until they're changed.`))
      change('/api/plugins/remove', b.dataset.remove, p, b);
  }));
}

async function change(url, app, p, btn) {
  btn.disabled = true;
  try {
    const r = await api(url, { p: app, name: p.name });
    const job = await watchJob(r.job);
    if (job?.state === 'ok') toast(url.endsWith('add') ? `${p.title} is in the app, and it's built again.` : 'Removed.');
  } catch (err) {
    toast(err.message, 'error');
  }
  refresh();
}

search.addEventListener('input', draw);
sourceSel.addEventListener('change', draw);
appSel.addEventListener('change', draw);
qs('[data-refresh]').addEventListener('click', async (e) => {
  e.currentTarget.disabled = true;
  await refresh(true);
  e.currentTarget.disabled = false;
  toast('Every source asked again.');
});

// region sources

function ago(t) {
  if (!t) return '';
  const s = Math.round(Date.now() / 1000 - t);
  return s < 90 ? 'just now' : s < 5400 ? Math.round(s / 60) + ' min ago' : Math.round(s / 3600) + ' h ago';
}

function drawSources() {
  const listed = data.sources.filter((s) => !s.packagist);
  qs('[data-sources]').innerHTML = listed.map((s, i) => `
    <li class="source">
      <div class="source-text">
        <span><strong>${esc(s.name)}</strong> ${s.default ? '<span class="tag">default</span>' : ''}</span>
        <span class="muted small">${s.count} plugin${s.count === 1 ? '' : 's'} · read ${ago(s.at)}${s.copy ? ' · from the copy that comes with xe-developer' : ''}</span>
        ${s.description ? `<span class="small">${esc(s.description)}</span>` : ''}
        <span class="mono small muted source-url">${esc(s.url)}</span>
        ${s.error && !s.copy ? `<span class="bad small">${esc(s.error)}</span>` : ''}
      </div>
      <div class="buttons">
        <button type="button" class="icon-button" data-move="up" data-url="${esc(s.url)}" title="Higher"${i === 0 ? ' disabled' : ''}>↑</button>
        <button type="button" class="icon-button" data-move="down" data-url="${esc(s.url)}" title="Lower"${i === listed.length - 1 ? ' disabled' : ''}>↓</button>
        <button type="button" class="small link-button danger-text" data-remove-source="${esc(s.url)}">Remove</button>
      </div>
    </li>`).join('') || '<li class="muted">No sources: add one, or go back to the defaults.</li>';
  qs('[data-packagist]').checked = data.packagist;
  qsa('[data-move]').forEach((b) => b.addEventListener('click', () => sources(b.dataset.move, { url: b.dataset.url })));
  qsa('[data-remove-source]').forEach((b) => b.addEventListener('click', () => sources('remove', { url: b.dataset.removeSource })));
}

async function sources(action, body = {}) {
  try {
    const r = await api('/api/market/sources/' + action, body);
    if (r.message) toast(r.message);
  } catch (err) {
    toast(err.message, 'error');
    return false;
  }
  await refresh();
  return true;
}

qs('[data-add-source]').addEventListener('submit', async (e) => {
  e.preventDefault();
  const f = e.currentTarget;
  const btn = qs('button', f);
  btn.disabled = true;
  if (await sources('add', { url: f.elements.url.value.trim() })) f.reset();
  btn.disabled = false;
});
qs('[data-reset-sources]').addEventListener('click', () => { if (confirm('Go back to the default sources (and Packagist)?')) sources('reset'); });
qs('[data-packagist]').addEventListener('change', (e) => sources('packagist', { on: e.target.checked }));

// endregion

refresh();
