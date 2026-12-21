// The assistant: a drawer on every page (✨ Ask, or Ctrl+K). Typed commands ("run", "build notes", "stop", "pull",
// "open layout") are understood by xe-developer itself; anything else goes to the AI through xe-agent, which can look
// at your apps' files, run and build them, and propose changes you apply here. Everything it does goes through the
// same endpoints as the page's own buttons. The conversation lives in sessionStorage, so it follows you between pages.
import { api, get, toast, watchJob, qs } from './ui.js';
import { runInTerminal } from './terminal.js';

const KEY = 'xe-developer.assistant';
const OPEN_KEY = 'xe-developer.assistant.open';
const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const shq = (s) => "'" + String(s).replace(/'/g, "'\\''") + "'";

/** Where you are: the app (?p=) and the file open in the editor (?f=), read fresh each time (the editor changes ?f=). */
function here() {
  const url = new URL(location.href);
  const page = document.body.className.split(' ')[0] || '';
  return { p: url.searchParams.get('p') || '', f: url.searchParams.get('f') || '', page: page.replace(/-page$/, '') || location.pathname };
}

// region state

let chat = read();
function read() {
  try { const v = JSON.parse(sessionStorage.getItem(KEY) || '[]'); return Array.isArray(v) ? v : []; } catch { return []; }
}
function keep() {
  try { sessionStorage.setItem(KEY, JSON.stringify(chat.slice(-40))); } catch { /* full: older turns go */ chat = chat.slice(-10); }
}

// endregion

// region the drawer

const pill = document.createElement('button');
pill.type = 'button';
pill.className = 'ai-toggle';
pill.title = 'Ask the assistant, or type a command (Ctrl+K)';
pill.innerHTML = '<span aria-hidden="true">✨</span> Ask';

const drawer = document.createElement('aside');
drawer.className = 'ai-drawer';
drawer.hidden = true;
drawer.setAttribute('aria-label', 'Assistant');
drawer.innerHTML = `
  <header class="ai-head">
    <strong>✨ Assistant</strong>
    <span class="ai-where muted small" data-ai-where></span>
    <span class="term-spacer"></span>
    <button type="button" class="icon-button" data-ai-new title="Start a new conversation">New</button>
    <button type="button" class="icon-button" data-ai-close title="Close (Esc)">✕</button>
  </header>
  <p class="ai-status small" data-ai-status hidden></p>
  <div class="ai-log" data-ai-log></div>
  <form class="ai-input" data-ai-form>
    <textarea rows="3" data-ai-text placeholder="Ask, or type a command: run · build notes · stop · check · open layout · pull · push · commit &lt;message&gt;"></textarea>
    <div class="ai-input-bar">
      <span class="muted small">Enter sends · Shift+Enter new line</span>
      <button type="button" class="small" data-ai-ask title="Send to the AI even if it looks like a command">Ask the AI</button>
      <button type="submit" class="primary small" data-ai-send>Send</button>
    </div>
  </form>`;
document.body.append(pill, drawer);

const log = qs('[data-ai-log]', drawer);
const form = qs('[data-ai-form]', drawer);
const text = qs('[data-ai-text]', drawer);
const statusEl = qs('[data-ai-status]', drawer);

function open() {
  drawer.hidden = false;
  pill.hidden = true;
  document.documentElement.classList.add('ai-open');
  sessionStorage.setItem(OPEN_KEY, '1');
  const h = here();
  qs('[data-ai-where]', drawer).textContent = h.p ? h.p.split('/').pop() + (h.f ? ' · ' + h.f.split('/').pop() : '') : '';
  render();
  checkAgent();
  text.focus();
}
function close() {
  drawer.hidden = true;
  pill.hidden = false;
  document.documentElement.classList.remove('ai-open');
  sessionStorage.removeItem(OPEN_KEY);
}
pill.addEventListener('click', open);
qs('[data-ai-close]', drawer).addEventListener('click', close);
qs('[data-ai-new]', drawer).addEventListener('click', () => { chat = []; keep(); render(); text.focus(); });
document.addEventListener('keydown', (e) => {
  if ((e.ctrlKey || e.metaKey) && !e.shiftKey && !e.altKey && e.key.toLowerCase() === 'k') {
    e.preventDefault();
    e.stopPropagation();
    drawer.hidden ? open() : (document.activeElement === text ? close() : text.focus());
  }
  if (e.key === 'Escape' && !drawer.hidden && drawer.contains(document.activeElement)) close();
}, true);
text.addEventListener('keydown', (e) => {
  if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) { e.preventDefault(); form.requestSubmit(); }
});
form.addEventListener('submit', (e) => { e.preventDefault(); send(false); });
qs('[data-ai-ask]', drawer).addEventListener('click', () => send(true));

