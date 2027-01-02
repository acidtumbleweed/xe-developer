// What every page shares: talking to the app, messages, the folder picker, the sidebar and the job console.

/** POSTs JSON; an { error } answer throws it (with the answer as err.data). */
export async function api(url, body) {
  const res = await fetch(url, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'X-Xe-Developer': '1' },
    body: JSON.stringify(body ?? {}),
  });
  return answer(res);
}

export async function get(url) {
  return answer(await fetch(url, { headers: { Accept: 'application/json' } }));
}

async function answer(res) {
  let data = null;
  try { data = await res.json(); } catch { /* not JSON */ }
  if (!res.ok || data?.error) {
    const err = new Error(data?.error || `${res.status} ${res.statusText}`);
    err.data = data;
    err.status = res.status;
    throw err;
  }
  return data;
}

let toastTimer = 0;
export function toast(text, kind = '') {
  const el = document.querySelector('.toast');
  if (!el) return;
  el.textContent = text;
  el.className = 'toast' + (kind ? ' ' + kind : '');
  el.hidden = false;
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => { el.hidden = true; }, kind === 'error' ? 7000 : 3500);
}

export const desktop = () => !!window.phpxe;

/** A boolean printed by a template into a data- attribute (true/false, or 1/empty) read back. */
export const truthy = (v) => v !== undefined && v !== '' && v !== '0' && v !== 'false';

/** A folder from the desktop's picker (typed, in a browser). Null when cancelled. */
export async function pickFolder(title, path) {
  if (desktop()) {
    const paths = await window.phpxe.dialog.open({ directory: true, title, path });
    return paths && paths.length ? paths[0] : null;
  }
  const typed = window.prompt(title + ' (full path)', path || '');
  return typed ? typed.trim() : null;
}

/** parent + name, joined with the separator the parent is written with (C:\dev\name on Windows, /home/you/name). */
export function joinPath(parent, name) {
  const p = String(parent || '').trim();
  const sep = p.includes('\\') && !p.includes('/') ? '\\' : '/';
  return p.replace(/[\\/]+$/, '') + sep + name;
}

export const qs = (sel, root = document) => root.querySelector(sel);
export const qsa = (sel, root = document) => [...root.querySelectorAll(sel)];

export function load(key, fallback) {
  try { const v = localStorage.getItem(key); return v === null ? fallback : JSON.parse(v); } catch { return fallback; }
}
export function save(key, value) {
  try { localStorage.setItem(key, JSON.stringify(value)); } catch { /* private mode */ }
}

// region job console

const STATES = { running: 'Running', ok: 'Done', failed: 'Failed', stopped: 'Stopped', lost: 'Ended' };
let watching = 0;

/**
 * The job console (components/job-console.html). Never just `[data-console]`: the project page's root carries
 * data-console="true|false" (is it a console app), comes first, and a job's log then went into a panel left hidden.
 */
export const CONSOLE = 'section.console[data-console]';

/**
 * Shows a job's output in the page's console as it comes. Resolves with the finished job (or the running one when
 * another is shown in its place). opts.onDone(job) runs once it ends.
 */
export function watchJob(id, opts = {}) {
  const box = qs(CONSOLE);
  if (!box) return Promise.resolve(null);
  const token = ++watching;
  const log = qs('[data-console-log]', box);
  const state = qs('[data-console-state]', box);
  const title = qs('[data-console-title]', box);
  const stop = qs('[data-console-stop]', box);
  const next = qs('[data-console-next]', box);
  log.textContent = '';
  next.hidden = true;
  box.hidden = false;
  box.classList.remove('minimised');
  let from = 0;
  stop.onclick = async () => {
    stop.disabled = true;
    try { await api('/api/jobs/stop', { id }); } catch (err) { toast(err.message, 'error'); }
    stop.disabled = false;
  };
  return new Promise((resolve) => {
    const tick = async () => {
      if (token !== watching) return resolve(null);
      let job;
      try {
        job = await get(`/api/jobs/${encodeURIComponent(id)}?from=${from}`);
      } catch (err) {
        state.textContent = 'Lost';
        log.textContent += '\n' + err.message;
        return resolve(null);
      }
      title.textContent = job.title;
      state.textContent = STATES[job.state] || job.state;
      state.className = 'console-state state-' + job.state;
      stop.hidden = job.state !== 'running';
      if (job.log) {
        const atBottom = log.scrollTop + log.clientHeight >= log.scrollHeight - 8;
        log.textContent += job.log;
        if (atBottom) log.scrollTop = log.scrollHeight;
      }
      from = job.next;
      if (job.state === 'running') return setTimeout(tick, job.log ? 250 : 600);
      if (job.url && opts.nextLabel) {
        next.href = job.url;
        next.textContent = opts.nextLabel;
        next.hidden = false;
      }
      opts.onDone?.(job);
      resolve(job);
    };
    tick();
  });
}

