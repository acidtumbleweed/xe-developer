// phpxe or phpxe-desktop itself: its tasks (tests, builds), Composer, Git and Release.
import { api, toast, watchJob, qs, qsa, load, save } from './ui.js';
import { loadGit } from './git.js';

const root = qs('[data-project]');
const p = root.dataset.project;

const tabs = qsa('[data-tab]');
function showTab(name) {
  tabs.forEach((t) => t.setAttribute('aria-selected', String(t.dataset.tab === name)));
  qsa('[data-panel]').forEach((panel) => { panel.hidden = panel.dataset.panel !== name; });
  save('xe-developer.source-tab', name);
  if (name === 'git') loadGit();
}
tabs.forEach((t) => t.addEventListener('click', () => showTab(t.dataset.tab)));
showTab(tabs.some((t) => t.dataset.tab === load('xe-developer.source-tab', '')) ? load('xe-developer.source-tab', '') : 'overview');

async function job(url, body, button) {
  if (button) button.disabled = true;
  try {
    const r = await api(url, body);
    const done = await watchJob(r.job);
    if (done?.state === 'ok') setTimeout(() => location.reload(), 600);
  } catch (err) {
    toast(err.message, 'error');
  } finally {
    if (button) button.disabled = false;
  }
}

qsa('[data-task]').forEach((b) => b.addEventListener('click', () => job('/api/projects/task', { p, task: b.dataset.task }, b)));
qsa('[data-composer]').forEach((b) => b.addEventListener('click', () => job('/api/projects/' + b.dataset.composer, { p }, b)));
qs('[data-deploy]').addEventListener('click', async (e) => {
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
  if (!confirm('Take it off your list? Its folder and files stay where they are.')) return;
  await api('/api/projects/remove', { path: p });
  location.href = '/';
});
