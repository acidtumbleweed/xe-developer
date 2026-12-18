// New app or site: a template, a name, an id (apps only) and a folder; then the job that makes it, and its page.
import { api, toast, watchJob, pickFolder, qs, qsa, truthy } from './ui.js';

const form = qs('[data-new-form]');
const nameIn = form.elements.name;
const idIn = form.elements.id;
const parentIn = form.elements.parent;
const folderIn = form.elements.folder;
const full = qs('[data-full-path]');
const hasTool = truthy(form.dataset.tool);

const slug = (s) => s.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '') || 'app';
let idTouched = false;
let folderTouched = false;

function update() {
  const s = slug(nameIn.value);
  if (!idTouched) idIn.value = 'com.example.' + s.replace(/-/g, '');
  if (!folderTouched) folderIn.value = s;
  full.textContent = 'It goes in ' + parentIn.value.replace(/\/+$/, '') + '/' + folderIn.value;
  const template = form.elements.template.value;
  const site = template === 'site' || template === 'xepress-site';
  qs('[data-xepress-note]').hidden = template !== 'xepress';
  qs('[data-xepress-site-note]').hidden = template !== 'xepress-site';
  qs('[data-site-note]').hidden = template !== 'site';
  qs('[data-tool-note]').hidden = hasTool || template === 'xepress' || site;
  qs('[data-id-field]').hidden = site;
  idIn.required = !site;
  qs('[data-create]').textContent = site ? 'Create the site' : 'Create the app';
  qs('[data-name-hint]').textContent = template === 'xepress-site' ? 'The site\'s folder and its name here (the installer asks for the title people see).'
    : site ? 'The site\'s title: in its header, page titles and README.' : 'What the window, menus and the built file are called.';
}

if (!form.elements.template.value) qsa('input[name=template]', form)[0].checked = true;
nameIn.addEventListener('input', update);
idIn.addEventListener('input', () => { idTouched = true; });
folderIn.addEventListener('input', () => { folderTouched = true; update(); });
parentIn.addEventListener('input', update);
qsa('input[name=template]', form).forEach((r) => r.addEventListener('change', () => {
  if (r.value === 'xepress' && nameIn.value === 'My App') { nameIn.value = 'My Site'; }
  else if (r.value === 'todo' && nameIn.value === 'My App') { nameIn.value = 'To-do'; }
  else if ((r.value === 'site' || r.value === 'xepress-site') && nameIn.value === 'My App') { nameIn.value = 'My Website'; }
  update();
}));
qs('[data-choose-parent]').addEventListener('click', async () => {
  const p = await pickFolder('Where the app\'s folder goes', parentIn.value);
  if (p) { parentIn.value = p; update(); }
});
update();

form.addEventListener('submit', async (e) => {
  e.preventDefault();
  const button = qs('button[type=submit]', form);
  button.disabled = true;
  try {
    const r = await api('/api/projects/new', {
      template: form.elements.template.value,
      name: nameIn.value,
      id: idIn.value,
      folder: parentIn.value.replace(/\/+$/, '') + '/' + folderIn.value,
    });
    const job = await watchJob(r.job, { nextLabel: 'Open it →' });
    if (job?.state === 'ok' && job.url) location.href = job.url;
  } catch (err) {
    toast(err.message, 'error');
  } finally {
    button.disabled = false;
  }
});
