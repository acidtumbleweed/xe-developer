// The terminal dock: real shells (bash in a pseudo-terminal, kept by bin/term.php) drawn by xterm.js, docked at the
// bottom of every page. Each app has its own terminals (they start in its folder); Setup and GitHub share the
// "home" ones. They keep running when you change pages: the dock reattaches to them.
//
// Keys: Ctrl+` shows/hides the dock. Other pages call runInTerminal(command) to type a command into a fresh one.

import { api, get, toast, load, save } from './ui.js';

const scope = document.querySelector('[data-project]')?.dataset.project || '';
const HEIGHT_KEY = 'xd-term-height';
const OPEN_KEY = 'xd-term-open:' + scope;
const ACTIVE_KEY = 'xd-term-active:' + scope;

let dock, tabsEl, bodyEl, toggleBtn;
let xtermReady = null;
let longPoll = false;
const terms = new Map(); // id → { id, title, term, fit, el, tab, next, alive, polling, inbuf, intimer }
let active = null;

// region loading xterm

function script(src) {
  return new Promise((resolve, reject) => {
    const s = document.createElement('script');
    s.src = src;
    s.onload = resolve;
    s.onerror = () => reject(new Error('Couldn\'t load ' + src));
    document.head.append(s);
  });
}

function loadXterm() {
  if (!xtermReady) {
    const css = document.createElement('link');
    css.rel = 'stylesheet';
    css.href = '/vendor/xterm/xterm.css';
    document.head.append(css);
    xtermReady = script('/vendor/xterm/xterm.js').then(() => script('/vendor/xterm/addon-fit.js'));
  }
  return xtermReady;
}

// endregion

// region the dock

function build() {
  dock = document.createElement('section');
  dock.className = 'term-dock';
  dock.hidden = true;
  dock.setAttribute('aria-label', 'Terminal');
  dock.innerHTML = `
    <div class="term-grip" title="Drag to resize"></div>
    <header class="term-head">
      <div class="term-tabs" role="tablist"></div>
      <button type="button" class="icon-button" data-term-new title="New terminal">＋</button>
      <span class="term-spacer"></span>
      <button type="button" class="icon-button" data-term-max title="Bigger / smaller">⤢</button>
      <button type="button" class="icon-button" data-term-hide title="Hide (Ctrl+\`)">▾</button>
    </header>
    <div class="term-body"></div>`;
  document.body.append(dock);
  tabsEl = dock.querySelector('.term-tabs');
  bodyEl = dock.querySelector('.term-body');

  toggleBtn = document.createElement('button');
  toggleBtn.type = 'button';
  toggleBtn.className = 'term-toggle';
  toggleBtn.title = 'Terminal (Ctrl+`)';
  toggleBtn.innerHTML = '<span aria-hidden="true">›_</span> Terminal';
  toggleBtn.addEventListener('click', () => show());
  document.body.append(toggleBtn);

  dock.querySelector('[data-term-new]').addEventListener('click', () => create().catch(fail));
  dock.querySelector('[data-term-hide]').addEventListener('click', () => hide());
  dock.querySelector('[data-term-max]').addEventListener('click', () => {
    dock.classList.toggle('max');
    setHeight();
  });
  grip(dock.querySelector('.term-grip'));

  document.addEventListener('keydown', (e) => {
    if (e.ctrlKey && !e.altKey && !e.metaKey && (e.key === '`' || e.code === 'Backquote')) {
      e.preventDefault();
      dock.hidden ? show() : hide();
    }
  });
  new ResizeObserver(() => fitActive()).observe(bodyEl);
}

function height() {
  return Math.max(140, Math.min(window.innerHeight - 120, load(HEIGHT_KEY, 300)));
}

/** The page above makes room for the dock (--dock is subtracted from its height). */
function setHeight() {
  const h = dock.hidden ? 0 : dock.classList.contains('max') ? window.innerHeight - 60 : height();
  dock.style.height = h + 'px';
  document.documentElement.style.setProperty('--dock', h + 'px');
  window.dispatchEvent(new Event('resize')); // the editor refreshes its size
}

function grip(el) {
  el.addEventListener('pointerdown', (e) => {
    e.preventDefault();
    el.setPointerCapture(e.pointerId);
    dock.classList.remove('max');
    const move = (ev) => {
      save(HEIGHT_KEY, Math.round(window.innerHeight - ev.clientY));
      setHeight();
    };
    const up = () => {
      el.removeEventListener('pointermove', move);
      el.removeEventListener('pointerup', up);
    };
    el.addEventListener('pointermove', move);
    el.addEventListener('pointerup', up);
  });
}