let agentState = null;
async function checkAgent() {
  try { agentState = await get('/api/assistant'); } catch { agentState = null; }
  statusEl.hidden = !agentState?.message;
  statusEl.textContent = agentState?.message || '';
}

// endregion

// region talking

let busy = false;

async function send(forceAsk, prompt) {
  const words = (prompt ?? text.value).trim();
  if (!words || busy) return;
  busy = true;
  if (prompt === undefined) text.value = '';
  const h = here();
  const history = chat.filter((m) => m.ask && m.reply).slice(-6).map((m) => ({ ask: m.ask, reply: m.reply }));
  const turn = { ask: words, reply: '', pending: true, started: Date.now() };
  chat.push(turn);
  render();
  try {
    const r = await api('/api/assistant', { prompt: words, history, p: h.p, f: h.f, page: h.page, ask: forceAsk });
    Object.assign(turn, {
      reply: r.reply || '', local: !!r.local, looked: r.looked || [], cost: r.cost_usd || 0, agent: r.agent || '',
      commands: (r.commands || []).map((a) => ({ ...a, state: 'todo' })),
      proposals: (r.proposals || []).map((a) => ({ ...a, state: 'todo' })),
    });
    if (!turn.reply && turn.local && !turn.commands.length && !turn.proposals.length) turn.reply = 'Nothing to do.';
  } catch (err) {
    turn.error = err.message;
    if (err.status === 503 || err.status === 403) checkAgent();
  } finally {
    delete turn.pending;
    busy = false;
    keep();
    render();
  }
  for (const a of turn.commands || []) await carryOut(turn, a);
}

// endregion

// region drawing

function render() {
  if (!chat.length) {
    log.innerHTML = `<div class="ai-empty">
      <p><strong>Commands</strong> (no AI needed): <code>run</code>, <code>run notes</code>, <code>build</code>, <code>stop</code>,
      <code>check</code>, <code>open layout.html</code>, <code>fetch</code>, <code>pull</code>, <code>push</code>,
      <code>commit fix the header</code>, <code>new branch x</code>, <code>install</code>.</p>
      <p><strong>Or ask</strong>: "make a card component for notes and use it on the home page", "why doesn't this compile?",
      "start a new to-do app called Groceries", "commit what I changed with a good message".</p>
      <p class="muted small">The AI works through xe-agent, with your own agents and budgets. It reads what it needs; changes wait for you to apply them.</p>
    </div>`;
    return;
  }
  log.innerHTML = chat.map((t, i) => `
    <div class="ai-turn">
      <div class="ai-you">${esc(t.ask)}</div>
      ${t.pending ? `<div class="ai-msg ai-wait"><span class="ai-dots"></span> Working on it…</div>` : ''}
      ${t.error ? `<div class="ai-msg ai-error">${esc(t.error)}</div>` : ''}
      ${t.looked?.length ? `<details class="ai-looked"><summary>Looked at ${t.looked.length} thing${t.looked.length === 1 ? '' : 's'}</summary><ul>${t.looked.map((l) => `<li>${esc(l)}</li>`).join('')}</ul></details>` : ''}
      ${t.reply ? `<div class="ai-msg">${prose(t.reply)}</div>` : ''}
      ${(t.commands || []).map((a, j) => commandLine(a, i, j)).join('')}
      ${(t.proposals || []).map((a, j) => card(a, i, j)).join('')}
      ${(t.proposals || []).filter((a) => a.state === 'todo').length > 1 ? `<div class="buttons ai-all"><button type="button" class="primary small" data-apply-all="${i}">Apply all ${t.proposals.filter((a) => a.state === 'todo').length}</button></div>` : ''}
      ${t.cost ? `<p class="muted small ai-cost">${esc(t.agent)} · $${Number(t.cost).toFixed(4)}</p>` : ''}
    </div>`).join('');
  log.scrollTop = log.scrollHeight;
}

/** The agent's plain text: paragraphs, `code` and ``` blocks. */
function prose(s) {
  return String(s).split(/```[a-z]*\n?/).map((part, i) => i % 2
    ? `<pre class="code">${esc(part.replace(/\n$/, ''))}</pre>`
    : part.split(/\n{2,}/).filter((x) => x.trim()).map((para) => `<p>${esc(para).replace(/`([^`]+)`/g, '<code>$1</code>').replace(/\n/g, '<br>')}</p>`).join('')).join('');
}

