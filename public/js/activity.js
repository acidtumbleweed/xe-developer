// Activity: GitHub across every repository. Runs in progress, open pull requests (merge / close), recent runs
// (re-run, cancel, jobs and steps, logs), starting a workflow with its inputs, and the repositories watched.
// Asks /api/activity every EVERY seconds while the page is open and visible; the server asks GitHub with ETags.
import { api, get, toast, qs, qsa, load, save, truthy } from './ui.js';

const root = qs('[data-activity]');
const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const EVERY = Math.max(10, Number(root?.dataset.every) || 30) * 1000;
let snap = null;
let timer = 0;
let busy = false;
const openJobs = new Set(); // "repo#run" rows showing their jobs
const jobsCache = new Map();

if (root && truthy(root.dataset.gh)) start();

// region helpers

function ago(iso) {
  if (!iso) return '';
  const s = Math.max(0, (Date.now() - new Date(iso).getTime()) / 1000);
  if (s < 60) return 'just now';
  if (s < 3600) return `${Math.floor(s / 60)} min ago`;
  if (s < 86400) return `${Math.floor(s / 3600)} h ago`;
  if (s < 86400 * 14) return `${Math.floor(s / 86400)} d ago`;
  return new Date(iso).toLocaleDateString();
}
function duration(sec) {
  if (sec == null) return '';
  if (sec < 60) return `${sec}s`;
  if (sec < 3600) return `${Math.floor(sec / 60)}m ${sec % 60}s`;
  return `${Math.floor(sec / 3600)}h ${Math.floor((sec % 3600) / 60)}m`;
}
const ICONS = { running: '●', queued: '○', waiting: '○', pending: '○', requested: '○', success: '✓', failure: '✗', cancelled: '⊘', skipped: '–', timed_out: '✗', action_required: '!', neutral: '–', startup_failure: '✗', stale: '–', completed: '✓' };
function stateMark(state) {
  const look = ['running', 'queued', 'waiting', 'pending', 'requested'].includes(state) ? (state === 'running' ? 'running' : 'queued') : state;
  return `<span class="act-mark act-${esc(look)}" title="${esc(state)}">${ICONS[state] || '·'}</span>`;
}
function short(repo) { return repo.split('/')[1] || repo; }
function repoLink(repo) { return `<a class="act-repo" href="https://github.com/${esc(repo)}" target="_blank" rel="noopener" data-external title="${esc(repo)}">${esc(short(repo))}</a>`; }

// endregion

// region polling

async function start() {
  await refresh();
  qs('[data-act-refresh]').addEventListener('click', () => refresh(true));
  qs('[data-act-auto]').checked = load('xd-activity-auto', true);
  qs('[data-act-auto]').addEventListener('change', (e) => { save('xd-activity-auto', e.target.checked); schedule(); });
  document.addEventListener('visibilitychange', schedule);
  qs('[data-act-filter]').addEventListener('input', drawRuns);
  qs('[data-act-failed-only]').addEventListener('change', drawRuns);
  qs('[data-act-add]').addEventListener('submit', addRepo);
  qs('[data-act-log-close]').addEventListener('click', () => { qs('[data-act-log]').hidden = true; });
  wireStart();
  wireBranches();
  loadBranches();
  schedule();
}

function schedule() {
  clearTimeout(timer);
  if (!qs('[data-act-auto]').checked || document.hidden) return;
  timer = setTimeout(async () => { await refresh(); schedule(); }, snap?.running?.length ? Math.min(EVERY, 15000) : EVERY);
}

async function refresh(say = false) {
  if (busy) return;
  busy = true;
  const btn = qs('[data-act-refresh]');
  btn.disabled = true;
  try {
    snap = await get('/api/activity');
    draw();
    if (say) toast('Asked GitHub again.');
  } catch (err) {
    qs('[data-act-problem]').textContent = err.message;
    qs('[data-act-problem]').hidden = false;
  } finally {
    busy = false;
    btn.disabled = false;
  }
}

// endregion

// region drawing

