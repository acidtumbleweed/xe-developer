// The Git tab of an app's page: what changed (with diffs), commit, pull/push/fetch, branches, recent commits,
// starting a repository and putting it on GitHub. Anything the buttons don't cover: the terminal (Ctrl+`).
import { api, get, toast, watchJob, qs, qsa } from './ui.js';
import { runInTerminal } from './terminal.js';

const p = qs('[data-project]').dataset.project;
const panel = () => qs('[data-panel="git"]');
const box = () => qs('[data-git]');
const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
let status = null;
let openDiff = '';
let busy = false;

export async function loadGit() {
  try {
    status = await get('/api/git?p=' + encodeURIComponent(p));
  } catch (err) {
    box().innerHTML = `<p class="bad">${esc(err.message)}</p>`;
    return;
  }
  render();
}

function render() {
  const s = status;
  if (!s.available) {
    box().innerHTML = `<section class="card"><p>Git isn't installed. On Ubuntu: <code>sudo apt install git</code>, then come back.</p></section>`;
    return;
  }
  if (!s.repo) {
    box().innerHTML = `
      <section class="card">
        <div class="card-head"><h2>Not a Git repository</h2></div>
        <p class="muted">Start one to keep a history of your changes, try ideas on branches, and put the app on GitHub.</p>
        <div class="buttons"><button type="button" class="primary" data-git-init>Start a repository</button></div>
      </section>
      ${identityCard(s)}`;
    wire();
    return;
  }

  const files = s.files;
  const where = s.detached ? `<span class="warn">no branch (at ${esc(s.commit)})</span>` : `<strong>${esc(s.branch)}</strong>`;
  const sync = !s.upstream
    ? (s.remotes.length ? '<span class="muted">not pushed yet</span>' : '<span class="muted">only on this computer</span>')
    : `<span class="muted">↔ ${esc(s.upstream)}</span>` + (s.ahead ? ` <span class="tag">${s.ahead} to push</span>` : '') + (s.behind ? ` <span class="tag warn">${s.behind} to pull</span>` : '') + (!s.ahead && !s.behind ? ' <span class="good small">up to date</span>' : '');
  const remote = s.remotes[0];

  box().innerHTML = `
    <section class="card git-bar">
      <div class="git-where">
        <span class="git-branch-icon" aria-hidden="true">⎇</span> ${where} ${sync}
        ${s.state ? `<span class="tag warn">${esc(s.state)}: finish it in the terminal</span>` : ''}
      </div>
      <div class="buttons">
        ${remote ? `
          <button type="button" data-git-job="fetch" title="git fetch: see what's new on ${esc(remote.name)} without changing anything">Fetch</button>
          <button type="button" data-git-job="pull" title="git pull">↓ Pull</button>
          <button type="button" data-git-job="push" title="git push${s.upstream ? '' : ' (sets it up the first time)'}">↑ Push</button>
          ${remote.web ? `<a class="button" href="${esc(remote.web)}" target="_blank" rel="noopener" data-external>On GitHub ↗</a>` : ''}`
        : (s.github ? '<button type="button" class="primary" data-publish-open>Put it on GitHub…</button>' : '')}
        <button type="button" data-git-terminal title="A terminal in this app's folder">›_ Terminal</button>
        <button type="button" class="icon-button" data-git-refresh title="Look again">↻</button>
      </div>
    </section>

    <form class="card publish" data-publish hidden>
      <div class="card-head"><h2>Put it on GitHub</h2></div>
      <p class="muted small">Makes a repository on your GitHub account (or <code>organisation/name</code>), adds it as <code>origin</code>, pushes ${esc(s.branch || 'this branch')} and gives it the topic <code>built-with-phpxe</code> (how repositories built with phpxe are found). Uses the GitHub CLI: sign in on the GitHub page first.</p>
      <div class="row">
        <input type="text" name="name" value="${esc(panel().dataset.githubName)}" spellcheck="false" required aria-label="Repository name">
        <label class="check"><input type="checkbox" name="private" checked> Private</label>
        <button type="submit" class="primary">Create and push</button>
      </div>
    </form>

    <div class="columns git-columns">
      <section class="card">
        <div class="card-head"><h2>Changes</h2><span class="muted small">${files.length ? files.length + ' file' + (files.length === 1 ? '' : 's') : ''}</span></div>
        ${files.length ? `
          <label class="check select-all"><input type="checkbox" data-all checked> All</label>
          <ul class="git-files">${files.map((f) => `
            <li class="git-file ${esc(f.state)}">
              <label class="check"><input type="checkbox" value="${esc(f.path)}" checked></label>
              <button type="button" class="git-file-name" data-diff="${esc(f.path)}" title="${esc(f.from ? f.from + ' → ' + f.path : f.path)}">${esc(f.path)}</button>
              <span class="git-state" title="${esc(f.label)}">${esc(f.label)}</span>
              ${f.state === 'conflict' ? '' : f.state === 'new' || f.state === 'added'
                ? `<button type="button" class="icon-button" data-delete-new="${esc(f.path)}" title="Delete this new file (it isn't in any commit)">🗑</button>`
                : `<button type="button" class="icon-button" data-discard="${esc(f.path)}" title="Throw away these changes">↶</button>`}
            </li>
            ${openDiff === f.path ? '<li class="git-diff-row"><pre class="git-diff" data-diff-box>Loading…</pre></li>' : ''}`).join('')}
          </ul>
          <form class="git-commit" data-commit>
            <textarea name="message" rows="3" placeholder="What changed (the first line is the summary)" required></textarea>
            <div class="buttons">
              <button type="submit" class="primary">Commit</button>
              ${remote ? '<button type="submit" data-and-push>Commit &amp; push</button>' : ''}
              <span class="spacer"></span>
              <button type="button" class="danger" data-discard-all title="Every file back to how it was at the last commit">Throw away all changes…</button>
            </div>
          </form>`
        : '<p class="muted">Nothing to commit: everything is saved in Git.</p>'}
      </section>

      <div class="stack">
        <section class="card">
          <div class="card-head"><h2>Branches</h2></div>
          <form class="row" data-new-branch>
            <input type="text" name="name" placeholder="new-branch" spellcheck="false" required aria-label="New branch name">
            <button type="submit">Make it and switch</button>
          </form>
          <ul class="git-branches">${s.branches.filter((b) => !b.remote).map((b) => `
            <li class="${b.current ? 'current' : ''}">
              <span class="git-branch-name">${b.current ? '● ' : ''}${esc(b.name)}</span>
              <span class="muted small">${esc(b.date)}</span>
              ${b.current ? '' : `
                <button type="button" class="small" data-switch="${esc(b.name)}">Switch</button>
                <button type="button" class="icon-button danger-text" data-delete-branch="${esc(b.name)}" title="Delete this branch">✕</button>`}
            </li>`).join('')}
          </ul>
          ${s.branches.some((b) => b.remote) ? `
            <details class="git-remote-branches">
              <summary class="muted small">On ${esc(remote?.name || 'the remote')} (${s.branches.filter((b) => b.remote).length})</summary>
              <ul class="git-branches">${s.branches.filter((b) => b.remote).map((b) => `
                <li><span class="git-branch-name">${esc(b.name)}</span><span class="muted small">${esc(b.date)}</span>
                  ${s.branches.some((l) => !l.remote && l.name === b.name.replace(/^[^/]+\//, '')) ? '' : `<button type="button" class="small" data-switch="${esc(b.name.replace(/^[^/]+\//, ''))}" title="A local branch that follows it">Check out</button>`}</li>`).join('')}
              </ul>
            </details>` : ''}
        </section>

        <section class="card">
          <div class="card-head"><h2>Recent commits</h2></div>
          ${s.log.length ? `<ul class="git-log">${s.log.map((c) => `
            <li><code>${esc(c.hash)}</code> <span class="git-subject">${esc(c.subject)}</span><span class="muted small">${esc(c.author)} · ${esc(c.date)}</span></li>`).join('')}</ul>`
          : '<p class="muted">No commits yet.</p>'}
        </section>

        ${identityCard(s)}
      </div>
    </div>`;
  wire();
  if (openDiff) showDiff(openDiff);
}

