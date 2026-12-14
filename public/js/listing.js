// A marketplace listing drawn the same way everywhere: its card in a grid and the top of its details (facts,
// components). The Plugins page and an app's Plugins tab add what's theirs (which apps have it, Add/Remove).

export const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
export const KIND_ICON = { components: '🧩', library: '📚', service: '🖥️', xepress: '📰' };

export function kindTag(p, kinds) {
  return `<span class="kind-tag">${KIND_ICON[p.kind] || ''} ${esc(kinds[p.kind] || p.kind)}</span>`;
}

/** A card; `badge` is HTML beside the title (in N apps, installed). */
export function card(p, kinds, { picked = false, badge = '' } = {}) {
  return `<li><button type="button" class="market-card${picked ? ' picked' : ''}" data-pick="${esc(p.key)}">
      <span class="market-icon" aria-hidden="true">${esc(p.icon || p.title.slice(0, 1))}</span>
      <span class="market-text">
        <span class="market-title"><strong>${esc(p.title)}</strong>${badge ? ` ${badge}` : ''}</span>
        <span class="muted small mono">${esc(p.name)}</span>
        <span class="market-desc small">${esc(p.description) || '<span class="muted">No description.</span>'}</span>
        <span class="muted small market-meta">${kindTag(p, kinds)} · ${esc(p.source)}${p.components.length ? ` · ${p.components.length} component${p.components.length === 1 ? '' : 's'}` : ''}${p.downloads ? ` · ${p.downloads.toLocaleString()} installs` : ''}</span>
      </span>
    </button></li>`;
}

/** How a listing gets into an app, for the details. */
function installsFrom(p) {
  if (p.kind === 'service') return `<dt>Adds</dt><dd>a line in the app's <span class="mono small">phpxe-desktop.json</span> requires${p.constraint ? ` (${esc(p.constraint)})` : ''}${p.client ? `, and its client <span class="mono small">lib/${esc(p.clientName)}</span>` : ''}</dd>`;
  if (p.kind === 'xepress') return p.download ? `<dt>Download</dt><dd><a href="${esc(p.download)}" target="_blank" rel="noopener" data-external>${esc(p.download.split('/').pop())} ↗</a>${p.sha256 ? `<br><span class="mono small muted">sha256 ${esc(p.sha256.slice(0, 16))}…</span>` : ''}</dd>` : '';
  const how = p.install === 'require' ? 'composer require (the app needs it when it runs)' : 'composer require --dev (built into the app)';
  return `<dt>Installs from</dt><dd>${p.repository ? `<span class="mono small">${esc(p.repository)}</span>${p.constraint ? ` (${esc(p.constraint)})` : ''}` : 'Packagist'}</dd><dt>As</dt><dd>${esc(how)}</dd>`;
}

/** The details' top: title (with a [data-close] button), description, facts and components. */
export function detailHead(p, kinds) {
  return `
    <div class="card-head">
      <h2><span aria-hidden="true">${esc(p.icon)}</span> ${esc(p.title)}</h2>
      <button type="button" class="icon-button" data-close title="Close">✕</button>
    </div>
    <p class="mono small">${esc(p.name)}</p>
    ${p.description ? `<p>${esc(p.description)}</p>` : ''}
    <dl class="facts">
      <dt>From</dt><dd>${esc(p.source)}</dd>
      ${p.author ? `<dt>By</dt><dd>${esc(p.author)}</dd>` : ''}
      ${p.license ? `<dt>License</dt><dd>${esc(p.license)}</dd>` : ''}
      <dt>Kind</dt><dd>${kindTag(p, kinds)}</dd>
      ${installsFrom(p)}
      ${p.version ? `<dt>Version</dt><dd>${esc(p.version)}</dd>` : ''}
      ${Object.entries(p.requires).map(([k, v]) => `<dt>Needs</dt><dd>${esc(k)} ${esc(v)}</dd>`).join('')}
      ${p.homepage ? `<dt>More</dt><dd><a href="${esc(p.homepage)}" target="_blank" rel="noopener" data-external>${esc(p.homepage.replace(/^https:\/\//, ''))} ↗</a></dd>` : ''}
    </dl>
    ${p.components.length ? `<h3>Components</h3><ul class="chips">${p.components.map((c) => `<li><span class="chip plugin">&lt;${esc(c)}&gt;</span></li>`).join('')}</ul>` : ''}`;
}

/** What removing it does, for the confirmation. */
export function removeQuestion(p) {
  return p.kind === 'service' ? `Take ${p.title} out of this app's requires? The app's code that talks to it stays.`
    : p.kind === 'library' ? `Remove ${p.name} from this app? Code that uses it stops working until it's changed.`
      : `Remove ${p.name} from this app? Pages using its components stop building until they're changed.`;
}

/** Words to search a listing by. */
export function searchText(p, kinds) {
  return [p.name, p.title, p.description, p.author, kinds[p.kind], ...p.tags, ...p.components].join(' ').toLowerCase();
}

/** xepress plugins are installed by the site itself (its code gate and admin log), so: how. */
export function xepressHow(p) {
  return `<h3>Installing it</h3>
    <p class="small">A xepress site installs its plugins itself: in the site, <strong>Admin → Plugins → Find plugins</strong>. If the site doesn't list it,
      add this source there: <span class="mono small">${esc(p.sourceUrl)}</span>.</p>`;
}