function draw() {
  const s = snap;
  const checked = qs('[data-act-checked]');
  const rate = s.rate ? ` · GitHub allows ${s.rate.remaining} more requests${s.rate.reset ? ` until ${new Date(s.rate.reset * 1000).toLocaleTimeString()}` : ''}` : '';
  checked.textContent = `Checked ${new Date(s.checked * 1000).toLocaleTimeString()}${rate}`;
  const problem = qs('[data-act-problem]');
  if (s.error) { problem.textContent = s.error; problem.hidden = false; }
  else if (!s.signedIn) { problem.textContent = 'GitHub says you aren\'t signed in: sign in on the GitHub page.'; problem.hidden = false; }
  else if (s.problems?.length) { problem.textContent = s.problems.map((p) => `${p.repo}: ${p.error}`).join(' · '); problem.hidden = false; }
  else problem.hidden = true;
  drawRunning();
  drawPulls();
  drawRuns();
  drawRepos();
  fillStartRepos();
}

function runRow(r, { withJobs = true } = {}) {
  const key = `${r.repo}#${r.id}`;
  const open = openJobs.has(key);
  const title = r.title && r.title !== r.name ? ` <span class="muted">· ${esc(r.title)}</span>` : '';
  return `
    <div class="act-run" data-run-key="${esc(key)}">
      <div class="act-run-row">
        ${stateMark(r.state)}
        <div class="act-run-text">
          <div>${repoLink(r.repo)} <strong>${esc(r.name)}</strong>${title}</div>
          <div class="muted small">${esc(r.branch)} · ${esc(r.event)} · #${r.number}${r.attempt > 1 ? ` (attempt ${r.attempt})` : ''}${r.actor ? ` · ${esc(r.actor)}` : ''} · ${r.active ? `started ${ago(r.started)}` : `${ago(r.updated)}, took ${duration(r.seconds)}`}</div>
        </div>
        <div class="buttons act-run-actions">
          ${withJobs ? `<button type="button" class="small" data-act-jobs="${esc(key)}" title="Its jobs and steps">${open ? 'Hide' : 'Steps'}</button>` : ''}
          ${r.active ? `<button type="button" class="small danger" data-act-cancel="${esc(key)}">Cancel</button>` : `
            ${['failure', 'cancelled', 'timed_out', 'startup_failure'].includes(r.state) ? `<button type="button" class="small" data-act-rerun-failed="${esc(key)}" title="Re-run only the failed jobs">Re-run failed</button>` : ''}
            <button type="button" class="small" data-act-rerun="${esc(key)}" title="Re-run the whole workflow">Re-run</button>
            <button type="button" class="small" data-act-log="${esc(key)}" data-failed="${r.state === 'failure' ? '1' : ''}" title="${r.state === 'failure' ? 'The failed steps\' log' : 'The whole log'}">Log</button>`}
          <a class="button small" href="${esc(r.url)}" target="_blank" rel="noopener" data-external title="Open on GitHub">↗</a>
        </div>
      </div>
      ${open ? `<div class="act-jobs" data-act-jobs-box="${esc(key)}">${jobsHtml(jobsCache.get(key))}</div>` : ''}
    </div>`;
}

function jobsHtml(jobs) {
  if (!jobs) return '<p class="muted small">Loading…</p>';
  if (jobs.error) return `<p class="bad small">${esc(jobs.error)}</p>`;
  if (!jobs.length) return '<p class="muted small">No jobs yet.</p>';
  return jobs.map((j) => `
    <div class="act-job">
      <div class="act-job-head">${stateMark(j.status === 'completed' ? (j.conclusion || 'completed') : (j.status === 'in_progress' ? 'running' : 'queued'))}
        <a href="${esc(j.url)}" target="_blank" rel="noopener" data-external><strong>${esc(j.name)}</strong></a>
        <span class="muted small">${j.seconds != null ? duration(j.seconds) : ''}${j.runner ? ` · ${esc(j.runner)}` : ''}</span></div>
      <ol class="act-steps">${j.steps.map((s) => `<li class="act-step-${esc(s.status === 'completed' ? (s.conclusion || 'completed') : s.status)}">${stateMark(s.status === 'completed' ? (s.conclusion || 'completed') : (s.status === 'in_progress' ? 'running' : 'queued'))} ${esc(s.name)} <span class="muted small">${s.seconds != null ? duration(s.seconds) : ''}</span></li>`).join('')}</ol>
    </div>`).join('');
}

