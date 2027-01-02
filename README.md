# xe-developer

A desktop app for making [phpxe-desktop](https://github.com/acidtumbleweed/phpxe-desktop) apps: install and update
phpxe-desktop, start new apps (including [xepress](https://github.com/acidtumbleweed/xepress) sites) and plain phpxe
websites, run and build them with the options you choose, bundle PHP into them, add plugins from a marketplace, edit components with syntax
highlighting, use Git and GitHub, and work in a built-in terminal.

It's a phpxe-desktop app itself (PHP + phpxe templates + plain JavaScript, no build step for the scripts).

![Setup: phpxe-desktop, what else it needs, and your apps](docs/screenshots/setup.png)

| | |
|---|---|
| ![Editing an app's components, with syntax highlighting](docs/screenshots/editor.png) | ![Build options: which PHP, protecting the code, signing](docs/screenshots/build-options.png) |

## Get it

Download `xe-developer-linux-x86_64` from the latest release, `chmod +x` it and run it (Windows: `xe-developer-windows-x86_64.exe`,
once phpxe-desktop's install.ps1 has set the tool up). Or from the source:

```bash
gh repo clone acidtumbleweed/xe-developer ~/xe-developer
```

```bash
cd ~/xe-developer && composer install
```

```bash
phpxe-desktop run
```

Or build it once and install it in your applications menu:

```bash
phpxe-desktop build && dist/xe-developer --install
```

It needs PHP 8.2+ with pdo_sqlite, mbstring and openssl, Composer, Git, and phpxe-desktop (Setup can install that).
The GitHub CLI (`sudo apt install gh`) is optional: it's what signs you in to GitHub.

### In a browser instead

```bash
PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8160 -t public
```

Then open http://127.0.0.1:8160. Several workers let terminals wait for output (long polling); with one, they ask
every so often instead. Don't pass a router script: static files would stop being served.

## Releases

Push a tag `v<version>` (the same as `"version"` in phpxe-desktop.json) and GitHub Actions
(.github/workflows/release.yml) builds `xe-developer-linux-x86_64` and `xe-developer-linux-aarch64`, each carrying its own static PHP
(phpxe-desktop's, from its Static PHP workflow: `phpxe-desktop runtime fetch`), and attaches them to a release. People download one, `chmod +x` it and run it; the first run
offers to add it to their applications menu.

```bash
git tag v0.1.0 && git push origin v0.1.0
```

Or with [xe-deploy](https://github.com/acidtumbleweed/xe-deploy), which does the version, commit, tag and push for you
and follows the build (an app's 🚀 Release button opens it there).

`bin/release.sh` is the build step (`RUNTIME=<a stored runtime>` to skip the download). The code is protected as
`build.protect` in phpxe-desktop.json says. With a repository secret `PHPXE_SIGNING_KEY` (the hex in
`~/.config/phpxe-desktop/signing.key`, made with `phpxe-desktop key new`) each file also gets a `.sig`, which
xe-market checks against the public key in its listing.

**Your apps get the same.** A desktop app made here has, from the start, `.github/workflows/release.yml` and
`bin/release.sh` (the files above, as every xe-* app has them: a pushed tag `v<version>` becomes a GitHub release
of signed files, in the three kinds xe-market offers), `.github/workflows/phpxe-update.yml` (a pull request that
updates phpxe: when phpxe announces a release, once a week by itself, or by hand from the Actions tab; it checks with
`composer test`, or `composer build` until composer.json has a `test` script) and `"protect": "pack"` in its
manifest, with `bin/release.sh` and `dist/` kept out of the build. An app from before gets them with **Add release
files** on its page: nothing it already has is touched, and a `protect` of its own is left alone (with a word, since
xe-deploy releases packed apps only). `templates/release/` holds the files; keep them identical to xe-deploy's.
Publishing from your own organisation, end to end: xe-market's
[docs/PUBLISHING.md](https://github.com/acidtumbleweed/xe-market/blob/main/docs/PUBLISHING.md).

## What's in it

| Page | What it does |
| --- | --- |
| **Setup** | phpxe-desktop: installed version, newer releases, install / update / doctor; what else is needed (PHP, Composer, Git, gh) |
| **New app or site** | A new app from a template (hello, command-line app, to-do, xepress site), or a website (phpxe or xepress), in a folder you choose. A desktop app comes with its release files (see Releases) |
| **Plugins** | The marketplace: components, libraries, desktop services and xepress plugins from every source; kinds, search, tags, which apps have each, Add / Remove per app; **Sources** tab |
| **PHP runtimes** | PHPs to bundle into built apps (download a static PHP, pack this computer's, import a file) and this computer's PHPs |
| **GitHub** | Sign in / out (in the terminal, with `gh`), your repositories, clone (an app or phpxe site is added to your list); one-click clones of phpxe and phpxe-desktop. An app's Git tab has **Put it on GitHub…**: a new repository on your account from its folder, pushed, with the topic `built-with-phpxe` (how repositories built with phpxe are found: phpxe's update workflow, for one). Publishing apps from your own organisation, end to end: xe-market's [docs/PUBLISHING.md](https://github.com/acidtumbleweed/xe-market/blob/main/docs/PUBLISHING.md) |
| **Activity** | GitHub across every repository at once (your apps with a GitHub remote, plus any you add by name): workflows **running now**, open **pull requests** with their checks (Merge (squash / merge / rebase, branch deleted) or Close), **recent runs** per repository (Steps = its jobs and steps, Re-run, Re-run failed, Cancel, Log = the failed steps' or the whole log), **Start a workflow** (any with `workflow_dispatch`, with the inputs it declares, on a branch or tag), and **Branches to tidy** (across every repository: a merged pull request's branch, a closed one's, or one with nothing the default branch hasn't got, ticked and deleted together; the default branch, protected branches, open pull requests and branches with work of their own are never offered; a switch per repository, or for all at once, turns on GitHub's own "delete merged branches automatically"). Asks GitHub every 30 s while the page is open (15 s with something running), with ETags so unchanged answers don't count against the rate limit; the header says how many requests GitHub still allows |
| **An app** | Run ⚙ and Build ⚙ (with saved options), **On this computer** (Install, Update, Reinstall, Uninstall: the app installed from its folder as xe-market would install it, below), 🌐 Serve for an app that is also a website (below), 🚀 Release (opens it in xe-deploy; an app without its release files is offered **Add release files** first), Edit files, Doctor; tabs Overview, Git, Plugins (the marketplace as this app sees it: only the kinds it can take, **In this app** / **Available**, Add / Remove), Manifest |
| **Edit files** | Component editor: CodeMirror with phpxe highlighting, tag completion, a palette of components, compile errors marked on their lines; ▶ Run / Serve and ■ Stop (and a site's, or a web side's, Preview / Browser) in its bar |
| **Your apps** (sidebar) | Grouped (Apps, Sites, phpxe sources), A–Z, one line each (hover for the folder); groups fold and stay folded; **Find an app…** with more than 8 (Enter opens the first). A bar on the left = Git: green nothing to do, blue only a release, yellow the rest. Each app's Git state as of its last fetch: ✓ up to date, ↓n out of date (to pull), ↑n not pushed, both = diverged, `local` = no remote branch, • = changes not committed (hover for details). ⟳ **Fetch all** asks every remote; ⇣ **Pull all** brings every app up to date, fast-forward only (one with commits of its own is left for its Git tab). One that fails doesn't stop the rest |
| **Terminal** | Ctrl+` on any page: real shells docked at the bottom, tabs per app, they keep running between pages |
| **✨ Assistant** | Ctrl+K on any page: type commands (run, build, stop, check, open, pull, push, commit) or ask the AI, through xe-agent (below) |

### The assistant

✨ **Ask** (or Ctrl+K) opens a drawer on every page. The conversation follows you from page to page.

- **Commands**, understood by xe-developer itself (no AI, no xe-agent needed): `run`, `run notes`, `build`, `build
  clock`, `stop`, `check`, `open layout.html` / `open notes`, `fetch`, `pull`, `push`, `install`, `commit <message>`,
  `new branch <name>`. They act on the app you're in unless you name one (by its name or folder). Pull, push, commit
  and install wait for you to click Apply; the others happen at once.
- **Anything else goes to the AI** through [xe-agent](https://github.com/acidtumbleweed/xe-agent), your own local AI
  gateway: your agents, budgets and approvals (the task is "Help build apps"). It sees your apps, the one you're in
  (files, components, Git changes) and the file open in the editor, and looks up what it needs by itself (reads and
  searches files, Git status/diffs/log, compiles the app to see errors, the phpxe and phpxe-desktop guides, what's
  happening on GitHub: runs and pull requests). It can
  run, build, stop, check and open things at once. **Changes wait for you**: writing or deleting files (with the diff),
  a new app from a template, commits, pull, push, a new branch, composer install, **adding a Composer package**
  (`composer require`, `vendor/package[:constraint]`, optionally for development only) and **cloning a repository into
  a new folder of the app** (https:// or GitHub's owner/repo, a branch or tag; e.g. to read a library or use it as a
  Composer path repository), each with **Apply** or **Apply all**.
  After a template change the app is compiled; if it fails, **Ask to fix it** sends the errors back.
- **It knows phpxe and phpxe-desktop**: every request carries `knowledge/foundation.txt` (how these apps are made and
  what good choices look like in them) and both READMEs, and its `docs` look-up searches both full guides (phpxe's 35
  chapters, phpxe-desktop's 29) and the app's own README.md/CLAUDE.md. xe-agent caches those instructions, so after
  the first question they cost a tenth. `php bin/knowledge.php` refreshes `knowledge/` from phpxe and phpxe-desktop
  checkouts beside this one.

### Run and Build options

The ⚙ next to Run and Build opens the options, saved per app:

- **Run**: which PHP (this computer's, or a bundling runtime to try the exact PHP a build will carry) and arguments for the app.
- **Build**: bundled or system PHP, which runtime to bundle, the built file's path, **protect the code** (none, strip,
  or pack into a phar: see phpxe-desktop's README "Protecting the code"), **sign it** with your key (made there with one
  click; its public key is shown to copy into a marketplace listing), skip the build step, install it
  afterwards; optionally written into the app's `phpxe-desktop.json` as its defaults. The dialog shows the command it runs.

### Installing an app on this computer

An app's Overview has **On this computer**. **Install** builds it (with its Build options) and installs the file the
way xe-market would, from its folder: it's in your applications menu, or on your PATH as its command, and runs like any
app, no release needed. After you change it or pull, the card says what changed since the install (commits, uncommitted
changes, another version in the manifest): **Update** installs a new build over the old one and keeps its data,
**Reinstall** removes the installed copy with its data and cache first and installs it fresh, **Uninstall** takes it off
(its data stays). An app that xe-market installed is left to xe-market, which checks the publisher's signature and brings
its updates: the card says so, and **▶ Run** is how to try the folder's code. An app installed for everyone (sudo; as
administrator on Windows) isn't changed from here either. Build options' "Install it afterwards" is the same install,
under the same rules.

### On Windows

Install it from xe-market once phpxe-desktop's installer has run with `-Dev` (Git, Composer, a PHP, Rust). The same
app, with these differences:

- **The terminal is PowerShell** (PowerShell 7 when it's installed, else Windows PowerShell), run in a pseudo-console
  by phpxe-desktop (`phpxe-desktop pty`: releases after 0.5.37, Windows 10 1809 or newer). With an older phpxe-desktop
  the terminal's tab says the shell couldn't start: run the installer again.
- **PHP**: there is no `php` on the PATH. Jobs (composer install, builds, tests, tasks) get the PHP registered with
  phpxe-desktop on theirs, so a project's `php …` and Composer's `vendor\bin` commands work from the buttons. In a
  project's own composer.json, write scripts as `@php …`. PHP downloads come from phpxe-desktop's runtimes (Fetch);
  static-php.dev's tarballs are Linux.
- **Folders** are typed as Windows paths (`C:\dev\my-app`); clones and new apps go where you say.
- **Jobs outlive the window**: they're started by phpxe-desktop itself, and Stop ends a job's whole process tree.
- **Run needs phpxe-desktop 0.5.36 or newer** (older ones fail with `require(\\?\C:\…)`): run the installer again to
  update it.
- **Undoing on the Git page**: ↶ puts one changed file back, 🗑 deletes a new one, and "Throw away all changes…"
  does both for everything after asking. (Composer's `vendor/` showing up as new files means the project's
  .gitignore lacks it.)
- **Security software**: Install failing with `curl error 7 … after 0 ms` and a zip that "could not be written" is a
  firewall refusing Composer's PHP, not Composer. Allow that `php.exe` (or use `composer install --prefer-source`
  meanwhile), and put your projects' folder in the antivirus's exceptions: builds write programs there all day. The
  steps are in [phpxe-desktop's Windows guide](https://github.com/acidtumbleweed/phpxe-desktop/blob/main/docs/WINDOWS.md#security-software).
- **Releasing from Windows** works through xe-deploy, which runs the project's `composer test` first: tests must pass
  on Windows (no shell, no POSIX-only calls; see "Tests").

### Command-line apps

An app whose `phpxe-desktop.json` says `"kind": "console"` (the **Command-line app** template) has no window: **▶ Run**
types `phpxe-desktop run . -- <arguments>` into a new terminal in the app's folder, where it reads, writes and exits
like any command (Ctrl+C stops it). Build can also make it a plain **PHP script** (`build.mode` script: no launcher,
run by the PHP where it runs), and installing puts it on your PATH as its command (`install.command`). Its page swaps
Components and Plugins (pages-only) for how to run it. They need phpxe-desktop 0.4.0 or newer.

### Apps made by a script (like xe-journal)

Some apps keep only their own parts and pin what they're built on: xe-journal holds its theme, content and manifest,
and `bin/prepare.sh` lays them over xepress (at the version in `xepress.ref`) in `app/`, with its packages. An app
folder with a `phpxe-desktop.json`, an executable `bin/prepare.sh` and no `composer.json` of its own is worked on that
way: **Prepare** runs the script (where other apps have composer install), and Run, Build and the build check run it
first so they always use what you've just edited, then work in `app/`. Builds still land in the app's own `dist/`.
`app/` is left out of the file tree, since the script remakes it.

### Websites (phpxe sites that aren't desktop apps)

A folder without a `phpxe-desktop.json` whose `composer.json` requires `acidtumbleweed/phpxe` (or that has a
`phpxe.json`, or is an xepress checkout) is a **site**: open it, clone it from GitHub or start one with the **phpxe
website** template (pages, a layout component, `public/index.php` as the front controller, an Apache `.htaccess`;
`templates/site/`, shipped as `templates/site.json`: rerun `php bin/site-template.php` after changing it). **▶ Serve**
compiles its templates (its `composer build` script, else `vendor/bin/phpxe build`) and starts PHP's own server on
`127.0.0.1` (a port of its own per folder, or the one in ⚙), serving `public/` through its `index.php`. Once it
answers it opens as ⚙ **Once it's serving** says: a **preview window** (the default: phpxe-desktop's browser window,
0.5.11 or newer; older ones open the browser instead), **your browser**, or nothing. **🗔 Preview** and **Browser ↗**
next to Stop do either at any time (Preview again reloads the window and brings it forward).

The **xepress website** template clones xepress (its repository stays as the `upstream` remote, so `git pull upstream
main` brings its updates, and `origin` is free for your own) and runs `composer install`; Serve opens its installer.
It's xepress as a site for any PHP host; the **xepress site** template makes it a desktop app instead. Edit files compiles on save as in apps. There's no Build or Manifest: a site goes to a web
server as it is (deploy tools come later). **Also a desktop app?** on its Overview writes a `phpxe-desktop.json` for it
(its docroot, front controller and build step), and it becomes an app on your list, still working on web servers.

### Apps that are also websites (`phpxe-web.json`)

Some apps are both: the same pages in a window on the desktop and on a web server for a phone's browser, out of one
folder (xe-vault is the first: a drive vault on the desktop, an account on the server, one shared JavaScript core,
two thin PHP front controllers). A `phpxe-web.json` beside `phpxe-desktop.json` says how the web side is served, and
the app's page then has **▶ Run** (the desktop app) and **🌐 Serve** (the web side) side by side; both can run at once.
Serve compiles the templates, runs the web side's setup commands the first time, and starts PHP's own server on it,
then shows it as ⚙ **Once it's serving** says (a preview window, your browser, or nothing), like a site's Serve. The
web side's own `commands` (an admin's: an invite code, a setting) are buttons on the app's page: each runs in the app
folder with the web side's environment, the way Serve runs things, and what it prints shows in the console.

```json
{
    "docroot": "web/public",
    "entry": "web/public/index.php",
    "start": "/",
    "php": { "version": ">=8.2", "extensions": ["sodium"], "ini": { "memory_limit": "256M" } },
    "env": { "MYAPP_CONFIG": "{local}/config.php" },
    "setup": { "run": ["php web/bin/myapp setup --http --data={local}/data"], "makes": "{local}/config.php" },
    "build": ["vendor/bin/phpxe build pages build --config=phpxe.json --format=php"],
    "commands": { "Invite code": "php web/bin/myapp invite", "Accounts": "php web/bin/myapp accounts" }
}
```

| Key | What it does |
|---|---|
| `docroot` | The folder served as it is (default `public`, the same as the desktop's: then the one front controller tells the two apart with `Desktop::IsDesktop()` and `window.phpxe`). |
| `entry` | The front controller PHP's server routes every other request to (default `<docroot>/index.php` when it's there; `null` for files only). |
| `start` | The path opened once it answers (default `/`). |
| `php.version`, `php.extensions`, `php.ini` | What the web side needs; `ini` settings are passed to PHP's server as `-d`. |
| `env` | Environment for PHP (upper-case names; never `PHPXE_*`, `PATH` or the loader's). |
| `setup.run`, `setup.makes` | Commands run in the app folder before the first Serve, unless the file `makes` names is there: a server's config, its data folder. |
| `build` | Commands run before serving (default: the manifest's `dev.run`, the same build as the desktop's; `[]` for none). |
| `commands` | The web side's own commands, by label (up to 12): buttons on the app's page, run in the app folder with the web side's environment (after its setup, if that hasn't run yet); the output shows in the console. |

`{project}` (the app folder), `{local}`, `{home}` and `{port}` are filled in. `{local}` is `.phpxe-web/` in the
project: this computer's try-out of the web side (a config, data; 0700), made before setup and added to `.gitignore`.
The file is for the tools: phpxe-desktop never reads it (its manifest refuses keys it doesn't know, which is why
this is a file of its own), and a desktop build should exclude it along with the web-only code. Deployment to a web
host isn't in it yet: that's done as the app's own README says.

### Working on phpxe and phpxe-desktop

The tools themselves open here too: clone `acidtumbleweed/phpxe` or `acidtumbleweed/phpxe-desktop` (GitHub page,
**Work on the tools themselves**), or open a checkout's folder. They're recognised by their `composer.json` name (and,
for phpxe-desktop, its `launcher/`) and get a page of their own: Edit files, Git, the terminal, 🚀 Release (xe-deploy
releases phpxe by tag alone, since its version lives only in the tags) and their tasks:

- **phpxe**: `composer test`.
- **phpxe-desktop**: `cargo test`, `cargo build --release`, the end-to-end tests (`tests/e2e.sh`, needs xvfb-run and
  dbus-launch), and **Use this build**: builds the launcher and installs it as your `phpxe-desktop` command
  (`phpxe-desktop setup`), so Run and Build in every app use your build. Setup's update puts the released one back.

### PHP runtimes

A **bundled** build carries its own PHP, so it needs a runtime to bundle:

- **static-php.dev**: ready-made static PHPs (one file, extensions compiled in). Pick a version, xe-developer
  downloads it, makes it a runtime (`bin/fetch-php.php`) and adds it (`phpxe-desktop runtime import`).
- **phpxe-desktop's own builds**: `phpxe-desktop runtime fetch 8.3`, from phpxe-desktop's "runtimes" release. That
  release is made by its Static PHP workflow: "Start the workflow on GitHub" runs it once (`gh workflow run`).
- **Pack this computer's PHP**: `phpxe-desktop runtime pack`, with the extensions its php.ini loads and their libraries.
- **Import**: a runtime `.tar.gz`/folder, a static-php.dev download, or a static `php` program.

## Plugin marketplace

Everything an app can be built from, in four **kinds** (tabs on the Browse page):

| Kind | What it is | Add does |
|------|------------|----------|
| 🧩 phpxe components (`components`, the default) | Composer packages of type `phpxe-plugin`: components with a prefix, like phpxe-bulma's `<bulma-button>` | `composer require --dev`, then the app's build (phpxe bundles what they need at runtime) |
| 📚 Library (`library`) | Code the app runs, like [phpxe-schema](https://github.com/acidtumbleweed/phpxe-schema) (which also gives `<schema-report>`) | `composer require` (not `--dev`), then the build |
| 🖥️ Desktop service (`service`) | A phpxe-desktop app other apps talk to: xe-agent (AI), xe-widget (widgets), xe-cron (scheduled jobs). `name` is its app id | adds it to the app's `phpxe-desktop.json` `requires` (doctor and the stores then know) and copies its PHP `client` into `lib/` unless the app already has that file; only for phpxe-desktop apps |
| 📰 xepress plugin (`xepress`) | A xepress site plugin (.zip) from a xepress marketplace list | nothing here: a site installs plugins itself (Admin → Plugins → Find plugins); the details give the download and the source to add there |

A library or components listing may say `"install": "dev"` or `"require"` to change how Composer adds it.

Plugins come from **sources**: JSON lists anyone can host at an https:// address (a file in a GitHub repository works,
by its raw address), plus Packagist's packages of type `phpxe-plugin` (can be switched off). The default sources are
[marketplace/plugins.json](marketplace/plugins.json) in this repository (read from GitHub, falling back to the copy
that comes with xe-developer) and xepress's own plugin list. A xepress list (`"xepress-plugins": 1`, slugs with versions)
works as a source as it is: each plugin shows its newest stable version. When two sources list the same plugin, the
higher one wins (and Packagist's copy of a listed package isn't a second entry). Lists are kept for an hour (↻ asks again).

```json
{
  "format": "phpxe-plugins",
  "version": 1,
  "name": "Your name",
  "description": "What these are",
  "plugins": [
    {
      "name": "you/phpxe-charts",
      "kind": "components",
      "title": "Charts",
      "icon": "📈",
      "description": "Bar, line and pie charts as components.",
      "repository": "https://github.com/you/phpxe-charts",
      "constraint": "^1.0",
      "prefix": "chart-",
      "components": ["chart-bar", "chart-line", "chart-pie"],
      "tags": ["charts", "data"],
      "author": "You",
      "license": "MIT",
      "requires": { "php": ">=8.2" }
    },
    {
      "name": "com.you.weather",
      "kind": "service",
      "title": "Weather",
      "description": "Today's weather for any app that asks.",
      "constraint": "^1.0",
      "client": "https://raw.githubusercontent.com/you/weather/main/client/Weather.php"
    }
  ]
}
```

Only `name` (vendor/package; an app id for a service) is required. A plugin that isn't on Packagist needs `repository` (https Git) and a
`constraint` (`dev-main` when it has no tags). Adding one = `composer config repositories.<x> vcs <repository>` (when
needed) + `composer require --dev <name>:<constraint>` + the app's build. Entries that don't look right are left out.

To list a new plugin of ours: add it to `marketplace/plugins.json` and push.

## The code

| Where | What |
| --- | --- |
| `public/index.php` | The front controller: pages and the JSON API (`/api/…`); POSTs need the `X-Xe-Developer: 1` header and a local Host |
| `pages/`, `components/` | phpxe templates, compiled into `build/` (`composer build`) |
| `public/js/` | One module per page + `ui.js` (shared, incl. the sidebar), `terminal.js` (the dock), `git.js` (the Git tab), `editor.js`, `run.js` (Run/Serve/Stop on the app's page and in the editor), `listing.js` (a marketplace card and details, for the Plugins page and an app's Plugins tab) |
| `src/Store.php` | SQLite: settings and your apps list |
| `src/Proc.php` | Running programs (clean environment, `PhpArgv()` for our own PHP scripts, `AppPhp()` for your apps' builds) |
| `src/Jobs.php`, `bin/job.php` | Background jobs (installs, builds, clones…) with logs the page follows |
| `src/Terminals.php`, `bin/term.php` | Terminals: a shell in a pseudo-terminal (`script`; on Windows `phpxe-desktop pty`), output to a file, input from a file, resized with `stty` (Windows: a size file) |
| `src/Tool.php` | phpxe-desktop itself: version, releases, install/update |
| `src/Projects.php` | Apps and sites: files, templates, compile checks, Run/Build options |
| `templates/site/`, `bin/site-template.php` | The phpxe website template (made into `templates/site.json`, which the packed app carries) |
| `templates/release/`, `bin/release-files.php` | The release files every desktop app gets (`Projects::AddReleaseFiles`: new apps at the end of their job, older ones with Add release files) |
| `src/Plugins.php`, `src/Marketplace.php` | Installed plugins; marketplace sources |
| `src/Runtimes.php`, `bin/fetch-php.php` | PHP runtimes |
| `src/Deploy.php` | xe-deploy: found where phpxe-desktop installs apps, started with an app's folder (🚀 Release) |
| `src/Git.php`, `src/GitHub.php` | Git (status, commits, branches, pull/push as jobs) and GitHub (through `gh`) |
| `src/Activity.php`, `public/js/activity.js` | The Activity page: runs, pull requests and workflows across every repository, through `gh api` with conditional requests (`Proc::RunMany` asks every repository at once) |
| `src/Assistant.php`, `public/js/assistant.js` | The assistant: typed commands, the AI through xe-agent (`lib/XeAgent.php`, its client), the drawer |
| `knowledge/`, `bin/knowledge.php` | What the assistant knows: the foundation (by hand), phpxe's and phpxe-desktop's READMEs and guides (copied) |

Data lives in phpxe-desktop's data folder for the app (`~/.local/share/com.acidtumbleweed.xedeveloper`), or
`$XEDEV_DATA`. `XEDEV_PHPXE_DESKTOP` points at a phpxe-desktop other than the one on your PATH.

## Tests

```bash
composer test
```

They run in a temp folder with `HOME` pointed there (your git config, runtimes and apps are never touched). On Windows
the same suite runs with `USERPROFILE`, `APPDATA`, `LOCALAPPDATA`, `ProgramData` and `ProgramFiles` pointed there
instead; the few tests that need a POSIX shell or Linux's folders are left out and counted in the summary.