export async function show() {
  dock.hidden = false;
  toggleBtn.hidden = true;
  save(OPEN_KEY, true);
  setHeight();
  await loadXterm();
  if (!terms.size)
    await attachAll();
  if (!terms.size)
    await create();
  else
    focus(active ?? [...terms.keys()][0]);
}

function hide() {
  dock.hidden = true;
  toggleBtn.hidden = false;
  save(OPEN_KEY, false);
  setHeight();
}

function fail(err) {
  toast(err.message, 'error');
}

// endregion

// region terminals

async function attachAll() {
  const res = await get('/api/terms?scope=' + encodeURIComponent(scope));
  longPoll = !!res.long;
  for (const t of res.terms)
    if (!terms.has(t.id))
      add(t);
  const wanted = load(ACTIVE_KEY, null);
  if (wanted && terms.has(wanted))
    focus(wanted);
}

async function create() {
  await loadXterm();
  const size = guessSize();
  const t = await api('/api/terms', { p: scope, cols: size.cols, rows: size.rows });
  add(t);
  focus(t.id);
  return t.id;
}

/** Roughly how many columns and rows fit, before a terminal exists to measure. */
function guessSize() {
  const w = bodyEl.clientWidth || window.innerWidth - 40;
  const h = bodyEl.clientHeight || height() - 40;
  return { cols: Math.max(40, Math.floor((w - 16) / 8.4)), rows: Math.max(8, Math.floor((h - 8) / 17)) };
}

function add(info) {
  const el = document.createElement('div');
  el.className = 'term-pane';
  el.hidden = true;
  bodyEl.append(el);

  const term = new window.Terminal({
    cursorBlink: true,
    fontFamily: getComputedStyle(document.documentElement).getPropertyValue('--code') || 'monospace',
    fontSize: 13.5,
    lineHeight: 1.15,
    scrollback: 5000,
    allowProposedApi: false,
    theme: {
      background: '#111215', foreground: '#e4e6ea', cursor: '#7cc4ff', selectionBackground: '#33506e',
      black: '#1e2024', red: '#ff8577', green: '#8be09b', yellow: '#f2c36b', blue: '#7cc4ff', magenta: '#d7a6ff',
      cyan: '#79e0d8', white: '#e4e6ea', brightBlack: '#6b6f78', brightRed: '#ffa79c', brightGreen: '#aef0ba',
      brightYellow: '#ffd890', brightBlue: '#a5d6ff', brightMagenta: '#e6c4ff', brightCyan: '#a6f0ea', brightWhite: '#ffffff',
    },
  });
  const fit = new window.FitAddon.FitAddon();
  term.loadAddon(fit);
  term.open(el);

  const tab = document.createElement('div');
  tab.className = 'term-tab';
  tab.setAttribute('role', 'tab');
  tab.innerHTML = '<span class="term-dot"></span><span class="term-title"></span><button type="button" class="term-close" title="Close (ends the shell)">✕</button>';
  tab.querySelector('.term-title').textContent = info.title;
  tab.addEventListener('click', (e) => { if (!e.target.closest('.term-close')) focus(info.id); });
  tab.addEventListener('dblclick', () => rename(info.id));
  tab.querySelector('.term-close').addEventListener('click', () => close(info.id));
  tabsEl.append(tab);

  const t = { id: info.id, title: info.title, term, fit, el, tab, next: 0, alive: info.alive !== false, polling: false, inbuf: '', intimer: 0, cols: 0, rows: 0 };
  terms.set(info.id, t);
  mark(t);

  term.onData((data) => send(t, data));
  term.onBinary((data) => send(t, data));
  term.onTitleChange((title) => { if (title) tab.title = title; });
  // Ctrl+Shift+C / V copy and paste like other Linux terminals (Ctrl+C stays the interrupt).
  term.attachCustomKeyEventHandler((e) => {
    if (e.type === 'keydown' && e.ctrlKey && e.shiftKey && e.code === 'KeyC') {
      const text = term.getSelection();
      if (text) navigator.clipboard?.writeText(text).catch(() => {});
      return false;
    }
    if (e.type === 'keydown' && e.ctrlKey && e.shiftKey && e.code === 'KeyV') {
      navigator.clipboard?.readText().then((text) => term.paste(text)).catch(() => {});
      return false;
    }
    if (e.ctrlKey && (e.key === '`' || e.code === 'Backquote')) return false;
    return true;
  });
  return t;
}