function drawRunning() {
  const box = qs('[data-act-running]');
  const list = snap.running || [];
  qs('[data-act-running-count]').textContent = list.length ? `${list.length} running or queued` : '';
  box.innerHTML = list.length ? list.map((r) => runRow(r)).join('') : '<p class="muted">Nothing is running. Runs that start show up here within a minute.</p>';
  wireRuns(box);
}

function checksHtml(c) {
  if (!c || c.state === 'none') return '<span class="tag" title="No checks on this commit">no checks</span>';
  if (c.state === 'success') return `<span class="tag act-ok" title="${c.total} check${c.total === 1 ? '' : 's'} passed">✓ checks</span>`;
  if (c.state === 'pending') return `<span class="tag" title="${c.pending} still running">○ checks running</span>`;
  return `<span class="tag warn" title="${esc(c.failed.join(', '))}">✗ ${c.failed.length} failed</span>`;
}

function drawPulls() {
  const box = qs('[data-act-pulls]');
  const list = snap.pulls || [];
  qs('[data-act-pulls-count]').textContent = list.length ? `${list.length} open` : '';
  if (!list.length) { box.innerHTML = '<p class="muted">No open pull requests.</p>'; return; }
  box.innerHTML = list.map((p) => `
    <div class="act-run" data-pr="${esc(p.repo)}#${p.number}">
      <div class="act-run-row">
        <span class="act-mark act-pr" aria-hidden="true">⤴</span>
        <div class="act-run-text">
          <div>${repoLink(p.repo)} <a href="${esc(p.url)}" target="_blank" rel="noopener" data-external><strong>#${p.number} ${esc(p.title)}</strong></a> ${p.draft ? '<span class="tag">draft</span>' : ''} ${checksHtml(p.checks)}</div>
          <div class="muted small">${esc(p.head)} → ${esc(p.base)} · ${esc(p.author)} · updated ${ago(p.updated)}</div>
        </div>
        <div class="buttons act-run-actions">
          <select class="small" data-pr-method aria-label="How to merge"><option value="squash">Squash</option><option value="merge">Merge commit</option><option value="rebase">Rebase</option></select>
          <button type="button" class="small primary" data-act-merge="${esc(p.repo)}#${p.number}" ${p.draft ? 'disabled title="A draft can\'t be merged"' : ''}>Merge</button>
          <button type="button" class="small" data-act-close="${esc(p.repo)}#${p.number}">Close</button>
        </div>
      </div>
    </div>`).join('');
  qsa('[data-act-merge]', box).forEach((b) => b.addEventListener('click', async () => {
    const [repo, number] = split(b.dataset.actMerge);
    const method = qs('[data-pr-method]', b.closest('.act-run')).value;
    const pr = list.find((x) => x.repo === repo && x.number === Number(number));
    const warn = pr?.checks?.state === 'failure' ? '\n\nIts checks FAILED.' : pr?.checks?.state === 'pending' ? '\n\nIts checks are still running.' : '';
    if (!confirm(`Merge ${repo} #${number} (${method}) and delete its branch?${warn}`)) return;
    await act('/api/activity/merge', { repo, number: Number(number), method, delete: true }, b);
  }));
  qsa('[data-act-close]', box).forEach((b) => b.addEventListener('click', async () => {
    const [repo, number] = split(b.dataset.actClose);
    if (!confirm(`Close ${repo} #${number} without merging?`)) return;
    await act('/api/activity/close', { repo, number: Number(number) }, b);
  }));
}

function split(key) { const i = key.lastIndexOf('#'); return [key.slice(0, i), key.slice(i + 1)]; }

