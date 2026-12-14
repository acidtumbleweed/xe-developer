// Run (or serve) and stop an app, for every page that has its buttons: the app's page and the file editor. The root
// element carries data-project, data-running (the run job), data-site ("1"), data-site-url and data-name; buttons are
// [data-run], [data-stop], and for sites [data-preview-site], [data-open-site] (and a [data-open-site-link]).
import { api, toast, watchJob, qs } from './ui.js';
import { runInTerminal } from './terminal.js';

export function wireRun(root) {
  const p = root.dataset.project;
  let siteUrl = root.dataset.siteUrl || '';
  const openSiteBtn = qs('[data-open-site]');
  const previewSiteBtn = qs('[data-preview-site]');
  const runBtn = qs('[data-run]');
  const stopBtn = qs('[data-stop]');
  let runningId = root.dataset.running || '';

  function showRunning() {
    runBtn.hidden = !!runningId;
    stopBtn.hidden = !runningId;
    if (openSiteBtn) openSiteBtn.hidden = !runningId;
    if (previewSiteBtn) previewSiteBtn.hidden = !runningId;
  }

  /** A site in the browser: the desktop's own (phpxe-desktop opens other addresses there), else a new tab. */
  function openSite() {
    if (window.phpxe?.shell) window.phpxe.shell.open(siteUrl).catch((err) => toast(err.message, 'error'));
    else window.open(siteUrl, '_blank', 'noopener');
  }
  openSiteBtn?.addEventListener('click', openSite);

  /**
   * A site in a preview window: phpxe-desktop's browser window (another site, no bridge), one per address; asked again =
   * that window reloaded and brought forward. An older phpxe-desktop (no browser windows) or a browser tab: the browser.
   */
  async function previewSite() {
    const w = window.phpxe?.window;
    if (!w) return openSite();
    const label = 'site-' + (new URL(siteUrl).port || '80');
    try {
      if ((await w.list()).some((x) => x.label === label)) {
        await w.reload({ label });
        await w.focus({ label });
        return;
      }
      await w.open(siteUrl, { browser: true, label, title: root.dataset.name || siteUrl, width: 1200, height: 820 });
    } catch (err) {
      toast('This phpxe-desktop can\'t show other sites in a window (0.5.11 or newer can): opening your browser.');
      openSite();
    }
  }
  previewSiteBtn?.addEventListener('click', previewSite);

  /** Waits for PHP's server to answer (up to ~6 s), then shows the site as the Run options say. */
  async function showWhenUp(show) {
    if (show === 'none') return;
    for (let i = 0; i < 40; i++) {
      try {
        await fetch(siteUrl, { mode: 'no-cors', cache: 'no-store' });
        return show === 'browser' ? openSite() : previewSite();
      } catch {
        await new Promise((ok) => setTimeout(ok, 150));
      }
      if (!runningId) return;
    }
  }
  qs('[data-open-site-link]')?.addEventListener('click', (e) => { e.preventDefault(); if (runningId) openSite(); else toast('Serve it first (▶ Serve).'); });
  showRunning();

  runBtn.addEventListener('click', async () => {
    runBtn.disabled = true;
    try {
      const r = await api('/api/projects/run', { p });
      if (r.terminal) {
        // A command-line app: typed into a new terminal, where it reads and writes and you can stop it with Ctrl+C.
        await runInTerminal(r.terminal, r.title);
        return;
      }
      runningId = r.job;
      showRunning();
      if (r.url) {
        siteUrl = r.url;
        toast(`Serving at ${r.url}: 🗔 Preview shows it in a window, Browser ↗ in your browser. Save a file and reload the page.`);
        showWhenUp(r.show || 'window');
      } else toast('It opens in its own window: it reloads when you save files, and F12 opens the inspector.');
      watchJob(r.job, { onDone: () => { runningId = ''; showRunning(); } });
    } catch (err) {
      toast(err.message, 'error');
    } finally {
      runBtn.disabled = false;
    }
  });

  stopBtn.addEventListener('click', async () => {
    stopBtn.disabled = true;
    try { await api('/api/jobs/stop', { id: runningId }); } catch (err) { toast(err.message, 'error'); }
    runningId = '';
    showRunning();
    stopBtn.disabled = false;
  });

  // The assistant ran or stopped this app.
  window.addEventListener('xe:run', (e) => {
    if (e.detail.p !== p) return;
    runningId = e.detail.job || '';
    showRunning();
  });

  if (runningId) watchJob(runningId, { onDone: () => { runningId = ''; showRunning(); } }).then(() => {});

  return { running: () => runningId };
}
