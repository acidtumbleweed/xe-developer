// Run (or serve) and stop an app, for every page that has its buttons: the app's page and the file editor. The root
// element carries data-project, data-name, data-running (the run job), data-site ("1") and data-site-url, and for an
// app with a web side (phpxe-web.json) data-serving (the serve job) and data-web-url. Buttons: [data-run], [data-stop]
// and, for sites, [data-preview-site], [data-open-site] (and a [data-open-site-link]); for the web side [data-serve],
// [data-web-command] (the web side's own commands: an admin's, run as a job whose output is the console),
// [data-stop-serve], [data-preview-web], [data-open-web] (and a [data-open-web-link]).
import { api, get, toast, watchJob, qs, qsa } from './ui.js';
import { runInTerminal } from './terminal.js';

export function wireRun(root) {
  const p = root.dataset.project;
  const name = root.dataset.name || '';
  // The app itself: its own window (phpxe-desktop run), a command-line app in a terminal, or a site served by PHP.
  const app = runner({
    p, name, web: false, route: '/api/projects/run', running: root.dataset.running || '', url: root.dataset.siteUrl || '',
    runBtn: qs('[data-run]'), stopBtn: qs('[data-stop]'), previewBtn: qs('[data-preview-site]'), openBtn: qs('[data-open-site]'), openLink: qs('[data-open-site-link]'),
  });
  // Its web side: PHP's own server on it, beside the desktop app (both can run at once).
  const web = qs('[data-serve]') ? runner({
    p, name, web: true, route: '/api/projects/serve', running: root.dataset.serving || '', url: root.dataset.webUrl || '',
    runBtn: qs('[data-serve]'), stopBtn: qs('[data-stop-serve]'), previewBtn: qs('[data-preview-web]'), openBtn: qs('[data-open-web]'), openLink: qs('[data-open-web-link]'),
  }) : null;
  // The web side's own commands (phpxe-web.json `commands`): one job each, in the app folder with the web side's environment.
  qsa('[data-web-command]').forEach((btn) => btn.addEventListener('click', async () => {
    btn.disabled = true;
    try {
      const r = await api('/api/projects/web-command', { p, label: btn.dataset.webCommand });
      await watchJob(r.job);
    } catch (err) {
      toast(err.message, 'error');
    } finally {
      btn.disabled = false;
    }
  }));
  return { running: () => app.running(), serving: () => (web ? web.running() : '') };
}

/** One thing that runs and stops: its buttons, its job, and for a server its address, shown in a window or the browser. */
function runner(o) {
  const { p, name, web, route, runBtn, stopBtn, previewBtn, openBtn, openLink } = o;
  let url = o.url;
  let runningId = o.running;

  function showRunning() {
    runBtn.hidden = !!runningId;
    stopBtn.hidden = !runningId;
    if (openBtn) openBtn.hidden = !runningId;
    if (previewBtn) previewBtn.hidden = !runningId;
  }

  /** The site in the browser: the desktop's own (phpxe-desktop opens other addresses there), else a new tab. */
  function openSite() {
    if (window.phpxe?.shell) window.phpxe.shell.open(url).catch((err) => toast(err.message, 'error'));
    else window.open(url, '_blank', 'noopener');
  }
  openBtn?.addEventListener('click', openSite);

  /**
   * The site in a preview window: phpxe-desktop's browser window (another site, no bridge), one per address; asked again =
   * that window reloaded and brought forward. An older phpxe-desktop (no browser windows) or a browser tab: the browser.
   */
  async function previewSite() {
    const w = window.phpxe?.window;
    if (!w) return openSite();
    const label = 'site-' + (new URL(url).port || '80');
    try {
      if ((await w.list()).some((x) => x.label === label)) {
        await w.reload({ label });
        await w.focus({ label });
        return;
      }
      await w.open(url, { browser: true, label, title: name || url, width: 1200, height: 820 });
    } catch (err) {
      toast('This phpxe-desktop can\'t show other sites in a window (0.5.11 or newer can): opening your browser.');
      openSite();
    }
  }
  previewBtn?.addEventListener('click', previewSite);

  /**
   * Waits for PHP's server to answer (its port, asked of our own server, up to ~15 s: the build comes first), then shows
   * the site as the Run options say.
   */
  async function showWhenUp(show) {
    if (show === 'none' || !url) return;
    for (let i = 0; i < 60 && runningId; i++) {
      try {
        if ((await get('/api/projects/up?p=' + encodeURIComponent(p))).up) return show === 'browser' ? openSite() : previewSite();
      } catch { /* asked again */ }
      await new Promise((ok) => setTimeout(ok, 250));
    }
    // Nothing to show: say so, instead of a Stop button beside a site that never came (a build or setup step that failed, say).
    if (!runningId) toast('It stopped before the site answered: its log below says why.', 'error');
    else toast(`The site hasn't answered yet at ${url}: 🗔 Preview or Browser ↗ show it once it does.`);
  }
  openLink?.addEventListener('click', (e) => { e.preventDefault(); if (runningId) openSite(); else toast(`Serve it first (${web ? '🌐' : '▶'} Serve).`); });
  showRunning();

  runBtn.addEventListener('click', async () => {
    runBtn.disabled = true;
    try {
      const r = await api(route, { p });
      if (r.terminal) {
        // A command-line app: typed into a new terminal, where it reads and writes and you can stop it with Ctrl+C.
        await runInTerminal(r.terminal, r.title);
        return;
      }
      runningId = r.job;
      showRunning();
      if (r.url) {
        url = r.url;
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

  // The assistant ran, served or stopped this app (detail.web says which side).
  window.addEventListener('xe:run', (e) => {
    if (e.detail.p !== p || !!e.detail.web !== web) return;
    runningId = e.detail.job || '';
    showRunning();
    if (runningId && e.detail.url) {
      url = e.detail.url;
      if (e.detail.show) showWhenUp(e.detail.show);
    }
  });

  if (runningId) watchJob(runningId, { onDone: () => { runningId = ''; showRunning(); } }).then(() => {});

  return { running: () => runningId };
}