function drawRuns() {
  const box = qs('[data-act-runs]');
  const q = qs('[data-act-filter]').value.toLowerCase().trim();
  const failedOnly = qs('[data-act-failed-only]').checked;
  const words = q.split(/\s+/).filter(Boolean);
  let list = (snap.runs || []).filter((r) => !r.active);
  if (failedOnly) list = list.filter((r) => ['failure', 'timed_out', 'startup_failure', 'cancelled'].includes(r.state));
  if (words.length) list = list.filter((r) => words.every((w) => `${r.repo} ${r.name} ${r.title} ${r.branch} ${r.event} ${r.state}`.toLowerCase().includes(w)));
  if (!list.length) { box.innerHTML = `<p class="muted">${snap.runs?.length ? 'None match.' : 'No runs yet.'}</p>`; return; }
  // Grouped by repository, the repository with the newest run first.
  const groups = new Map();
  for (const r of list) { if (!groups.has(r.repo)) groups.set(r.repo, []); groups.get(r.repo).push(r); }
  const folded = load('xd-activity-folded', []);
  box.innerHTML = [...groups.entries()].map(([repo, runs]) => `
    <details class="act-group" data-act-group="${esc(repo)}" ${folded.includes(repo) ? '' : 'open'}>
      <summary>${repoLink(repo)} <span class="muted small">${runs.length} run${runs.length === 1 ? '' : 's'}${runs.some((r) => r.state === 'failure') ? ' · <span class="bad">some failed</span>' : ''}</span></summary>
      ${runs.map((r) => runRow(r)).join('')}
    </details>`).join('');
  qsa('[data-act-group]', box).forEach((g) => g.addEventListener('toggle', () => {
    save('xd-activity-folded', qsa('[data-act-group]', box).filter((x) => !x.open).map((x) => x.dataset.actGroup));
  }));
  wireRuns(box);
}

function wireRuns(box) {
  qsa('[data-act-jobs]', box).forEach((b) => b.addEventListener('click', () => toggleJobs(b.dataset.actJobs)));
  qsa('[data-act-cancel]', box).forEach((b) => b.addEventListener('click', async () => {
    const [repo, run] = split(b.dataset.actCancel);
    if (!confirm(`Cancel this run in ${repo}?`)) return;
    await act('/api/activity/cancel', { repo, run: Number(run) }, b);
  }));
  qsa('[data-act-rerun]', box).forEach((b) => b.addEventListener('click', async () => {
    const [repo, run] = split(b.dataset.actRerun);
    await act('/api/activity/rerun', { repo, run: Number(run), failed: false }, b);
  }));
  qsa('[data-act-rerun-failed]', box).forEach((b) => b.addEventListener('click', async () => {
    const [repo, run] = split(b.dataset.actRerunFailed);
    await act('/api/activity/rerun', { repo, run: Number(run), failed: true }, b);
  }));
  qsa('[data-act-log]', box).forEach((b) => b.addEventListener('click', () => showLog(b.dataset.actLog, b.dataset.failed === '1')));
}

async function act(url, body, button) {
  button.disabled = true;
  try {
    const r = await api(url, body);
    toast(r.message || 'Done.');
    await refresh();
  } catch (err) {
    toast(err.message, 'error');
    button.disabled = false;
  }
}

async function toggleJobs(key) {
  if (openJobs.has(key)) { openJobs.delete(key); drawRunning(); drawRuns(); return; }
  openJobs.add(key);
  drawRunning();
  drawRuns();
  if (!jobsCache.has(key) || jobsCache.get(key)?.error) await loadJobs(key);
}

async function loadJobs(key) {
  const [repo, run] = split(key);
  try {
    const r = await get(`/api/activity/jobs?repo=${encodeURIComponent(repo)}&run=${encodeURIComponent(run)}`);
    jobsCache.set(key, r.jobs);
  } catch (err) {
    jobsCache.set(key, { error: err.message });
  }
  qsa(`[data-act-jobs-box="${CSS.escape(key)}"]`).forEach((box) => { box.innerHTML = jobsHtml(jobsCache.get(key)); });
}

async function showLog(key, failedOnly) {
  const [repo, run] = split(key);
  const r = (snap.runs || []).find((x) => x.repo === repo && x.id === Number(run));
  const box = qs('[data-act-log]');
  qs('[data-act-log-title]').textContent = `${repo} · ${r?.name || 'run'} #${r?.number || run}${failedOnly ? ' · failed steps' : ''}`;
  qs('[data-act-log-open]').href = r?.url || `https://github.com/${repo}/actions/runs/${run}`;
  qs('[data-act-log-text]').textContent = 'Fetching the log…';
  box.hidden = false;
  try {
    const a = await get(`/api/activity/log?repo=${encodeURIComponent(repo)}&run=${encodeURIComponent(run)}&failed=${failedOnly ? 1 : 0}`);
    qs('[data-act-log-text]').textContent = a.log;
    qs('[data-act-log-text]').scrollTop = qs('[data-act-log-text]').scrollHeight;
  } catch (err) {
    qs('[data-act-log-text]').textContent = err.message;
  }
}