const STATE = { todo: '', doing: '…', done: '✓', failed: '✗', skipped: '–' };

function commandLine(a, i, j) {
  return `<div class="ai-cmd state-${a.state}">
    <span class="ai-mark">${STATE[a.state] || '▸'}</span>
    <span>${esc(a.summary)}${a.note ? ` <span class="muted">— ${esc(a.note)}</span>` : ''}</span>
    ${a.links ? a.links.map((l) => `<a class="small" href="${esc(l.href)}">${esc(l.label)}</a>`).join(' ') : ''}
    ${a.fix ? `<button type="button" class="link-button small" data-fix="${i}:c${j}">Ask to fix it</button>` : ''}
  </div>`;
}

function card(a, i, j) {
  const detail = a.type === 'write_file' && a.content !== undefined ? diffHtml(a.old ?? '', a.content, !a.exists)
    : a.type === 'git_commit' ? `<pre class="code">${esc(a.message)}${a.files?.length ? '\n\n' + esc(a.files.join('\n')) : ''}</pre>` : '';
  return `<div class="ai-card state-${a.state}">
    <div class="ai-card-head">
      <span class="ai-mark">${STATE[a.state] || ''}</span>
      <strong>${esc(a.summary)}</strong>
    </div>
    ${a.reason ? `<p class="muted small">${esc(a.reason)}</p>` : ''}
    ${detail ? `<details class="ai-detail"><summary>${a.type === 'write_file' ? (a.exists ? 'The changes' : 'The new file') : 'Details'}</summary>${detail}</details>` : ''}
    ${a.note ? `<p class="small ${a.state === 'failed' ? 'bad' : 'muted'}">${esc(a.note)}</p>` : ''}
    ${a.links ? `<p class="small">${a.links.map((l) => `<a href="${esc(l.href)}">${esc(l.label)}</a>`).join(' · ')}</p>` : ''}
    ${a.state === 'todo' ? `<div class="buttons"><button type="button" class="primary small" data-apply="${i}:${j}">Apply</button><button type="button" class="small" data-skip="${i}:${j}">Dismiss</button></div>` : ''}
    ${a.fix ? `<button type="button" class="link-button small" data-fix="${i}:${j}">Ask to fix it</button>` : ''}
  </div>`;
}

/** A line diff (common start and end kept out, the middle by longest common subsequence); big files show whole. */
function diffHtml(oldText, newText, isNew) {
  const a = oldText.split('\n');
  const b = newText.split('\n');
  if (isNew) return `<pre class="code ai-diff">${b.map((l) => `<span class="add">${esc(l) || ' '}</span>`).join('')}</pre>`;
  let s = 0;
  while (s < a.length && s < b.length && a[s] === b[s]) s++;
  let e = 0;
  while (e < a.length - s && e < b.length - s && a[a.length - 1 - e] === b[b.length - 1 - e]) e++;
  const am = a.slice(s, a.length - e);
  const bm = b.slice(s, b.length - e);
  const rows = [];
  if (am.length * bm.length > 4e6) {
    am.forEach((l) => rows.push(['del', l]));
    bm.forEach((l) => rows.push(['add', l]));
  } else {
    const n = am.length, m = bm.length;
    const L = Array.from({ length: n + 1 }, () => new Uint32Array(m + 1));
    for (let x = n - 1; x >= 0; x--) for (let y = m - 1; y >= 0; y--) L[x][y] = am[x] === bm[y] ? L[x + 1][y + 1] + 1 : Math.max(L[x + 1][y], L[x][y + 1]);
    let x = 0, y = 0;
    while (x < n || y < m) {
      if (x < n && y < m && am[x] === bm[y]) { rows.push(['same', am[x]]); x++; y++; }
      else if (y < m && (x >= n || L[x][y + 1] >= L[x + 1][y])) rows.push(['add', bm[y++]]);
      else rows.push(['del', am[x++]]);
    }
  }
  const ctx = 3;
  const before = a.slice(Math.max(0, s - ctx), s).map((l) => ['same', l]);
  const after = a.slice(a.length - e, a.length - e + ctx).map((l) => ['same', l]);
  const all = [...before, ...rows, ...after];
  const head = `<span class="hunk">@@ line ${s + 1}${s > ctx ? ` (${s - ctx} unchanged above)` : ''}</span>`;
  return `<pre class="code ai-diff">${head}${all.map(([k, l]) => `<span class="${k}">${k === 'add' ? '+' : k === 'del' ? '−' : ' '} ${esc(l)}</span>`).join('')}</pre>`;
}

