# xe-developer: notes for Claude

A phpxe-desktop app for making phpxe-desktop apps (README.md has the map). PHP 8.2+, phpxe templates (pages/,
components/ → build/ by `composer build`), plain JS modules in public/js, SQLite `Store`. No framework.

- **Security**: POSTs need header `X-Xe-Developer: 1` and a local Host (127.0.0.1/localhost/[::1]); file paths go
  through `Projects::Resolve` (inside the app, no `..`, no SKIP dirs, no symlinks out); `?p=` must be an app in the
  Store. Never run a shell with user text: programs are argv lists (`Proc::Run`, job steps). The terminal is the one
  place people type commands, and it's their own shell.
- **Programs**: `Proc::Env()` = the environment for anything of the user's (PHPXE_* and the bundled PHP's
  `LD_LIBRARY_PATH`/empty `PHP_INI_SCAN_DIR` removed; PATH joined with `PATH_SEPARATOR`, on Windows with phpxe-desktop's
  bin folder, and the registered PHP's folder when no php is on the PATH (looked for on the list Env() has built: `Which()` with no
  path builds Env(), and the two once called each other until the memory ran out): a Windows install has none, and a project's
  `composer test`/Composer .bat proxies call `php`; our own composer.json scripts say `@php`). **Both systems**: every folder of phpxe-desktop's comes from `Phpxe\Desktop\Places` (`Installs::AppsDir`,
  `Runtimes::StoreDir/UserConfig/SystemConfig`, `Signing::KeyFile`, `Deploy::Find`, `{home}`); a path someone types
  or picks (where a clone or a new app goes, a built file, a runtime) goes through `Paths`: `IsAbsolute` knows `C:\` and
  `\\server` on Windows, `Clean` writes it with forward slashes (Windows takes them), `Home()` likewise; never
  `str_starts_with($p, '/')` for "a full path" (that refused every Windows folder), and the JS joins a parent and a
  name with `joinPath` (ui.js) so the separator follows what was typed; `Proc::Which` knows
  .exe/.cmd/.bat and `Places::Runs`; `Proc::Startable($argv, $path, $cwd)` names the file Windows can start (it starts a
  bare name only as an .exe: `composer` = composer.bat, `vendor/bin/phpxe` = its .bat), applied by `Proc::Run` and to every
  job step in `Jobs::Start`: write commands as `['composer', …]` and never start one with proc_open directly; `Proc::Detach` starts what must outlive the request (jobs' runner, xe-deploy: setsid
  on Linux, `Desktop::Start` inside the app on Windows, since a program PHP starts itself dies with the app there);
  `Proc::Run` reads pipes without select() on Windows and `RunMany` runs one after the other; `Jobs::Alive/Kill` =
  /proc + `kill -- -pid` or tasklist + `taskkill /T`; `Tool::IsSystem` = /usr/ or Program Files, `InstallSteps` runs
  install.ps1 with PowerShell; static-php.dev downloads (`StaticBuilds/DownloadSteps`, bin/fetch-php.php: tar, ldd)
  stay Linux-only and say so. Our own PHP scripts (bin/job.php, bin/term.php,
  bin/fetch-php.php) start with `Proc::Script($file, ...$args)` (`PhpArgv()` = a bundled PHP's ini, ext dir and libs;
  the built app is packed (build.protect pack), so our code is in a phar that PHP can't start by name: Script()
  `require`s it from -r); an app's own build commands use `Proc::AppPhp()` (the php on PATH, else phpxe-desktop's runtime: `Runtimes::DefaultPhp()` reads runtimes.json and the store, which is all a Windows install has). Never `PHP_BINARY`
  directly, never `glob/realpath/chdir` on our own files (they're inside the phar).
- **Jobs** (`Jobs`, bin/job.php): anything slow is a job (steps = argv or `write`), followed by `watchJob()` in
  ui.js; the console is found with ui.js `CONSOLE` (never `[data-console]` alone: the project page's root has that
  attribute too, and the log went into a panel left hidden); `kind` + `project` meta stop two at once. A job that should add an app when done: meta `then.add_project`.
- **Terminals** (`Terminals`, bin/term.php, public/js/terminal.js): `script -qfec $SHELL /dev/null` = a real PTY; output
  appended to `<id>.out` (trimmed at 8 MB, offset in `.trim`), input appended to `<id>.in`, resize = `stty -F <pts>`.
  GET /api/terms/{id}?from&wait long-polls only when the server has workers (`$longPoll`: desktop,
  PHP_CLI_SERVER_WORKERS>1, XEDEV_LONG_POLL=1); data is base64. Per app (scope = project path, '' = home pages).
  `runInTerminal(cmd)` types a command into a new one (GitHub sign-in uses it). **Windows**: `WindowsShell()`
  (pwsh, powershell, cmd) under `phpxe-desktop pty` (`PtyCommand`: ConPTY in the launcher, which appends to `.out`
  itself and follows `.size` = "cols rows"); alive = a fresh `.beat` touched by bin/term.php (`Living`: tasklist
  per poll would start a program each time); Close = taskkill of the keeper's tree. Not run in tests here: only
  `PtyCommand`/`Living` are.
- **Git** = `Git` (porcelain v2, `ENV` no prompts/pager/colour); pull/push/fetch/publish are jobs (publish =
  `GitHub::PublishSteps`: `gh repo create … --push`, then `gh repo edit --add-topic` `GitHub::TOPIC` with `cwd` = the
  folder, so every repository made here carries `built-with-phpxe`); commit with ticked files = reset + add of those paths only; ↶ on a file = `Discard` (restore from HEAD; a file in no
  commit, staged or not (`cat-file -e HEAD:path` fails), is refused: 🗑 = `Discard(..., deleteNew: true)`, since restore
  --source=HEAD would delete a staged new file as if it were a change), "Throw away all changes…" = `DiscardAll($root,
  $newFiles)` (reset -- ., merge/cherry-pick/revert --quit, checkout -- ., so a staged new file stays a new file (reset
  --hard deletes it); new files only when asked (clean -fd, never ignored ones); the page asks twice: the changes, then
  the new files). The sidebar's marks = `Git::Sync` (GET /api/git/summary, no
  network; also `tag` + `unreleased` = commits since the newest tag), drawn by ui.js `syncLook()`: green ✓ only with nothing to
  commit, push or release (✎ changed, ↑ unpushed, ◆n unreleased, ↓ behind); Fetch all / Pull all = one job (kind `git-all`, `FetchAllSteps`/`PullAllSteps`, pull `--ff-only`) of
  `keep_going` steps (bin/job.php counts a failure and goes on). Tests point HOME at a temp folder: `SetIdentity` writes the GLOBAL
  git config.
- **Activity** = `Activity` (src/Activity.php, pages/activity.html, public/js/activity.js): GitHub across every repository
  = `Repos()` (apps with a GitHub remote, `RepoOf`, + setting `activity_repos`) asked at once through `gh api -i` with
  `If-None-Match` (`Proc::RunMany`; answers cached per path in data/cache `activity-*.json`, a 304 reuses the last body
  and costs no rate limit; `Parse()` reads status/ETag/rate limit; tests set `Activity::$gh`). `Snapshot()` = running,
  runs (`RUNS_PER_REPO`), pulls + `Checks()` per head sha, problems per repository, rate. On demand: `Jobs()`, `Log()`
  (`gh run view --log[-failed]`, finished runs only), `Workflows()` (+ default branch; `Dispatch()` reads
  `workflow_dispatch` inputs from the local checkout's file, else GitHub's copy). Actions = gh argument lists after
  `Need()` (owner/name + a positive id): `Rerun/Cancel/Merge(MERGE)/Close/Start` (inputs the file declares only, `-f`).
  GET/POST /api/activity[/jobs|log|workflows|rerun|cancel|start|merge|close|repos]. The page polls `EVERY` s while
  visible (15 s with something running). Assistant read `github_activity`. **Branches to tidy** = `Branches()` (per
  repository: `repos/<r>`, its branches, open + closed pulls, then one `compare` per branch without a pull request, at
  most `COMPARES_PER_REPO`): offered = `merged` (its PR merged), `closed` (PR closed unmerged: not ticked by default),
  `behind` (nothing the default lacks); never the default, protected, open-PR or ahead branches (`other` = counted).
  `DeleteBranches()` re-checks default/open PR and runs `gh api -X DELETE …/git/refs/heads/<name>` (`ValidRef`);
  `SetAutoDelete()` = `delete_branch_on_merge` via PATCH (one repo or all). GET /api/activity/branches, POST
  /api/activity/branches/delete, /api/activity/autodelete. Loaded once per page open + ↻, not polled.
- **Marketplace** = `Marketplace` (sources = setting `plugin_sources`, `DEFAULT_SOURCES` while unset = this repo's
  marketplace/plugins.json (falling back to the bundled copy, only for that first one) + xepress's list; Packagist toggle
  `packagist_source`; cache in data/cache `market2-*` `FRESH`). Every entry goes through `Clean()` (names, https
  repositories, constraints, tags, components) and has a `kind` from `KINDS` (components → `composer require --dev`,
  library → `composer require`, service = a phpxe-desktop app id → manifest `requires` + its `client` into lib/
  (`Plugins::AddService/RemoveService`, the manifest edited as objects so `{}` stays), xepress → installed by the site
  itself; a xepress list is read by `FromXepress`) and a `key` = kind:name (picks, dedupe; Packagist's copy of a listed
  package is dropped). A plugin/library/service we make = an entry in marketplace/plugins.json. Adding takes
  repository/constraint/install from the listing; /api/market marks each listing's apps (`Plugins::Installed/
  Packages/Services`). An app's Plugins tab = GET /api/plugins?p= (`fits` = the kinds it can take: Composer kinds with a
  composer.json, service with a phpxe-desktop.json, xepress for xepress; each listing's `have`), drawn by project.js with
  listing.js (shared with plugins.js: `card`, `detailHead`).
- **Sidebar** = `sidebar()` in index.php (groups apps/sites/sources/missing, A–Z, Composer names shortened) +
  components/sidebar.html + `wireSidebar()` in ui.js (fold state `xd-folded-groups`, filter `data-apps-filter`).
  Run/Serve/Stop = `wireRun(root)` in run.js on the app's page AND the editor (root's data-running/site/site-url/name;
  /edit passes `running` and `siteUrl` like /project).
- **Run/Build options** = `Projects::Options/SaveOptions` (setting `options:<path>`), `RunArgv/BuildArgv/BuiltFile`;
  a new phpxe-desktop flag = a field there + the dialog in pages/project.html + `preview()` in project.js.
- **Console projects** (`Projects::Inspect` `console` = manifest kind console, `command` = `Projects::Command`): Run
  doesn't start a job but answers `terminal` = `ShellLine(RunArgv(..., '.', ..., true))` (args after `--`), which
  project.js types into a new terminal (`runInTerminal`); build mode `script` only for them (`Modes()`), the install
  step = `InstallArgv` (`--phpxe-install`); the page hides Components/Plugins. Template `console` = phpxe-desktop's.
- **Installed on this computer** = `Installs` (src/Installs.php): `State($store, $project)` reads phpxe-desktop's
  installed.json (`AppsDir()`/<id>, else /opt/phpxe-desktop/<id>: keep it in step with install.rs), xe-market's
  settings `from` (`FromMarket`: its data folder's settings.json, read only) and our record (setting `install:<path>`:
  id, version, commit, at, job) → `by` here | market | other, `changes` (the manifest's version, commits since the
  recorded commit, uncommitted), `can` (`HOWS`). `Refusal()`: xe-market's and sudo installs are never touched from
  here (Run is the answer). POST /api/projects/install-app {p, how} = the build steps (Build options) + `UninstallStep`
  (reinstall: `--uninstall --purge` of the installed copy; console apps `--phpxe-*`) + `InstallStep`, kind `build`,
  meta `then.install` = `Then()`, which GET /api/jobs/{id} hands to `Remember()` once the job worked (once per job id),
  like `then.add_project`. Build options' "Install it afterwards" goes through the same checks and record. The
  Overview card = `install_view()` in index.php + pages/project.html `[data-install-card]`, buttons
  `[data-install-app=install|update|reinstall|uninstall]` in project.js (reinstall and uninstall confirm first).
- **Prepared projects** (xe-journal: only its own parts + a pinned base; `Projects::PREPARE` = an executable
  bin/prepare.sh and no composer.json at the root): the script makes `PREPARED` = app/, which is `project['app']`: the
  folder with vendor/ (`installed`, `kind`), the one Run/Build/Check use (`BuildArgv(..., $project)` adds `-o` into the
  project's own dist/). Install = `PrepareStep()` (the page says Prepare); Run, Build and Check prepare first so edits
  reach app/. app/ is hidden from the file tree (edits there would be undone). Anything that runs a project's PHP uses
  `$project['app']`, never `path`.
- **Sites** (`Projects::InspectSite`, `site` true, kind site | xepress): no phpxe-desktop.json; composer requires
  acidtumbleweed/phpxe, or phpxe.json, or xepress. Run = a `serve` job (`Plugins::BuildSteps` + `SiteArgv`: php -S on
  `SitePort` (stable per folder, or Run options `port`), -t docroot + its index.php) answering `url`; Build/Doctor/
  Manifest don't apply (Build refuses). Run options `show` (`SHOW`: window | browser | none) = what project.js does
  once the server answers (`showWhenUp`): `previewSite()` = phpxe-desktop's `window.open(url, {browser: true, label:
  'site-<port>'})` (again = reload + focus; an older phpxe-desktop throws → the browser), `openSite()` = shell.open.
  Template `xepress-site` (in `SITE_TEMPLATES`) = clone xepress, `git remote rename origin upstream`, composer install;
  `xepress` = the same + phpxe-desktop.json. `MakeDesktop` writes phpxe-desktop.json (`SiteManifest`/`XepressManifest`;
  POST /api/projects/make-desktop). Template `site` = templates/site/ → templates/site.json (`bin/site-template.php`;
  build.exclude would strip pages/ and *.md from the folder itself), names filled in by `SiteFiles` (escaped per file
  type; a test checks site.json matches the folder), its name in composer.json `extra.name`.
- **The web side of an app** (`Projects::InspectWeb`, `project['web']`, null without `Projects::WEB_FILE` =
  phpxe-web.json beside phpxe-desktop.json; sites and sources have none): docroot, entry (default docroot/index.php),
  start, php {version, extensions, ini → `-d`}, env (upper-case, never PHPXE_*/PATH/the loader's: `WEB_ENV_NEVER`),
  setup {run, makes}, build (null = the manifest's dev.run), commands (label → text, ≤ 12: the admin's, as buttons
  `[data-web-command]` on the project page → POST /api/projects/web-command {p, label} = `WebSetupSteps` (if not yet)
  + `WebCommandStep`, kind `web-command`, env `WebEnv`, output in the console). Anything wrong is `problem`, said on
  the page, never thrown. Words `{project}` `{local}` `{home}` `{port}` = `WebFill`; `{local}` = `WEB_LOCAL` .phpxe-web/ in the project,
  made 0700 + a .gitignore line by `WebLocalFolder` (only when the file uses it). Serve = POST /api/projects/serve
  (kind `serve`, so it runs beside the desktop's `run`): PrepareStep + `Plugins::BuildSteps($project,
  WebBuildCommands)` + `WebSetupSteps` (none once `makes` exists) + php -S `WebArgv` with env `WebEnv` (+
  PHP_CLI_SERVER_WORKERS 4), answering url (`WebUrl`, the site port: `SitePort` is the project's, site or web side) +
  show. Pages: root data-serving/data-web-url, buttons [data-serve]/[data-stop-serve]/[data-preview-web]/[data-open-web]
  = a second `runner()` in run.js (`wireRun` returns running() and serving(); `xe:run` detail.web says which side);
  the Overview says it, the Manifest tab shows the file, Run options' Port/Show show for `project[serves]` (site or
  web), the command preview adds the php -S line. Assistant: `serve_app` (a site's = run_app; context `web_side`,
  `serving`), `stop_app` carries both job ids.
- **Release files** = `Projects::RELEASE_FILES` (templates/release/{release.yml, release.sh, phpxe-update.yml} →
  .github/workflows/release.yml, bin/release.sh, .github/workflows/phpxe-update.yml; the first two are xe-deploy's
  byte for byte: keep them so; phpxe-update.yml has `__EXTENSIONS__` = the manifest's php.extensions else
  `UPDATE_EXTENSIONS`, `__TEST__` = `composer test` if composer.json has that script else `composer build`, and runs on
  dispatch + a weekly schedule, since phpxe's notify reaches only its own account's repositories). `AddReleaseFiles`
  never overwrites, and readies the manifest as objects ({} stays): protect `pack` when unset (another value stays,
  with a word), bin/release.sh + dist/ in build.exclude. `ReleaseFilesMissing` → the page's note + POST
  /api/projects/release-files; `ReleaseFilesStep` (bin/release-files.php via `Proc::Script`) is the last step of every
  new desktop app (not sites).
- **Source projects** = phpxe / phpxe-desktop checkouts (`Projects::SOURCES` by composer name + a `needs` file;
  `InspectSource`, `source` true): page pages/source.html + source.js (tasks, Composer, Git, Release; no Run/Build/
  Plugins/Manifest/Check), tasks = `SourceTasks` (job steps; POST /api/projects/task, kind `task`). Run/build refuse
  them, the plugin market skips them. Clone shortcuts on the GitHub page.
- **Protect & sign** (Build options): `protect` ('' = the manifest's | none | strip | pack) → `--protect`, `sign` →
  `--sign Signing::KeyFile()` (phpxe-desktop's default key; `Signing::Make` = `phpxe-desktop key new`, only the .pub is
  read). Both need phpxe-desktop ≥ `Signing::SINCE` (checked when building, the dialog disables them).
- **Runtimes** = `Runtimes` reads phpxe-desktop's own files (store dir, runtimes.json) and changes them only through
  `phpxe-desktop runtime …` jobs. Downloads only from `STATIC_PHP` (static-php.dev); bin/fetch-php.php wraps a php into
  `runtime/{bin/php, runtime.json}` (same format as phpxe-desktop's Static PHP workflow).
- **Release** = xe-deploy (acidtumbleweed/xe-deploy), a separate app: `Deploy::Find()` (its installed.json, else
  `xe-deploy` on PATH) + `Open()` = `xe-deploy <folder>` started on its own; POST /api/deploy. xe-deploy reads our
  `projects` table read-only: keep its columns (path, added_at, opened_at).
- **Assistant** = `Assistant` (src/Assistant.php) + public/js/assistant.js (a drawer on every page via layout.html, Ctrl+K,
  history in sessionStorage). `Command()` = typed commands without AI; else `Ask()` through xe-agent (`lib/XeAgent.php`,
  a copy of xe-agent's client.php: keep it identical; `AiError`), `MAX_STEPS` rounds: `READS` run here (`Read`),
  `COMMANDS` the page runs at once, `CHANGES` are proposals the page applies through the SAME endpoints as its buttons.
  Every action goes through `Clean()` (paths via `Projects::Resolve`, apps via `Project()`); the schema has no optional
  fields. `add_package` (`Projects::PackageArg`/`RequireSteps`,
  POST /api/projects/require) and `clone_repo` (`RepoUrl`: https or owner/repo only, never ssh/ext::/paths;
  `CloneIntoSteps` into a NEW folder via `Resolve`, `--` before the URL; POST /api/projects/clone-into) are changes the
  person applies. A new ability = a type in READS/COMMANDS/CHANGES + `Clean` + `Read` or a `carryOut` case + the `Rules()` text.
  **Knowledge**: `System()` = `Rules()` + knowledge/foundation.txt (hand-written: how phpxe/phpxe-desktop apps are made
  and judged) + both READMEs: byte-stable (no dates, paths, apps: per-request facts go in the user message), sent with
  `cache` so xe-agent caches it. Guides' chapters = knowledge/<lib>/<slug>.txt + index.json, made by `bin/knowledge.php`
  (rerun when phpxe/phpxe-desktop docs change; read through index.json, never glob: the built app is a phar). The
  page tells editor.js (`xe:files-changed`, `xe:open-file`) and project.js (`xe:run`) what it did.
- phpxe templates: a boolean prints `true`/`false` (read a data- attribute back with ui.js `truthy()`; never `checked="{b}"`); a literal `{` is `&#123;`; regexes that
  contain `~` use `#` as the delimiter.
- Tests: `composer test` (tests/run.php, must stay green; on Windows too: USERPROFILE/APPDATA/LOCALAPPDATA/ProgramData/ProgramFiles point under the temp folder as HOME/XDG_* do, and the run stops before any test when `Places::ToolConfig()`/`AppsDir()` aren't under it (a test must never touch this computer's phpxe-desktop); a test that needs a POSIX shell or Linux's layout is declared with `linux_test()` and left out on Windows, counted in the summary). Browser checks: `PHP_CLI_SERVER_WORKERS=4 php -S
  127.0.0.1:8160 -t public` (no router script) + Playwright; a real window: `phpxe-desktop build . -o /tmp/x` then
  xvfb-run + xdotool (answer the install offer first).
- **The phpxe-desktop PHP library comes from composer.lock**, not from the untracked vendor/ folder: a change that needs newer
  `php/src` code (`Places`, `Desktop::Start`…) needs `composer update acidtumbleweed/phpxe-desktop` and the lock committed
  before the release, else the built app throws "Class … not found" while the checkout works.
