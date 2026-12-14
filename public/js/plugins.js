// The plugin marketplace: every source's plugins of every kind (phpxe components, libraries, desktop services, xepress
// plugins), search and filters, a plugin's details with Add/Remove for each of your apps that can take it; the
// Sources tab manages where plugins come from.
import { api, get, toast, watchJob, qs, qsa, load, save } from './ui.js';
import { esc, KIND_ICON, card, detailHead, removeQuestion, searchText, xepressHow as howXepress } from './listing.js';
let data = null;
let picked = '';
let tag = '';
let kind = load('xd-market-kind', '');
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
  drawKinds();
  drawTags();
  draw();
  drawSources();
}

function drawKinds() {
  const count = {};
  data.plugins.forEach((p) => { count[p.kind] = (count[p.kind] || 0) + 1; });
  if (kind && !count[kind]) kind = '';
  qs('[data-kinds]').innerHTML = `<button type="button" role="tab" aria-selected="${!kind}" data-kind="">All <span class="muted">${data.plugins.length}</span></button>`
    + Object.entries(data.kinds).filter(([k]) => count[k]).map(([k, label]) =>
      `<button type="button" role="tab" aria-selected="${k === kind}" data-kind="${esc(k)}">${KIND_ICON[k] || ''} ${esc(label)} <span class="muted">${count[k]}</span></button>`).join('');
  qsa('[data-kind]').forEach((b) => b.addEventListener('click', () => { kind = b.dataset.kind; save('xd-market-kind', kind); drawKinds(); draw(); }));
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
    if (kind && p.kind !== kind) return false;
    if (tag && !p.tags.includes(tag)) return false;
    if (sourceSel.value && p.source !== sourceSel.value) return false;
    if (appSel.value === '*' && !p.apps.length) return false;
    if (appSel.value && appSel.value !== '*' && !p.apps.some((a) => a.path === appSel.value)) return false;
    const text = searchText(p, data.kinds);
    return words.every((w) => text.includes(w));
  });
}

function draw() {
  const list = shown();
  grid.innerHTML = list.map((p) => card(p, data.kinds, {
    picked: p.key === picked,
    badge: p.apps.length ? `<span class="tag good-tag">in ${p.apps.length} app${p.apps.length === 1 ? '' : 's'}</span>` : '',
  })).join('') || '<li class="muted">No plugins match.</li>';
  qsa('[data-pick]', grid).forEach((b) => b.addEventListener('click', () => { picked = b.dataset.pick; draw(); }));
  drawDetail();
}

function drawDetail() {
  const p = data.plugins.find((x) => x.key === picked);
  detail.hidden = !p;
  if (!p) return;
  detail.innerHTML = detailHead(p, data.kinds) + (p.kind === 'xepress' ? xepressHow(p) : `<h3>Your apps</h3>${appsList(p)}`);
  qs('[data-close]', detail).addEventListener('click', () => { picked = ''; draw(); });
  qsa('[data-add]', detail).forEach((b) => b.addEventListener('click', () => change('/api/plugins/add', b.dataset.add, p, b)));
  qsa('[data-remove]', detail).forEach((b) => b.addEventListener('click', () => {
    const what = removeQuestion(p);
    if (confirm(what))
      change('/api/plugins/remove', b.dataset.remove, p, b);
  }));
}

// Your apps, each with Add/Remove where it can take this kind.
function appsList(p) {
  if (!data.apps.length) return '<p class="muted">Make or open an app first.</p>';
  const have = new Map(p.apps.map((a) => [a.path, a]));
  return `<ul class="market-apps">${data.apps.map((a) => {
    const h = have.get(a.path);
    let action;
    if (p.kind === 'service') {
      action = a.id === p.name ? '<span class="muted small">(this is it)</span>'
        : h ? `<span class="good small">${esc(h.version)} ✓</span><button type="button" class="small link-button danger-text" data-remove="${esc(a.path)}">Remove</button>`
          : a.desktop ? `<button type="button" class="small" data-add="${esc(a.path)}">Add</button>` : '<span class="muted small">not a phpxe-desktop app</span>';
    } else {
      action = h ? `<span class="good small">${esc(h.version)} ✓</span>${h.direct ? `<button type="button" class="small link-button danger-text" data-remove="${esc(a.path)}">Remove</button>` : '<span class="muted small">(through another package)</span>'}`
        : (a.installed ? `<button type="button" class="small" data-add="${esc(a.path)}">Add</button>` : '<span class="muted small">run composer install first</span>');
    }
    return `<li><a href="/project?p=${encodeURIComponent(a.path)}">${esc(a.name)}</a>${action}</li>`;
  }).join('')}</ul>`;
}

// xepress plugins: how, and which of your apps are xepress sites.
function xepressHow(p) {
  const sites = data.apps.filter((a) => a.xepress);
  return howXepress(p) + (sites.length ? `<p class="small muted">Your xepress sites: ${sites.map((a) => `<a href="/project?p=${encodeURIComponent(a.path)}">${esc(a.name)}</a>`).join(', ')}.</p>` : '');
}

async function change(url, app, p, btn) {
  btn.disabled = true;
  try {
    const r = await api(url, { p: app, name: p.name, kind: p.kind });
    if (r.message) toast(r.message);
    else {
      const job = await watchJob(r.job);
      if (job?.state === 'ok') toast(url.endsWith('add') ? `${p.title} is in the app${p.install === 'dev' ? ", and it's built again" : ''}.` : 'Removed.');
    }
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