log.addEventListener('click', async (e) => {
  const at = (s) => { const [i, j] = s.split(':'); return [chat[+i], j.startsWith('c') ? chat[+i].commands[+j.slice(1)] : chat[+i].proposals[+j]]; };
  const apply = e.target.closest('[data-apply]');
  const skip = e.target.closest('[data-skip]');
  const all = e.target.closest('[data-apply-all]');
  const fix = e.target.closest('[data-fix]');
  if (apply) { const [t, a] = at(apply.dataset.apply); await carryOut(t, a); }
  if (skip) { const [, a] = at(skip.dataset.skip); a.state = 'skipped'; keep(); render(); }
  if (all) {
    const t = chat[+all.dataset.applyAll];
    for (const a of t.proposals) {
      if (a.state !== 'todo') continue;
      await carryOut(t, a);
      if (a.state === 'failed') break;   // the rest may depend on it
    }
  }
  if (fix) { const [, a] = at(fix.dataset.fix); send(true, a.fix); }
});

// endregion

// region carrying it out

function set(a, state, note = '', extra = {}) {
  Object.assign(a, { state, note }, extra);
  keep();
  render();
}

/** Follows a job to its end (in the page's console too, when it has one and it's this app's). */
async function follow(id, a, p) {
  if (qs('[data-console]') && (!p || p === here().p)) watchJob(id);
  for (;;) {
    let job;
    try { job = await get(`/api/jobs/${encodeURIComponent(id)}?from=0`); } catch (err) { return { state: 'lost', log: err.message }; }
    if (job.state !== 'running') return job;
    a.note = 'running…';
    await new Promise((r) => setTimeout(r, 900));
  }
}
const lastLines = (s, n = 4) => String(s || '').trim().split('\n').slice(-n).join(' · ');