function wireConsole() {
  const box = qs(CONSOLE);
  if (!box) return;
  qs('[data-console-close]', box).addEventListener('click', () => { box.hidden = true; watching++; });
  document.addEventListener('click', (e) => {
    const row = e.target.closest('[data-show-job]');
    if (row) watchJob(row.dataset.showJob);
  });
}

// endregion

// region sidebar

/** Adds an app by its folder; an xepress checkout without a manifest is offered to become one. */
export async function openApp(path) {
  try {
    const r = await api('/api/projects/add', { path });
    location.href = r.url;
  } catch (err) {
    const d = err.data;
    if (d?.canMake) {
      const name = window.prompt(`${d.path} is an xepress checkout without a phpxe-desktop.json.\nMake it a desktop app? Its name:`, d.suggest.name);
      if (!name) return;
      const id = window.prompt('Its id (reverse-DNS, unique to it):', d.suggest.id);
      if (!id) return;
      try {
        const r = await api('/api/projects/add', { path: d.path, make: true, name, id });
        location.href = r.url;
      } catch (e2) { toast(e2.message, 'error'); }
      return;
    }
    toast(err.message, 'error');
  }
}

// Each app's Git state in the sidebar, as of its last fetch. Green ✓ only when all is done: nothing to commit, push or
// release. ✎ = changes not committed, ↑ = commits not pushed, ◆n = pushed but n commits since the last release (tag),
// ↓ = behind. Most urgent first: behind/diverged, then uncommitted, unpushed, unreleased.
// The row: green only then, blue when only a release is left, yellow for anything else.
const SYNC_TEXT = {
  current: () => '',
  behind: (s) => `↓${s.behind}`,
  ahead: (s) => `↑${s.ahead}`,
  diverged: (s) => `↑${s.ahead} ↓${s.behind}`,
  local: () => 'local',
};
function syncTitle(s) {
  const on = s.branch ? `${s.branch}` : 'no branch';
  const when = s.fetched ? ` Last fetched ${new Date(s.fetched * 1000).toLocaleString()}.` : ' Never fetched.';
  const what = {
    current: `Up to date with ${s.upstream}.`,
    behind: `Out of date: ${s.behind} commit${s.behind === 1 ? '' : 's'} on ${s.upstream} to pull.`,
    ahead: `${s.ahead} commit${s.ahead === 1 ? '' : 's'} not pushed to ${s.upstream} yet.`,
    diverged: `Out of date: ${s.behind} to pull and ${s.ahead} of its own (pull it on its page).`,
    local: 'Its branch doesn\'t follow one on a remote.',
  }[s.state];
  const rel = s.tag ? (s.unreleased ? ` ${s.unreleased} commit${s.unreleased === 1 ? '' : 's'} since ${s.tag} (not released).` : ` Released (${s.tag}).`) : '';
  return `${on}: ${what}${s.changed ? ' Has changes not committed.' : ''}${rel}${s.state === 'local' ? '' : when}`;
}
function syncLook(s) {
  if (s.state === 'behind' || s.state === 'diverged') return s.state;
  if (s.changed) return 'changed';
  if (s.state === 'ahead') return 'ahead';
  if (s.state === 'current' && s.unreleased) return 'unreleased';
  return s.state;
}