// endregion

// region repositories watched

function drawRepos() {
  const box = qs('[data-act-repos]');
  const repos = snap.repos || [];
  if (!repos.length) { box.innerHTML = '<li class="muted">No repositories yet: open an app that\'s on GitHub, or add one below.</li>'; return; }
  box.innerHTML = repos.map((r) => `
    <li class="repo">
      <div class="repo-text">${repoLink(r.repo)} <span class="muted small">${esc(r.repo)}${r.project ? ` · ${esc(r.name)} (on your list)` : ' · added here'}</span></div>
      ${r.added ? `<button type="button" class="icon-button" data-act-unwatch="${esc(r.repo)}" title="Stop watching it">✕</button>` : ''}
    </li>`).join('');
  qsa('[data-act-unwatch]', box).forEach((b) => b.addEventListener('click', async () => {
    try { await api('/api/activity/repos', { remove: b.dataset.actUnwatch }); await refresh(); } catch (err) { toast(err.message, 'error'); }
  }));
}

async function addRepo(e) {
  e.preventDefault();
  const form = e.target;
  const repo = form.elements.repo.value.trim();
  if (!repo) return;
  try {
    await api('/api/activity/repos', { add: repo });
    form.reset();
    await refresh();
  } catch (err) {
    toast(err.message, 'error');
  }
}

// endregion

// region starting a workflow

let workflowsOf = null; // the picked repository's workflows

function fillStartRepos() {
  const sel = qs('[data-act-start-repo]');
  const had = sel.value;
  const repos = snap.repos || [];
  sel.innerHTML = '<option value="">Pick one…</option>' + repos.map((r) => `<option value="${esc(r.repo)}">${esc(r.repo)}</option>`).join('');
  if (had && repos.some((r) => r.repo === had)) sel.value = had;
}