function identityCard(s) {
  const id = s.identity || { name: '', email: '' };
  const missing = !id.name || !id.email;
  return `
    <${missing ? 'section' : 'details'} class="card identity">
      ${missing ? '<div class="card-head"><h2>Who you are</h2></div><p class="muted small">Git writes a name and email into every commit. Saved for all your repositories (git config --global).</p>'
        : `<summary>Commits as <strong>${esc(id.name)}</strong> &lt;${esc(id.email)}&gt;</summary>`}
      <form class="row" data-identity>
        <input type="text" name="name" value="${esc(id.name)}" placeholder="Your name" required aria-label="Name">
        <input type="email" name="email" value="${esc(id.email)}" placeholder="you@example.com" required aria-label="Email">
        <button type="submit">Save</button>
      </form>
    </${missing ? 'section' : 'details'}>`;
}

async function act(url, body, done) {
  if (busy) return;
  busy = true;
  try {
    const r = await api(url, { p, ...body });
    if (r.message) toast(r.message);
    if (done) done(r);
  } catch (err) {
    toast(err.message, 'error');
  } finally {
    busy = false;
  }
  await loadGit();
}

async function gitJob(kind, body = {}) {
  try {
    const r = await api('/api/git/' + kind, { p, ...body });
    const job = await watchJob(r.job);
    if (job?.state === 'ok') toast({ pull: 'Pulled.', push: 'Pushed.', fetch: 'Fetched.', publish: 'It\'s on GitHub.' }[kind] || 'Done.');
    else if (job?.state === 'failed') toast('That didn\'t work: the console says why. Sign-in problems: sign in on the GitHub page.', 'error');
  } catch (err) {
    toast(err.message, 'error');
  }
  await loadGit();
}