/** Colours the app's row: green when nothing is left (committed, pushed, released), blue when only a release is, yellow otherwise. */
function markRow(mark, s) {
  const row = mark.closest('.app-link');
  if (!row) return;
  row.classList.remove('sync-current', 'sync-pending', 'sync-unreleased');
  if (!s || s.state === 'none') return;
  const look = syncLook(s);
  row.classList.add(look === 'current' ? 'sync-current' : look === 'unreleased' ? 'sync-unreleased' : 'sync-pending');
}

async function loadSync() {
  const marks = qsa('[data-sync]');
  if (!marks.length) return;
  let r;
  try { r = await get('/api/git/summary'); } catch { return; }
  for (const m of marks) {
    const s = r.apps[m.dataset.sync];
    const link = m.closest('a');
    markRow(m, s);
    if (!s || s.state === 'none') {
      m.hidden = true;
      if (link) link.title = m.dataset.sync;
      continue;
    }
    const look = syncLook(s);
    const text = look === 'changed' ? `✎${s.ahead ? ` ↑${s.ahead}` : ''}` : look === 'unreleased' ? `◆${s.unreleased}` : [SYNC_TEXT[s.state](s), s.changed ? '✎' : ''].filter(Boolean).join(' ');
    m.className = `sync ${look}`;
    m.textContent = text;
    m.hidden = !text;
    if (link) link.title = `${m.dataset.sync}\n${syncTitle(s)}`;
  }
}

async function syncAll(url) {
  const buttons = qsa('[data-fetch-all], [data-pull-all]');
  buttons.forEach((b) => { b.disabled = true; });
  try {
    const r = await api(url);
    await watchJob(r.job);
  } catch (err) {
    toast(err.message, 'error');
  } finally {
    buttons.forEach((b) => { b.disabled = false; });
    loadSync();
  }
}

function wireSidebar() {
  qsa('[data-open-app]').forEach((b) => b.addEventListener('click', async () => {
    const path = await pickFolder('Open an app\'s folder');
    if (path) openApp(path);
  }));
  qsa('[data-fetch-all]').forEach((b) => b.addEventListener('click', () => syncAll('/api/git/fetch-all')));
  qsa('[data-pull-all]').forEach((b) => b.addEventListener('click', () => syncAll('/api/git/pull-all')));
  loadSync();
  // Groups open or folded as you left them; the one with the app you're on is always open.
  const folded = load('xd-folded-groups', []);
  qsa('[data-app-group]').forEach((g) => {
    if (folded.includes(g.dataset.appGroup) && !qs('.app-link.active', g)) g.open = false;
    g.addEventListener('toggle', () => {
      if (qs('.sidebar.filtering')) return;
      save('xd-folded-groups', qsa('[data-app-group]').filter((x) => !x.open).map((x) => x.dataset.appGroup));
    });
  });
  const filter = qs('[data-apps-filter]');
  filter?.addEventListener('input', () => {
    const words = filter.value.toLowerCase().split(/\s+/).filter(Boolean);
    const bar = qs('.sidebar');
    bar.classList.toggle('filtering', words.length > 0);
    let any = false;
    qsa('[data-app-group]').forEach((g) => {
      let n = 0;
      qsa('.app-link', g).forEach((li) => {
        const hit = words.every((w) => li.dataset.appName.toLowerCase().includes(w));
        li.hidden = !hit;
        if (hit) n++;
      });
      g.hidden = words.length > 0 && n === 0;
      if (words.length) g.open = true;
      any ||= n > 0;
    });
    if (!words.length) qsa('[data-app-group]').forEach((g) => { g.open = !load('xd-folded-groups', []).includes(g.dataset.appGroup) || !!qs('.app-link.active', g); });
    const none = qs('[data-apps-none]');
    if (none) none.hidden = any;
  });
  filter?.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') { filter.value = ''; filter.dispatchEvent(new Event('input')); }
    if (e.key === 'Enter') { const first = qsa('.app-link').find((li) => !li.hidden); if (first) location.href = qs('a', first).href; }
  });
  qsa('[data-forget]').forEach((b) => b.addEventListener('click', async () => {
    await api('/api/projects/remove', { path: b.dataset.forget });
    b.closest('li').remove();
  }));
}

// endregion

wireConsole();
wireSidebar();
