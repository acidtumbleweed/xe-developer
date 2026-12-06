// GitHub: sign in/out (in the terminal), your repositories, cloning (an app is added to the list when it is one).
import { api, get, toast, watchJob, qs, qsa, pickFolder } from './ui.js';
import { runInTerminal } from './terminal.js';

const root = qs('[data-sign-in]');
const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const form = qs('[data-clone-form]');
let repos = [];

// region signing in

qs('[data-sign-in-btn]')?.addEventListener('click', async () => {
  await runInTerminal(root.dataset.signIn, 'GitHub sign-in');
  toast('Follow the steps in the terminal; then press "I\'ve signed in".');
  waitForSignIn();
});
qs('[data-sign-out-btn]')?.addEventListener('click', async () => {
  if (!confirm('Sign out of GitHub on this computer? (gh and git pushes stop working until you sign in again.)')) return;
  await runInTerminal(root.dataset.signOut, 'GitHub sign-out');
  setTimeout(() => recheck(), 2500);
});
qs('[data-recheck]')?.addEventListener('click', () => recheck(true));

async function recheck(say = false) {
  const a = await get('/api/github?fresh=1');
  if (a.signedIn) location.reload();
  else if (say) toast('Not signed in yet: finish the steps in the terminal.', 'error');
  return a.signedIn;
}

/** Notices the sign-in finishing in the terminal (checks every few seconds for a while). */
async function waitForSignIn() {
  for (let i = 0; i < 60; i++) {
    await new Promise((r) => setTimeout(r, 5000));
    try { if (await recheck()) return; } catch { /* keep trying */ }
  }
}

// endregion

// region cloning

function destFor(repo) {
  const name = repo.trim().replace(/\.git$/, '').split(/[/:]/).pop() || '';
  return name ? form.elements.parent.value.replace(/\/+$/, '') + '/' + name : '';
}
function showDest() {
  const d = destFor(form.elements.repo.value);
  qs('[data-clone-dest]').textContent = d ? 'It goes in ' + d : '';
}
form.elements.repo.addEventListener('input', showDest);
form.elements.parent.addEventListener('input', showDest);
qs('[data-pick-parent]').addEventListener('click', async () => {
  const f = await pickFolder('Where should it go?', form.elements.parent.value);
  if (f) { form.elements.parent.value = f; showDest(); }
});

async function clone(repo) {
  const folder = destFor(repo);
  if (!folder) return toast('Which repository?', 'error');
  try {
    const r = await api('/api/github/clone', { repo: repo.trim(), folder });
    const job = await watchJob(r.job, { nextLabel: 'Open it' });
    if (job?.state === 'ok') {
      if (job.url) { toast('Cloned: it\'s on your list of apps.'); setTimeout(() => { location.href = job.url; }, 900); }
      else toast(`Cloned into ${folder}. It isn't a phpxe-desktop app (no phpxe-desktop.json) or phpxe itself, so it's not on your list: open it in the terminal.`);
    }
  } catch (err) {
    toast(err.message, 'error');
  }
}
form.addEventListener('submit', (e) => { e.preventDefault(); clone(form.elements.repo.value); });
qsa('[data-clone-source]').forEach((b) => b.addEventListener('click', () => {
  form.elements.repo.value = b.dataset.cloneSource;
  showDest();
  clone(b.dataset.cloneSource);
}));

// endregion

// region your repositories

const list = qs('[data-repos]');
const filter = qs('[data-repo-filter]');
const archived = qs('[data-show-archived]');

function draw() {
  const q = (filter?.value || '').toLowerCase().trim();
  const shown = repos.filter((r) => (archived?.checked || !r.archived) && (!q || (r.name + ' ' + r.description + ' ' + r.language).toLowerCase().includes(q)));
  list.innerHTML = shown.map((r) => `
    <li class="repo">
      <div class="repo-text">
        <a href="${esc(r.url)}" target="_blank" rel="noopener" data-external><strong>${esc(r.name)}</strong></a>
        ${r.private ? '<span class="tag">private</span>' : ''}${r.fork ? '<span class="tag">fork</span>' : ''}${r.archived ? '<span class="tag warn">archived</span>' : ''}
        <span class="muted small">${esc(r.language)}${r.language ? ' · ' : ''}pushed ${esc(r.pushed)}</span>
        ${r.description ? `<span class="muted small repo-desc">${esc(r.description)}</span>` : ''}
      </div>
      ${r.local ? `<a class="button small" href="/project?p=${encodeURIComponent(r.local)}">Open</a>` : `<button type="button" class="small" data-clone="${esc(r.name)}">Clone</button>`}
    </li>`).join('') || '<li class="muted">None match.</li>';
  qsa('[data-clone]', list).forEach((b) => b.addEventListener('click', () => {
    form.elements.repo.value = b.dataset.clone;
    showDest();
    clone(b.dataset.clone);
  }));
}

if (list) {
  get('/api/github/repos').then((r) => { repos = r.repos; draw(); }).catch((err) => { list.innerHTML = `<li class="bad">${esc(err.message)}</li>`; });
  filter.addEventListener('input', draw);
  archived.addEventListener('change', draw);
}

// endregion
