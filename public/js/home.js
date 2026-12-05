// Setup: phpxe-desktop (install, update, doctor, newer releases) and what else making apps needs.
import { api, get, toast, watchJob, qs, qsa } from './ui.js';

const reload = () => location.reload();

async function run(url, body, after = reload) {
  try {
    const r = await api(url, body);
    const job = await watchJob(r.job);
    if (job?.state === 'ok' && after) after(job);
  } catch (err) {
    toast(err.message, 'error');
  }
}

qsa('[data-tool-install]').forEach((b) => b.addEventListener('click', () => { b.disabled = true; run('/api/tool/install'); }));
qsa('[data-tool-update]').forEach((b) => b.addEventListener('click', () => { b.disabled = true; run('/api/tool/update'); }));
qsa('[data-tool-doctor]').forEach((b) => b.addEventListener('click', () => run('/api/tool/doctor', {}, null)));
qsa('[data-tool-check]').forEach((b) => b.addEventListener('click', async () => {
  b.disabled = true;
  try {
    const r = await get('/api/tool?fresh=1');
    if (r.tool.latest?.error && !r.tool.latest.version) toast(r.tool.latest.error, 'error');
    reload();
  } catch (err) {
    toast(err.message, 'error');
    b.disabled = false;
  }
}));

// The latest release is asked about in the background (GitHub can be slow); refresh the line once it's known.
const release = qs('[data-release]');
if (release && /Checking/.test(release.textContent)) {
  get('/api/tool').then((r) => {
    const t = r.tool;
    if (t.updateAvailable || t.latest?.version) reload();
    else if (t.latest?.error) release.textContent = 'Couldn\'t ask GitHub about new releases: ' + t.latest.error;
  }).catch(() => {});
}