function mark(t) {
  t.tab.classList.toggle('ended', !t.alive);
  t.tab.classList.toggle('active', t.id === active);
}

function focus(id) {
  const t = terms.get(id);
  if (!t) return;
  active = id;
  save(ACTIVE_KEY, id);
  for (const o of terms.values()) {
    o.el.hidden = o.id !== id;
    mark(o);
  }
  fit(t);
  t.term.focus();
  poll(t);
}

function fitActive() {
  const t = terms.get(active);
  if (t && !dock.hidden) fit(t);
}

function fit(t) {
  if (dock.hidden || t.el.hidden) return;
  try { t.fit.fit(); } catch { return; }
  const { cols, rows } = t.term;
  if (t.alive && (cols !== t.cols || rows !== t.rows)) {
    t.cols = cols;
    t.rows = rows;
    clearTimeout(t.rtimer);
    t.rtimer = setTimeout(() => api(`/api/terms/${t.id}/resize`, { cols, rows }).catch(() => {}), 120);
  }
}

/** Keys are gathered for a moment and sent together (a paste or fast typing is one request). */
function send(t, data) {
  if (!t.alive) return;
  t.inbuf += data;
  if (t.intimer) return;
  t.intimer = setTimeout(async () => {
    const chunk = t.inbuf;
    t.inbuf = '';
    t.intimer = 0;
    try {
      await api(`/api/terms/${t.id}/input`, { data: chunk });
      if (!longPoll) poll(t, true);
    } catch (err) {
      fail(err);
    }
  }, 8);
}

function decode(b64) {
  const bin = atob(b64);
  const bytes = new Uint8Array(bin.length);
  for (let i = 0; i < bin.length; i++) bytes[i] = bin.charCodeAt(i);
  return bytes;
}

/**
 * Reads what the shell printed, for as long as it's the terminal on show. With a server that answers several
 * requests at once, each read waits for output (long poll); otherwise it asks every so often, quicker after typing.
 */
async function poll(t, nudge = false) {
  if (nudge) t.quickUntil = Date.now() + 1500;
  if (t.polling) return;
  t.polling = true;
  try {
    while (terms.get(t.id) === t && t.id === active && !dock.hidden) {
      let res;
      try {
        res = await get(`/api/terms/${t.id}?from=${t.next}&wait=1`);
      } catch (err) {
        if (err.status === 404 || /No such terminal/.test(err.message)) { t.alive = false; mark(t); break; }
        await sleep(1500);
        continue;
      }
      if (res.reset) t.term.write('\r\n\x1b[2m[older output was trimmed]\x1b[0m\r\n');
      if (res.data) t.term.write(decode(res.data));
      t.next = res.next;
      if (!res.alive) {
        t.alive = false;
        mark(t);
        break;
      }
      if (!longPoll && !res.data)
        await sleep(Date.now() < (t.quickUntil || 0) ? 60 : 400);
    }
  } finally {
    t.polling = false;
  }
}

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

async function close(id) {
  const t = terms.get(id);
  if (!t) return;
  try { await api(`/api/terms/${id}/close`); } catch { /* already gone */ }
  terms.delete(id);
  t.term.dispose();
  t.el.remove();
  t.tab.remove();
  if (active === id) {
    active = null;
    const next = [...terms.keys()].pop();
    if (next) focus(next);
    else hide();
  }
}

function rename(id) {
  const t = terms.get(id);
  const title = window.prompt('Name this terminal', t.title);
  if (!title || !title.trim()) return;
  t.title = title.trim();
  t.tab.querySelector('.term-title').textContent = t.title;
  api(`/api/terms/${id}/rename`, { title: t.title }).catch(fail);
}

// endregion

/**
 * Types a command into a new terminal and shows it (sign in to GitHub, run a composer script…).
 * The command runs as if typed, so it can ask questions and you answer them there.
 */
export async function runInTerminal(command, title) {
  await show();
  const id = await create();
  const t = terms.get(id);
  if (title) {
    t.title = title;
    t.tab.querySelector('.term-title').textContent = title;
    api(`/api/terms/${id}/rename`, { title }).catch(() => {});
  }
  send(t, command + '\r');
  return id;
}

build();
if (load(OPEN_KEY, false))
  show().catch(fail);