async function showDiff(path) {
  const pre = qs('[data-diff-box]', box());
  if (!pre) return;
  try {
    const r = await get('/api/git/diff?p=' + encodeURIComponent(p) + '&f=' + encodeURIComponent(path));
    pre.innerHTML = r.diff ? r.diff.split('\n').map((l) => {
      const cls = l.startsWith('+++') || l.startsWith('---') ? 'meta' : l.startsWith('@@') ? 'hunk' : l.startsWith('+') ? 'add' : l.startsWith('-') ? 'del' : l.startsWith('diff ') || l.startsWith('index ') || l.startsWith('new file') ? 'meta' : '';
      return `<span class="${cls}">${esc(l)}</span>`;
    }).join('\n') : '<span class="muted">No text changes (a binary file, or only its mode changed).</span>';
  } catch (err) {
    pre.textContent = err.message;
  }
}

function wire() {
  const root = box();
  qs('[data-git-init]', root)?.addEventListener('click', () => act('/api/git/init', {}));
  qs('[data-git-refresh]', root)?.addEventListener('click', () => loadGit());
  qs('[data-git-terminal]', root)?.addEventListener('click', () => runInTerminal('git status', 'git'));
  qsa('[data-git-job]', root).forEach((b) => b.addEventListener('click', () => gitJob(b.dataset.gitJob)));

  qs('[data-publish-open]', root)?.addEventListener('click', () => {
    const f = qs('[data-publish]', root);
    f.hidden = !f.hidden;
    if (!f.hidden) f.elements.name.focus();
  });
  qs('[data-publish]', root)?.addEventListener('submit', (e) => {
    e.preventDefault();
    const f = e.currentTarget;
    if (!status.identity?.name) return toast('Set your name and email for Git first (below).', 'error');
    if (!status.log.length) return toast('Make a first commit first: GitHub gets what you\'ve committed.', 'error');
    gitJob('publish', { name: f.elements.name.value.trim(), private: f.elements.private.checked });
  });

  const all = qs('[data-all]', root);
  const ticks = qsa('.git-files input[type=checkbox]', root);
  all?.addEventListener('change', () => ticks.forEach((t) => { t.checked = all.checked; }));
  ticks.forEach((t) => t.addEventListener('change', () => {
    all.checked = ticks.every((x) => x.checked);
    all.indeterminate = !all.checked && ticks.some((x) => x.checked);
  }));

  qsa('[data-diff]', root).forEach((b) => b.addEventListener('click', () => {
    openDiff = openDiff === b.dataset.diff ? '' : b.dataset.diff;
    const checked = new Set(ticks.filter((t) => t.checked).map((t) => t.value));
    const msg = qs('[data-commit] textarea', root)?.value || '';
    render();
    qsa('.git-files input[type=checkbox]', box()).forEach((t) => { t.checked = checked.has(t.value); });
    const ta = qs('[data-commit] textarea', box());
    if (ta) ta.value = msg;
  }));
  qsa('[data-discard]', root).forEach((b) => b.addEventListener('click', () => {
    if (confirm(`Throw away your changes to ${b.dataset.discard}? It goes back to how it was at the last commit.`))
      act('/api/git/discard', { f: b.dataset.discard });
  }));
  qsa('[data-delete-new]', root).forEach((b) => b.addEventListener('click', () => {
    if (confirm(`Delete the new file ${b.dataset.deleteNew}? It isn't in any commit, so it can't be brought back.`))
      act('/api/git/discard', { f: b.dataset.deleteNew, new: 1 });
  }));
  qs('[data-discard-all]', root)?.addEventListener('click', () => {
    const files = status?.files || [];
    const isNew = (f) => f.state === 'new' || f.state === 'added';
    const fresh = files.filter(isNew).length;
    const changed = files.length - fresh;
    const word = (n, one) => `${n} ${one}${n === 1 ? '' : 's'}`;
    if (changed && !confirm(`Throw away the changes to ${word(changed, 'file')}? They go back to how they were at the last commit. This can't be undone.`)) return;
    let withNew = false;
    if (fresh) {
      withNew = confirm(`${changed ? 'Also delete' : 'Delete'} the ${word(fresh, 'new file')} (${files.filter(isNew).slice(0, 5).map((f) => f.path).join(', ')}${fresh > 5 ? ', …' : ''})?\n\nOK deletes them for good. Cancel keeps them${changed ? ' and only throws away the changes' : ''}.`);
      if (!changed && !withNew) return;
    }
    act('/api/git/discard-all', { new: withNew ? 1 : 0 });
  });

  let andPush = false;
  qs('[data-and-push]', root)?.addEventListener('click', () => { andPush = true; });
  qs('[data-commit]', root)?.addEventListener('submit', (e) => {
    e.preventDefault();
    const picked = ticks.filter((t) => t.checked).map((t) => t.value);
    const files = picked.length === ticks.length ? null : picked;
    const push = andPush;
    andPush = false;
    act('/api/git/commit', { message: e.currentTarget.elements.message.value, files }, () => { if (push) gitJob('push'); });
  });

  qs('[data-new-branch]', root)?.addEventListener('submit', (e) => {
    e.preventDefault();
    act('/api/git/branch', { name: e.currentTarget.elements.name.value.trim() });
  });
  qsa('[data-switch]', root).forEach((b) => b.addEventListener('click', () => act('/api/git/switch', { name: b.dataset.switch }, () => {
    document.dispatchEvent(new CustomEvent('xd-files-changed'));
  })));
  qsa('[data-delete-branch]', root).forEach((b) => b.addEventListener('click', () => {
    if (!confirm(`Delete the branch ${b.dataset.deleteBranch}?`)) return;
    act('/api/git/delete-branch', { name: b.dataset.deleteBranch }).catch(() => {});
  }));
  qs('[data-identity]', root)?.addEventListener('submit', (e) => {
    e.preventDefault();
    const f = e.currentTarget.elements;
    act('/api/git/identity', { name: f.name.value.trim(), email: f.email.value.trim() });
  });
}