function wireStart() {
  const repoSel = qs('[data-act-start-repo]');
  const wfSel = qs('[data-act-start-workflow]');
  const ref = qs('[data-act-start-ref]');
  const inputsBox = qs('[data-act-start-inputs]');
  const go = qs('[data-act-start-go]');
  const note = qs('[data-act-start-note]');
  repoSel.addEventListener('change', async () => {
    workflowsOf = null;
    inputsBox.innerHTML = '';
    go.disabled = true;
    if (!repoSel.value) { wfSel.innerHTML = '<option value="">Pick a repository first</option>'; wfSel.disabled = true; return; }
    wfSel.innerHTML = '<option value="">Loading…</option>';
    wfSel.disabled = true;
    try {
      workflowsOf = await get('/api/activity/workflows?repo=' + encodeURIComponent(repoSel.value));
      ref.value = workflowsOf.branch || 'main';
      const can = workflowsOf.workflows.filter((w) => w.dispatch);
      wfSel.innerHTML = can.length ? '<option value="">Pick a workflow…</option>' + can.map((w) => `<option value="${esc(w.file)}">${esc(w.name)}</option>`).join('') : '<option value="">None can be started by hand</option>';
      wfSel.disabled = !can.length;
      note.textContent = workflowsOf.workflows.length && !can.length ? `${workflowsOf.workflows.length} workflow${workflowsOf.workflows.length === 1 ? '' : 's'}, none with workflow_dispatch.` : '';
    } catch (err) {
      wfSel.innerHTML = `<option value="">${esc(err.message)}</option>`;
    }
  });
  wfSel.addEventListener('change', () => {
    const w = workflowsOf?.workflows.find((x) => x.file === wfSel.value);
    go.disabled = !w;
    inputsBox.innerHTML = !w ? '' : w.inputs.map((i) => {
      const label = `<span>${esc(i.name)}${i.required ? ' <span class="bad">*</span>' : ''}</span>${i.description ? `<span class="muted small">${esc(i.description)}</span>` : ''}`;
      if (i.type === 'boolean') return `<label class="check act-input" data-input="${esc(i.name)}"><input type="checkbox" name="in_${esc(i.name)}" ${i.default === 'true' ? 'checked' : ''}> ${label}</label>`;
      if (i.type === 'choice') return `<label class="field act-input" data-input="${esc(i.name)}">${label}<select name="in_${esc(i.name)}">${i.options.map((o) => `<option value="${esc(o)}" ${o === i.default ? 'selected' : ''}>${esc(o)}</option>`).join('')}</select></label>`;
      return `<label class="field act-input" data-input="${esc(i.name)}">${label}<input type="${i.type === 'number' ? 'number' : 'text'}" name="in_${esc(i.name)}" value="${esc(i.default)}" ${i.required ? 'required' : ''} spellcheck="false"></label>`;
    }).join('') + (w.inputs.length ? '' : '<p class="muted small">This workflow takes no inputs.</p>');
  });
  qs('[data-act-start]').addEventListener('submit', async (e) => {
    e.preventDefault();
    const w = workflowsOf?.workflows.find((x) => x.file === wfSel.value);
    if (!w) return;
    const inputs = {};
    qsa('[data-input]', inputsBox).forEach((el) => {
      const field = el.querySelector('input, select');
      inputs[el.dataset.input] = field.type === 'checkbox' ? field.checked : field.value;
    });
    go.disabled = true;
    try {
      const r = await api('/api/activity/start', { repo: repoSel.value, workflow: w.file, ref: ref.value.trim(), inputs });
      toast(r.message || `Started ${w.name}.`);
      setTimeout(() => refresh(), 4000);
    } catch (err) {
      toast(err.message, 'error');
    } finally {
      go.disabled = false;
    }
  });
}

// endregion

// region branches to tidy

let branches = null; // the last answer of /api/activity/branches

function wireBranches() {
  qs('[data-act-branches-refresh]').addEventListener('click', () => loadBranches(true));
  qs('[data-act-branches-tick]').addEventListener('click', () => { qsa('[data-branch-tick]').forEach((c) => { c.checked = c.dataset.safe === '1'; }); countTicked(); });
  qs('[data-act-branches-untick]').addEventListener('click', () => { qsa('[data-branch-tick]').forEach((c) => { c.checked = false; }); countTicked(); });
  qs('[data-act-branches-delete]').addEventListener('click', deleteTicked);
  qs('[data-act-autodelete-all]').addEventListener('click', async (e) => {
    const n = (branches?.repos || []).length;
    if (!n) return;
    if (!confirm(`Switch on "Automatically delete head branches" in all ${n} repositories?\n\nGitHub then deletes a pull request's branch when you merge it, in every one of them.`)) return;
    await setAutoDelete(null, true, e.target);
  });
}

async function loadBranches(say = false) {
  const box = qs('[data-act-branches]');
  const btn = qs('[data-act-branches-refresh]');
  btn.disabled = true;
  try {
    branches = await get('/api/activity/branches');
    drawBranches();
    if (say) toast('Looked at every repository\'s branches again.');
  } catch (err) {
    box.innerHTML = `<p class="bad small">${esc(err.message)}</p>`;
  } finally {
    btn.disabled = false;
  }
}

const REASONS = {
  merged: (b) => `merged in <a href="${esc(b.pull?.url)}" target="_blank" rel="noopener" data-external>#${b.pull?.number}</a>`,
  closed: (b) => `<span class="tag warn">closed without merging</span> <a href="${esc(b.pull?.url)}" target="_blank" rel="noopener" data-external>#${b.pull?.number}</a>`,
  behind: () => 'nothing the default branch hasn\'t got',
};