async function carryOut(turn, a) {
  if (a.state !== 'todo') return;
  set(a, 'doing');
  const p = a.project;
  const h = here();
  const project = (pp = p) => `/project?p=${encodeURIComponent(pp)}`;
  const edit = (f) => `/edit?p=${encodeURIComponent(p)}&f=${encodeURIComponent(f)}`;
  try {
    switch (a.type) {
      case 'run_app': {
        const r = await api('/api/projects/run', { p });
        if (r.terminal) {
          await runInTerminal(p === h.p ? r.terminal : `cd ${shq(p)} && ${r.terminal}`, r.title);
          return set(a, 'done', 'in a terminal below');
        }
        window.dispatchEvent(new CustomEvent('xe:run', { detail: { p, job: r.job } }));
        if (p === h.p && qs('[data-console]')) watchJob(r.job, { onDone: () => window.dispatchEvent(new CustomEvent('xe:run', { detail: { p, job: '' } })) });
        return set(a, 'done', r.already ? 'it was running already' : 'its window opens in a moment');
      }
      case 'serve_app': {
        // The web side of an app: PHP's own server on it; the page's 🌐 Serve shows it once it answers.
        const r = await api('/api/projects/serve', { p });
        window.dispatchEvent(new CustomEvent('xe:run', { detail: { p, job: r.job, web: true, url: r.url, show: p === h.p ? r.show : 'none' } }));
        return set(a, 'done', r.already ? `it was serving already at ${r.url}` : `PHP's server starts at ${r.url}`);
      }
      case 'stop_app': {
        if (!a.job && !a.serve) return set(a, 'skipped', "it isn't running");
        if (a.job) {
          await api('/api/jobs/stop', { id: a.job });
          window.dispatchEvent(new CustomEvent('xe:run', { detail: { p, job: '' } }));
        }
        if (a.serve) {
          await api('/api/jobs/stop', { id: a.serve });
          window.dispatchEvent(new CustomEvent('xe:run', { detail: { p, job: '', web: true } }));
        }
        return set(a, 'done');
      }
      case 'build_app':
      case 'install_packages':
      case 'fetch':
      case 'git_pull':
      case 'git_push': {
        const url = { build_app: '/api/projects/build', install_packages: '/api/projects/install', fetch: '/api/git/fetch', git_pull: '/api/git/pull', git_push: '/api/git/push' }[a.type];
        const r = await api(url, { p });
        const job = await follow(r.job, a, p);
        if (job.state === 'ok') return set(a, 'done', a.type === 'build_app' ? lastLines(job.log, 1) : '');
        return set(a, 'failed', lastLines(job.log), { fix: a.type === 'build_app' ? `Building ${a.app} failed:\n${String(job.log || '').slice(-3000)}\n\nWhat's wrong, and can you fix it?` : '' });
      }
      case 'add_package':
      case 'clone_repo': {
        const r = a.type === 'add_package'
          ? await api('/api/projects/require', { p, package: a.name, dev: !!a.dev })
          : await api('/api/projects/clone-into', { p, repo: a.name, path: a.path, ref: a.ref || '' });
        const job = await follow(r.job, a, p);
        if (job.state === 'ok') {
          window.dispatchEvent(new CustomEvent('xe:files-changed', { detail: { p } }));
          return set(a, 'done', lastLines(job.log, 1));
        }
        return set(a, 'failed', lastLines(job.log), { fix: `${a.summary} failed:\n${String(job.log || '').slice(-3000)}\n\nWhat went wrong, and what should we do instead?` });
      }
      case 'check_app': {
        const c = await api('/api/check', { p });
        if (c.ok === null) return set(a, 'skipped', c.out);
        if (c.ok) return set(a, 'done', 'it compiles');
        return set(a, 'failed', `${c.errors.length || 'some'} problem${c.errors.length === 1 ? '' : 's'}`, {
          links: c.errors.slice(0, 5).map((er) => ({ label: `${er.file}:${er.line}`, href: edit(er.file) })),
          fix: `The check of ${a.app} fails:\n${String(c.out).slice(-3000)}\n\nFix it.`,
        });
      }
      case 'open': {
        if (a.path && p === h.p && location.pathname === '/edit') {
          window.dispatchEvent(new CustomEvent('xe:open-file', { detail: { p, f: a.path } }));
          return set(a, 'done');
        }
        set(a, 'done');
        location.href = a.path ? edit(a.path) : project();
        return;
      }
      case 'write_file': {
        const r = await api('/api/file', { p, f: a.path, content: a.content });
        window.dispatchEvent(new CustomEvent('xe:files-changed', { detail: { p, paths: [a.path], check: r.check } }));
        const links = [{ label: 'Open it', href: edit(a.path) }];
        if (r.check && r.check.ok === false) {
          return set(a, 'done', `saved, but the app doesn't compile now (${r.check.errors.length || 'some'} problem${r.check.errors.length === 1 ? '' : 's'})`, {
            links: [...links, ...r.check.errors.slice(0, 4).map((er) => ({ label: `${er.file}:${er.line}`, href: edit(er.file) }))],
            fix: `After writing ${a.path}, ${a.app} doesn't compile:\n${String(r.check.out).slice(-3000)}\n\nFix it.`,
          });
        }
        return set(a, 'done', r.check?.ok ? 'saved; it compiles' : 'saved', { links, content: undefined, old: undefined, kept: true });
      }
      case 'delete_file': {
        await api('/api/files/delete', { p, f: a.path });
        window.dispatchEvent(new CustomEvent('xe:files-changed', { detail: { p, paths: [a.path], deleted: true } }));
        return set(a, 'done', 'deleted');
      }
      case 'git_commit': {
        const r = await api('/api/git/commit', a.files?.length ? { p, message: a.message, files: a.files } : { p, message: a.message });
        return set(a, 'done', r.message || 'committed');
      }
      case 'git_branch': {
        const r = await api('/api/git/branch', { p, name: a.name });
        return set(a, 'done', r.message || '');
      }
      case 'new_project': {
        const r = await api('/api/projects/new', { template: a.template, folder: a.folder, name: a.name, id: a.app_id });
        const job = await follow(r.job, a);
        if (job.state !== 'ok') return set(a, 'failed', lastLines(job.log));
        return set(a, 'done', 'made and added to your apps', { links: [{ label: `Open ${a.name}`, href: project(a.folder) }] });
      }
    }
    set(a, 'failed', "xe-developer doesn't know how to do that.");
  } catch (err) {
    set(a, 'failed', err.message);
  }
}

// endregion

// A conversation interrupted by a page change (an "open" command): its unfinished turn can't come back.
for (const t of chat) if (t.pending) { delete t.pending; t.error ||= 'The page changed before the answer came: ask again.'; }
for (const t of chat) {
  for (const a of t.commands || []) if (a.state === 'doing' || a.state === 'todo') a.state = 'skipped';
  for (const a of t.proposals || []) if (a.state === 'doing') { a.state = 'todo'; a.note = 'interrupted: check before applying again'; }
}
if (sessionStorage.getItem(OPEN_KEY)) open();