function drawBranches() {
  const box = qs('[data-act-branches]');
  const repos = branches?.repos || [];
  const total = branches?.total || 0;
  const other = repos.reduce((n, r) => n + (r.other || 0), 0);
  qs('[data-act-branches-count]').textContent = total ? `${total} to tidy${other ? ` · ${other} with work of their own left alone` : ''}` : (repos.length ? `nothing to tidy${other ? ` · ${other} with work of their own left alone` : ''}` : '');
  qs('[data-act-branches-actions]').hidden = !repos.length;
  if (!repos.length) { box.innerHTML = '<p class="muted">No repositories watched yet.</p>'; return; }
  box.innerHTML = repos.map((r) => `
    <div class="act-branch-repo" data-branch-repo="${esc(r.repo)}">
      <div class="act-branch-head">
        ${repoLink(r.repo)}
        <span class="muted small">${r.error ? `<span class="bad">${esc(r.error)}</span>` : `${r.branches.length ? `${r.branches.length} to tidy` : 'tidy'}${r.other ? ` · ${r.other} with work of their own` : ''} · default ${esc(r.default)}`}</span>
        <span class="spacer"></span>
        ${r.autoDelete === null ? '' : `<label class="check small" title="GitHub's own setting: the branch of a pull request you merge goes with it"><input type="checkbox" data-autodelete="${esc(r.repo)}" ${r.autoDelete ? 'checked' : ''}> Delete merged branches automatically</label>`}
      </div>
      ${r.branches.map((b) => {
        const safe = b.reason !== 'closed' && !b.checkedOut;
        return `
        <label class="act-branch ${safe ? '' : 'is-unsure'}">
          <input type="checkbox" data-branch-tick data-repo="${esc(b.repo)}" data-name="${esc(b.name)}" data-safe="${safe ? '1' : '0'}" ${safe ? 'checked' : ''}>
          <code>${esc(b.name)}</code>
          <span class="muted small">${REASONS[b.reason] ? REASONS[b.reason](b) : esc(b.reason)}${b.when ? ` · ${ago(b.when)}` : ''}${b.checkedOut ? ' · <span class="tag warn">checked out in your app</span>' : ''}</span>
        </label>`;
      }).join('')}
    </div>`).join('');
  qsa('[data-branch-tick]', box).forEach((c) => c.addEventListener('change', countTicked));
  qsa('[data-autodelete]', box).forEach((c) => c.addEventListener('change', (e) => setAutoDelete(c.dataset.autodelete, c.checked, e.target)));
  countTicked();
}

function ticked() {
  return qsa('[data-branch-tick]').filter((c) => c.checked).map((c) => ({ repo: c.dataset.repo, name: c.dataset.name }));
}

function countTicked() {
  const n = ticked().length;
  const btn = qs('[data-act-branches-delete]');
  btn.disabled = !n;
  btn.textContent = n ? `Delete ${n} ticked branch${n === 1 ? '' : 'es'}` : 'Delete the ticked branches';
}

async function deleteTicked() {
  const list = ticked();
  if (!list.length) return;
  const shown = list.slice(0, 12).map((b) => `${short(b.repo)}: ${b.name}`).join('\n');
  if (!confirm(`Delete ${list.length} branch${list.length === 1 ? '' : 'es'} on GitHub?\n\n${shown}${list.length > 12 ? `\n… and ${list.length - 12} more` : ''}\n\nA deleted branch can be restored from its pull request page for a while; one without a pull request is gone.`)) return;
  const btn = qs('[data-act-branches-delete]');
  btn.disabled = true;
  try {
    const r = await api('/api/activity/branches/delete', { branches: list });
    toast(r.message || 'Done.', r.failed?.length ? 'error' : '');
    await loadBranches();
  } catch (err) {
    toast(err.message, 'error');
    btn.disabled = false;
  }
}

async function setAutoDelete(repo, on, control) {
  control.disabled = true;
  try {
    const r = await api('/api/activity/autodelete', repo ? { repo, on } : { on });
    toast(r.message || 'Done.', r.repos?.some((x) => x.error) ? 'error' : '');
    // The answers come back as they are now, so the switches show them without another look.
    for (const x of r.repos || []) {
      const row = (branches?.repos || []).find((y) => y.repo === x.repo);
      if (row && x.on !== null) row.autoDelete = x.on;
    }
    drawBranches();
  } catch (err) {
    toast(err.message, 'error');
    control.disabled = false;
    if (control.type === 'checkbox') control.checked = !on;
  }
}

// endregion
