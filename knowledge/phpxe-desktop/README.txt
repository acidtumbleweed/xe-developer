# phpxe-desktop

Desktop apps built with [phpxe](https://github.com/acidtumbleweed/phpxe) (and anything built on it, like
[xepress](https://github.com/acidtumbleweed/xepress)): each app is **one executable file** that opens its own
windows, each filled by the app's pages, and reaches the OS (files, dialogs, notifications, clipboard, windows) from
PHP and from JavaScript.

Linux first (Ubuntu 22.04+ and anything with WebKitGTK 4.1). Windows and macOS come next.

**Install** (everything, from nothing: the libraries for app windows, the `phpxe-desktop` command on your PATH, and
[xe-market](https://github.com/acidtumbleweed/xe-market) to install apps with, and
[xe-control](https://github.com/acidtumbleweed/xe-control), the control panel for updates, app-window settings and PHP, and
xe-widget, the board for apps' widgets):

```bash
curl -fsSL https://raw.githubusercontent.com/acidtumbleweed/phpxe-desktop/main/install.sh | bash
```

To make apps too (build tools, PHP, Composer, Rust): add `-s -- --dev`, or answer yes when it asks.

```bash
phpxe-desktop new notes          # a new app from the template (--template todo: the to-do app), composer install included
cd notes
phpxe-desktop run                # work on it: reloads on every change, F12 = inspector
phpxe-desktop build              # dist/notes: the whole app in one file
./dist/notes --install           # in the applications menu, with its icon
```

## Install the tool

```bash
curl -fsSL https://raw.githubusercontent.com/acidtumbleweed/phpxe-desktop/main/install.sh | bash
curl -fsSL https://raw.githubusercontent.com/acidtumbleweed/phpxe-desktop/main/install.sh | bash -s -- --dev
```

`install.sh` (also `bash install.sh` from a copy of the repository) does, in order:

1. **Libraries for app windows**: WebKitGTK 4.1, GTK 3, libxdo, through apt, dnf, pacman or zypper (sudo asks for your
   password; skipped when they're there), and the GStreamer plugins video in a window needs (good, bad, libav: VP8/VP9,
   the H.264/VP9 parsers, H.264/AAC; `phpxe-desktop doctor` says which are missing).
2. **phpxe-desktop**: `phpxe-desktop-linux-<x86_64|aarch64>` from the latest release, checked against its `.sha256`,
   then `setup` (~/.local/bin). ~/.local/bin is added to the PATH in ~/.profile (and ~/.bashrc, ~/.zshrc) when it
   isn't there.
3. **xe-market**, **xe-control** and **xe-widget**: their latest releases, checked against their publisher's keys
   (`market_keys` in the script, also pinned in xe-market's settings so it trusts their updates), then `--install`ed.
   They come with phpxe-desktop: xe-market updates them and won't uninstall them. xe-widget (the board apps put
   widgets on) doesn't start with the computer unless you turn that on in its Settings. An app without a release yet
   is skipped.
4. With `--dev` (or yes when it asks): build tools and the -dev libraries, PHP with the extensions apps use, Composer
   (~/.local/bin, its installer checked) and Rust (rustup, just for you).

Options: `--dev`/`--no-dev`, `--no-market` (no xe-market, xe-control or xe-widget), `--no-control`, `--no-widget`, `--no-deps` (say what's missing instead of installing packages),
`--version v0.5.0`, `--system` (the command for everyone, /usr/local/bin), `--yes` (no questions). Running it again
updates phpxe-desktop, xe-market, xe-control and xe-widget. A downloaded `phpxe-desktop` file run with no command offers `setup` too.

| Command | |
|---|---|
| `phpxe-desktop setup [--system]` | Install this file as the `phpxe-desktop` command (`~/.local/bin`, or `/usr/local/bin`); says whether `PATH` finds it. |
| `phpxe-desktop setup --uninstall [--system]` | Remove it (packed runtimes stay in `~/.local/share/phpxe-desktop`). |
| `phpxe-desktop update [--version v0.2.0] [--force]` | Download the newest release, check it, replace the installed command. |

## How it works

```
dist/notes  =  [ phpxe-desktop launcher ][ zip: app/ + runtime/ (PHP) ][ length · sha256 · PHPXEAP1 ]
```

- The **launcher** (Rust, about 3 MB) is the same program as the `phpxe-desktop` tool. With an app appended it *is*
  that app.
- On start it unpacks the zip once into `~/.cache/<id>/versions/<hash>/` (a new version gets a new folder; old ones go
  when nothing uses them). A bundled PHP is unpacked apart, once for every app built with the same one, into
  `~/.cache/phpxe-desktop/runtimes/<id>/`: ten apps on the same PHP keep one ~80 MB copy, not ten. It starts **PHP's built-in server** on `127.0.0.1`, and opens a **native window with the OS
  webview** (WebKitGTK on Linux; WebView2 and WKWebView later) on the app's start page.
- Only the app's own windows get answers. The first page carries a token for this run, which becomes a cookie, and
  every other request without it gets a 403. The Host header must be the address itself.
- PHP runs the app's front controller (`entry`) for every request that isn't a file under `docroot`. PHP files and
  hidden files (`.env`, `.git/…`; `.well-known/` is allowed) are never served: those requests go to the entry.
- Files are served with an ETag and Last-Modified, so a page loaded again gets `304 Not Modified` instead of the whole
  file, and with byte ranges (`206`), so audio and video can seek.
- Files under `mounts` hold what people saved or downloaded, so HTML, SVG and XML from there are sent with
  `Content-Security-Policy: sandbox`: opened in a window, they can't run scripts as the app.
- The app keeps lasting things in `~/.local/share/<id>` and rebuildable things in `~/.cache/<id>`.
- A page that hangs or crashes comes back by itself: the window checks every 5 seconds that the page still answers
  (a trivial script), and when it hasn't for 15 seconds (a video decoder that locked up, a script that never returns),
  or its process crashed or ran out of memory, the page's process is restarted and the same address loaded again.
  The launcher prints why on its output. A process that ends three times within a minute is left stopped instead: the
  window says what happened, where the details are and which settings to try, with a link to load the page again (a
  video the computer's decoder can't take would otherwise crash the page again the moment it loads).
- An installed app's output (those notes, WebKit's and GStreamer's messages, a panic) is kept in
  `~/.cache/<id>/logs/launcher.log` whenever the app has no terminal (started from the menu, or by another app), turned
  over past 2 MB; its PHP writes `logs/php.log` beside it. Started from a terminal, the output stays there. When the
  window process itself crashes (a segmentation fault inside WebKit, a graphics driver or GStreamer), the launcher
  writes which signal and the stack (each frame's library) there before the process ends, so the log says whose
  code it was.
- Every app reads this computer's **settings for app windows** first thing (next section): graphics and video
  workarounds such as WebKit's DMA-BUF renderer, which is off by default where NVIDIA's own driver is loaded (it can
  leave a window black or frozen during video while the page keeps running).
- Closing the last window stops PHP. PHP also stops when the launcher dies (`PR_SET_PDEATHSIG`).
- A second start of an installed app (for example, opening a file from the file manager) goes to the running copy,
  which shows its window or opens the file.

## Settings for app windows

One file for every phpxe-desktop app on this computer: `~/.config/phpxe-desktop/settings.json` (or `$PHPXE_SETTINGS`).
**xe-control**, the control panel installed with phpxe-desktop, edits it; so does `phpxe-desktop settings`. An app reads
it when it starts (apps built with phpxe-desktop 0.5.3 or later: each app carries the launcher it was built with; 0.5.2 turns DMA-BUF off with NVIDIA's driver but has no settings file).

| Setting | Values | What it does |
|---|---|---|
| `dmabuf` | `auto` (default), `on`, `off` | WebKit's DMA-BUF renderer. auto = off where NVIDIA's own driver is loaded (black or frozen video windows); off = `WEBKIT_DISABLE_DMABUF_RENDERER=1`. |
| `compositing` | `auto`, `on`, `off` | off = `WEBKIT_DISABLE_COMPOSITING_MODE=1` (blank windows with some drivers and in virtual machines). |
| `hardwareVideo` | `auto`, `on`, `off` | off = GStreamer never picks the graphics card's video decoders (VA-API, NVDEC, V4L2): software decoding, when a decoder hangs. |
| `backend` | `""` (the desktop's), `x11`, `wayland` | `GDK_BACKEND`. |
| `env` | `{"NAME": "value"}` | More variables for app windows: only names starting `WEBKIT_ GST_ GDK_ GTK_ GSK_ LIBGL_ MESA_ __GL_ __NV_ __EGL_ LIBVA_ VDPAU_` (never the loader's, `PATH` or `PHPXE_*`: the file reaches every app). |

Your own environment always wins: a variable already set (a terminal's `WEBKIT_DISABLE_DMABUF_RENDERER=0 my-app`) is
never changed. The variables are for the window: the app's PHP, and the programs it starts, don't get them.

**Video.** WebKit plays through GStreamer, and the decoders come as plugins the distributions package apart:
`gstreamer1.0-plugins-good` (VP8/VP9, WebM and MP4 files), `gstreamer1.0-plugins-bad` (the H.264 and VP9 parsers,
subtitles: "GStreamer element vp9parse not found" on the output means it's missing) and `gstreamer1.0-libav` (H.264,
AAC); Fedora `gstreamer1-plugins-good gstreamer1-plugins-bad-free` (libav from RPM Fusion), Arch `gst-plugins-good
gst-plugins-bad gst-libav`, openSUSE `gstreamer-plugins-good gstreamer-plugins-bad` (libav from Packman). `install.sh`
installs them and `phpxe-desktop doctor` (and `info --json`'s `video`) says which are missing. A window that dies or
goes blank while a video plays is otherwise the computer's video decoder or graphics driver under WebKit: a page that
keeps stopping = the page's process, try `hardwareVideo off`; the whole window gone (a segmentation fault) = the
window process, try `dmabuf off`, then `settings env WEBKIT_GST_DISABLE_GL_SINK 1` (video drawn without GL), then
`compositing off`. The app's `~/.cache/<id>/logs/launcher.log` says what the process said, and whose code crashed.

```bash
phpxe-desktop settings                      # what's set, and what an app would set on this computer
phpxe-desktop settings set dmabuf off       # dmabuf | compositing | hardwareVideo: auto | on | off; backend: auto | x11 | wayland
phpxe-desktop settings env GST_DEBUG 2      # one of your own (no value = remove it)
phpxe-desktop settings reset
phpxe-desktop info --json                   # version, settings, PHP runtimes and installed apps' needs (what xe-control reads)
phpxe-desktop cache com.example.notes       # what an app keeps in ~/.cache/<id>, part by part (--json for programs)
phpxe-desktop cache com.example.notes --clear web,logs   # clear parts (not while the app runs)
phpxe-desktop stop com.example.notes        # end a running app: asked to quit, then ended (--force kills; --json for programs)
```

## An app

An app is a folder with a `phpxe-desktop.json`:

```json
{
    "id": "com.example.notes",
    "name": "Notes",
    "version": "1.0.0",
    "description": "Notes on your computer.",
    "docroot": "public",
    "entry": "public/index.php",
    "start": "/",
    "php": { "version": ">=8.2", "extensions": ["pdo_sqlite", "mbstring"], "ini": { "memory_limit": "256M" } },
    "window": { "width": 1100, "height": 760, "minWidth": 600, "minHeight": 400, "icon": "icon.png" },
    "env": { "NOTES_DB": "{data}/notes.sqlite" },
    "mounts": { "/uploads": "{data}/uploads" },
    "folders": ["{data}/uploads"],
    "build": { "mode": "bundled", "before": ["vendor/bin/phpxe build pages build --config=phpxe.json --format=php"], "exclude": ["tests/", "*.md"] },
    "dev": { "watch": ["pages", "components", "src", "public"], "run": ["vendor/bin/phpxe build pages build --config=phpxe.json --format=php"] },
    "install": { "prompt": true, "categories": ["Office"], "types": [{ "mime": "application/x-notes", "glob": "*.notes", "comment": "Notes file" }], "openUrl": "/open?path={path}" }
}
```

| Key | What it does |
|---|---|
| `id` | Reverse-DNS name. It names the data, cache and install folders and the menu entry. Keep it forever. |
| `name`, `version`, `description` | Shown in the menu, `--help`, `--version` and `app.info`. |
| `docroot` | The folder whose files are served as they are (default `public`). |
| `kind` | `window` (default: pages in the app's windows) or `console` (a terminal command: see "Console apps"). |
| `entry` | The front controller that every other request goes to (default `public/index.php`); for a console app, the script that runs. |
| `start` | The first page (default `/`). |
| `php.version` | A range: `>=8.2`, `^8.3`, `>=8.2 <8.5`, `^7.4 \|\| ^8.2`. |
| `php.extensions` | Extensions the app needs, checked before it starts and before a build bundles a PHP. |
| `php.ini` | php.ini settings, passed as `-d`. |
| `php.workers` | How many requests PHP answers at once (default 4). |
| `php.port` | A fixed port (default: one derived from the id, the same every run while it's free, so the window's localStorage stays). |
| `requires` | What else it needs, by version range: `phpxe-desktop` (the installed command, for apps that run it) and other apps by id, e.g. `{"phpxe-desktop": ">=0.5.6", "com.acidtumbleweed.xeagent": "^0.2"}`. See [What an app needs](#what-an-app-needs). |
| `window.*` | `title` (default: the page's `<title>`), `width`, `height`, `minWidth`, `minHeight`, `resizable`, `fullscreen`, `maximized`, `decorations`, `icon` (PNG or SVG), `background` (`#rrggbb` while loading), `contextMenu` (the browser's right-click menu; text fields always keep theirs), `thirdPartyCookies` (let other sites' frames inside the app keep cookies; WebKitGTK refuses them by default, and some embedded players need them to play), `backend` (`x11` or `wayland`: the display the app's windows prefer, falling back to the other; `x11` for apps that place their own windows, such as desktop widgets, which Wayland doesn't allow). |
| `env` | Environment for PHP. Values may use `{data}`, `{cache}`, `{app}`, `{home}`, `{downloads}`, `{version}` and `{hash}` (the package's hash; empty while developing). |
| `mounts` | URL prefixes served from folders outside the app, such as `{"/uploads": "{data}/uploads"}`. Only files inside them are served; HTML/SVG/XML from them can't run scripts (sandboxed). |
| `folders` | Folders to create before the app starts. |
| `singleInstance` | A second start goes to the running app (default `true`). |
| `background.*` | `tray` (an icon in the tray with Open and Quit; closing the last window leaves it running there), `keepRunning` (default: `tray`; without a tray, closing minimises instead), `autostart` (start at login without a window, from the install on; the person can switch it off), `onStart` (a path of the app, such as `/start`, that the launcher GETs once the server is up, with or without a window: for work that has to happen at every start, like opening desktop widgets), `timer` (`{"path": "/tick", "minutes": 30}`: a path the launcher GETs every 1 to 1440 minutes for as long as the app runs, window or not: checking for updates, a sync; needs phpxe-desktop 0.5.24 or newer). See [Background apps](#background-apps). |
| `localApi` | URL prefixes other programs of the same OS user may call, such as `["/v1/"]`. See [A local API](#a-local-api). |
| `offers` | What the app offers other apps, by their id: `{"com.acidtumbleweed.xewidget": {"widgets": [...]}}`. Copied as it is into installed.json when it's installed, so those apps can see it without starting this one (each reads its own entry; up to 64 KB). |
| `cache` | What the app keeps in its cache folder (`{cache}`), so people can choose what to clear (`phpxe-desktop cache`, xe-control's Clean up): `[{"path": "thumbs", "label": "Thumbnails", "about": "Made again when you open a folder", "keep": false}]`. `path` is inside the cache folder (not `versions`, `run`, `logs` or `webview`: phpxe-desktop names those itself), `label` up to 60 characters, `about` up to 300, `keep: true` = better kept (clearing costs people something). Up to 20; copied into installed.json. An app with `cache` needs phpxe-desktop 0.5.23 or newer to install. |
| `build.mode` | `bundled` (PHP inside the file), `fetched` (no PHP inside: the newest on the computer that fits, else the runtime it was built with, downloaded once; window apps) or `system` (this computer's PHP, from the runtime config); console apps also `script` (one PHP file). |
| `build.runtime` | The PHP to bundle: a runtime name, a folder, a `.tar.gz`, or a php binary. By default, the newest stored runtime that fits. |
| `build.before` | Commands run in the app folder before packaging. |
| `build.protect` | How the code is carried: `none` (default), `strip` or `pack`. See [Protecting the code](#protecting-the-code). |
| `build.exclude` | Left out of the package, gitignore-style: `tests/` is a folder anywhere, `*.md` a name anywhere, `docs/*.pdf` or `storage/**` a path from the root. `.git/`, `dist/`, `node_modules/` are always left out. |
| `dev.watch`, `dev.run`, `dev.ignore` | For `run`: what to watch (default: everything except `vendor/`, `build/`, `storage/` and the like), commands to run on a change, and what not to watch. |
| `install.*` | `prompt` (offer to install on the first run), `command` (the name in `~/.local/bin`), `categories`, `mimeTypes` (types it opens), `types` (its own types), `openUrl` (where a file it's asked to open goes: `{path}` is the file, URL-encoded; a running app shows it in its window, more than one at once in new ones), `afterInstall` and `beforeUninstall` (PHP scripts in the app, run with its environment and `PHPXE_HOOK`). |

## Building

```bash
phpxe-desktop build [folder] [--mode bundled|fetched|system] [--runtime <php>] [-o <file>] [--skip-before]
                     [--protect none|strip|pack] [--sign [<key file>|env]]
phpxe-desktop inspect dist/notes
```

### Launcher fixes reach built apps

A built file carries the launcher it was built with. When it starts, it asks the installed `phpxe-desktop` command
(`~/.local/bin`, then `/usr/local/bin`) what it is, and when that one is **newer and compatible** (`^` the file's
launcher version: the same minor while 0.x, the same major from 1.0) it runs the app through it instead, so launcher
fixes reach every installed app with `phpxe-desktop update`, without a new release of each app. The app, its PHP and
its data are the same either way; only the launcher changes.

It never hands over to a command someone else could have changed (it must belong to you or root and not be writable
by group or others), never to a console launcher, and never twice. `PHPXE_NO_HANDOVER=1` keeps the file's own
launcher. Console apps always use their own. A command older than this feature doesn't answer, so nothing changes
with it.

### Bundled: PHP inside the file (the usual choice)

The file runs on any computer, whatever PHP it has or doesn't have. The PHP it carries comes from a **runtime**:

```bash
phpxe-desktop runtime pack /usr/bin/php8.3      # from an installed PHP: its extensions and libraries
phpxe-desktop runtime fetch 8.4                 # the newest static PHP 8.4 of the runtimes index
phpxe-desktop runtime import php-8.3-static-linux-x86_64.tar.gz      # … or one you built
phpxe-desktop runtime list
```

- **Static runtimes** are one self-contained binary with the extensions compiled in, built with
  [static-php-cli](https://github.com/crazywhalecc/static-php-cli) by the public
  [phpxe-runtimes](https://github.com/acidtumbleweed/phpxe-runtimes) repository, which publishes each new PHP
  release on its own (its `index.json` lists them; a published runtime is never replaced). They run on every Linux
  and are the right choice for apps you hand out.
- **Packed runtimes** are made from a PHP installed here. `runtime pack` copies the binary, the extensions its ini
  files load (in order), and every shared library they need except glibc's. They run on this distribution and newer
  ones, which is quick for your own machines and for testing.

A build checks that the runtime fits the app's `php.version` and `php.extensions` before it writes anything.

### Fetched: PHP shared between apps, downloaded only when needed

The file carries no PHP (a few MB instead of ~30–80), only a **pin**: the runtime of the
[runtimes index](https://github.com/acidtumbleweed/phpxe-runtimes) it was built and tested with (`fetch.json`: its
name, PHP version, extensions, URL and sha256). When it starts it uses the **newest PHP on the computer that fits**
`php.version` and `php.extensions`: one another app brought (bundled ones are shared too), one downloaded for another
fetched app, or one of yours in `runtime list`. Only when none fits does it download its pinned runtime, once, checked
against the sha256, into the shared `~/.cache/phpxe-desktop/runtimes/`, where every app that fits it finds it.

```bash
phpxe-desktop build --mode fetched                          # the newest runtime in the index that fits the app
phpxe-desktop build --mode fetched --runtime php-8.4.28-b1  # … or that one
dist/notes --prefetch                                       # get its PHP ready now (stores do this after a download)
```

The build downloads the pinned runtime too (to check it and to protect the code with it). `PHPXE_RUNTIMES_INDEX` points
at another index (a URL or a file). Uninstalling never downloads. `inspect` shows the pin; `info --json` shows `mode:
fetched` with the PHP it would use now.

### System: this computer's PHP

The file stays small (the launcher plus the app) and uses the PHP installed where it runs. Which PHP that is gets set
**once per computer, not per app**:

```bash
phpxe-desktop runtime add /usr/bin/php8.3              # ~/.config/phpxe-desktop/runtimes.json
sudo phpxe-desktop runtime add /usr/bin/php8.3 --system  # /etc/phpxe-desktop/runtimes.json (everyone)
phpxe-desktop runtime detect                           # adds every PHP found in the usual places
phpxe-desktop runtime default php8.3
```

```json
{
    "default": "php8.3",
    "runtimes": {
        "php8.3": { "php": "/usr/bin/php8.3" },
        "php8.4": { "php": "/opt/php84/bin/php", "ini": "/opt/php84/php.ini", "args": ["-d", "memory_limit=1G"] }
    }
}
```

Each app gets the default runtime when it fits, and otherwise the newest runtime that fits. The user's file is read
over the system's, and `$PHPXE_RUNTIMES` replaces both. With no config at all, `php` on the PATH is used. When nothing
fits, the app says what it needs and how to add it.

### Protecting the code

Anything that runs on someone's computer can be read by them in the end: these make that take effort, and make sure
what people run is what you built.

| `build.protect` | What the file carries |
|---|---|
| `none` | The app's files as they are. When the app starts they're unpacked into `~/.cache/<id>/versions/<hash>/`. |
| `strip` | Every PHP file without comments and layout (`php -w`): the same code, much less readable. Error messages then point at line 1. |
| `pack` | Stripped, and every file (PHP, templates, CSS, images…) in one gzip-compressed phar, `app/app.phar`, which PHP runs in place: no source files are ever written to disk. Only `phpxe-desktop.json` and the icon stay beside it. |

`pack` builds the phar with the PHP the app is built for (the bundled runtime, or this computer's for `--mode
system`), which needs the `phar` extension, and adds `phar` (and `zlib`) to the packaged app's `php.extensions`, so
a PHP without them is refused at start like any other missing extension. Code inside a phar has a few rules:

- `realpath()`, `chdir()` and `glob()` don't work on paths inside it (`is_file()`, `file_get_contents()`,
  `scandir()`, `require` do). Use them only on the user's files, not the app's own.
- The app's folder (`PHPXE_APP_ROOT`, `{app}`) is `phar://…/app.phar`, so it can't be written to (it never could be).
- PHP can't start a script inside a phar by name: install hooks are `require`d (done for you); an app that runs its
  own scripts with `php <file>` should run `php -r 'require $argv[1];' <file>` instead, or stay `none`/`strip`.

The router serves a packed app's static files straight from the phar, and opcache caches its PHP as usual.

Shipping compiled opcache files instead of source isn't offered: opcache doesn't store phar files in its file cache,
and its cached files carry the folder they were compiled in, which differs on every computer.

### Signing

A signature lets whoever installs the file check that it's yours and hasn't been changed (xe-market does, and
remembers each app's key, so an update signed by someone else is refused).

```bash
phpxe-desktop key new                      # ~/.config/phpxe-desktop/signing.key (+ .pub): keep the key secret
phpxe-desktop build --sign                 # dist/<name> + dist/<name>.sig (your key, or --sign <key file>)
phpxe-desktop sign dist/notes              # sign a file you already built (--key <file>, or env)
phpxe-desktop verify dist/notes --public <hex>
```

The `.sig` is four lines: `phpxe-desktop signature v1`, `key <public key>`, `sha256 <the file's hash>` and `sig
<Ed25519 signature of "phpxe-desktop signature v1\n<sha256>\n">`, all hex, so any language can check it (PHP:
`sodium_crypto_sign_verify_detached`). In CI put the key (the hex in the key file) in a secret and pass it as
`PHPXE_SIGNING_KEY` (a bare `--sign` uses it when it's set, or say `--sign env`). Publish the public key where people get your app (a marketplace listing, the
README). [xe-market](https://github.com/acidtumbleweed/xe-market) installs only signed apps and pins each one's key.
A lost key can't sign updates that people's installs will accept, so back it up.

### A backup key

Make a second key once and keep it offline (a USB stick, a password manager), never in CI:

```bash
phpxe-desktop key new ~/backup.key        # then move backup.key somewhere safe; publish backup.pub
```

List both public keys where your app is published (xe-market listings take `"keys": [main, backup]`); installs remember
both. If the main key is ever lost or leaked, make a new main key and let the backup vouch for it:

```bash
phpxe-desktop key new ~/.config/phpxe-desktop/signing.key      # the new main key (move the old file away first)
phpxe-desktop key endorse <the new public key> /media/usb/backup.key >> ~/.config/phpxe-desktop/signing.key.endorsements
```

Every `.sig` made with the new key then carries an `endorsed-by <backup key> <signature>` line (in CI, put the line in
`PHPXE_SIGNING_ENDORSEMENTS`, a repository *variable*: it isn't secret), so installs that trust the backup accept the
new key without asking anyone. `phpxe-desktop verify <file> --public <backup key>` accepts it too. Update your listings to
the new main key and the backup.

## Console apps

`"kind": "console"` makes a command for the terminal instead of a window app (`phpxe-desktop new <folder> --template
console`). Its `entry` runs with the command's arguments (`$argv[0]` = the command), the terminal's stdin/stdout and
its exit code: no server, no windows, no `Desktop` bridge (`PHPXE_CONSOLE=1`; `PHPXE_DATA`, `PHPXE_CACHE` and the
manifest's `env`, `folders` and `mounts` work as usual). `phpxe-desktop run [folder] -- <arguments>` runs it here.

- **bundled / system**: `build` puts the *console launcher* in front of it: phpxe-desktop built without its window
  parts (`cargo build --no-default-features`, about 2 MB, needs only libc: no GTK or WebKit, so it runs on servers).
  Releases carry it as `phpxe-desktop-console-linux-<arch>`; `build` downloads the one of its own version (checked
  against its .sha256, kept in ~/.cache/phpxe-desktop/launchers), or uses `$PHPXE_CONSOLE_LAUNCHER`, or itself when it
  is one. Protect, sign and verify work the same.
- **script**: one PHP file (`#!/usr/bin/env php`, then the app as a zip of stored entries, then the usual trailer)
  run by the computer's own `php` (8.0+ to start; the manifest's `php` is checked). It unpacks once to
  ~/.cache/<id>/versions like the launcher (no zip extension needed). Small, but needs PHP where it runs.

All the file's own options start with `--phpxe-` (`--phpxe-install [--phpxe-system]`, `--phpxe-uninstall
[--phpxe-purge]`, `--phpxe-where`, `--phpxe-version`, `--phpxe-help`): every other argument, `--help` included, is
the app's. Installing adds only the command (no menu entry or icon); installed.json says `"kind": "console"` and the
`command`.

## Installing

A built file installs itself, so there's nothing else to make:

```bash
./notes --install            # for you: ~/.local/share/phpxe-desktop/apps/<id>/, ~/.local/bin/<command>,
                             # a menu entry, its icon, its file types
sudo ./notes --install --system   # for everyone: /opt/phpxe-desktop/<id>/, /usr/local/{bin,share}
./notes --uninstall          # removes exactly what the install added + the copies it ran from (its data stays)
./notes --uninstall --purge  # … and its data and cache
./notes --where              # where it keeps things
./notes --background         # start as at login (background apps: in the tray)
./notes --page='/#/note/42'  # open at a page of the app (a running copy's window goes there)
./notes --profile=work       # a separate instance called "work": its own windows, web storage and settings
```

With `install.prompt` the first run offers to install it (once). Installing again, from a newer file, updates it.

`--page` (or `--phpxe-page`) is how another program opens an app at something it showed, such as xe-widget opening the
video a widget's slide is about. It takes only a path of the app itself (`/…`: never another host, no spaces or
backslashes); the first start opens that page, and a second start sends the running app's main window there and brings
it forward. A `#fragment` is kept, so hash-routed pages work (the window gets a `hashchange`). Apps built before
0.5.12 ignore it and simply open.

An app's windows stay on the app: a link or script that goes to another site opens it in the person's browser instead,
and a server redirect to another site (an open redirect, say) is stopped, so neither `--page` nor a widget can land the
window on someone else's page. Windows opened with `browser: true` are for another site and are left alone. Still,
`--page` lets another program open any page of your app while it's signed in, so a page should never change anything
just by being opened: do changes with POST and a CSRF token.

`--profile=<name>` (or `--phpxe-profile`) runs the app as a separate instance: its own control socket and port (a
second start with the same profile goes to the running one), its own web storage (cookies, logins, caches: all of it
in `{data}/profiles/<name>/webview`, so it can be measured or removed on its own), its windows' WM class
`<id>.<name>` (a menu entry of its own with that `StartupWMClass` gets its own place in the dock), and the window icon
from `{data}/profiles/<name>/icon.png` when the app has put one there. PHP sees `Desktop::Profile()` and
`Desktop::ProfileDir()` (`PHPXE_PROFILE`, `PHPXE_PROFILE_DIR`), pages `phpxe.app.info().profile`. A name is letters,
digits, `-` and `_` (up to 64; anything else is ignored). This is how an app that wraps web sites runs one copy of
itself per site, each looking like an app of its own, while the plain app (no profile) manages them: it starts
`Desktop::AppFile()` (its own file, `PHPXE_APP_FILE`; `app.info` `file`) with `--profile=<name>`.

### What an app needs

phpxe and the app's other packages are inside its file (its `vendor/`), and a bundled app carries its PHP. What can be
missing is outside it, so the manifest says so (`requires` is read from phpxe-desktop 0.5.7 on: an older one refuses
the key, so build such an app with 0.5.7 or newer):

- `php.version` / `php.extensions`: the PHP a `system` app runs with (a bundled one is checked at build time).
- `requires["phpxe-desktop"]`: the installed `phpxe-desktop` command, for apps that run it (xe-developer, xe-control).
  The app's own launcher is the one it was built with; this is about the command on the `PATH`. When the shared
  command doesn't fit but a version kept side by side does (`~/.local/share/phpxe-desktop/versions/<version>/phpxe-desktop`,
  put there by xe-market with `phpxe-desktop update --version v<x> --keep`, removed with `update --forget <x>`), the app runs with that copy first on its `PATH` (and in `PHPXE_DESKTOP_COMMAND`), so every
  app gets a version it was made for. `info --json` lists them (`commands`: `shared`, `stored`). The phpxe library
  needs nothing: each app carries its own copy in its file.
- `requires["<app id>"]`: another app it talks to (its local API, its files), e.g. xe-agent.

`doctor` lists them for an app folder with what's installed, and an app's start prints a note for each one that isn't
met (it still starts). `installed.json` keeps the app's `name`, `requires` and `offers`, so a store sees what installed apps need
without opening them. Stores fetch them: xe-market installs or updates the apps and the command a new app or version
needs before it, refuses a version whose needs clash with another installed app's, and warns before removing an app
others need. `info --json` lists every installed app with its needs checked here (`apps`: `needs` = each requirement
with the version installed, `php` = bundled, fetched (`using` = the PHP it would take now, `pinned` = its own), or for a system app the PHP it would get or why none fits and the
extensions the nearest PHP lacks); xe-control shows them with what to do about each.

## Background apps

An app that has to keep running (a local server other apps use, a sync, a watcher) says so in its manifest:

```json
"background": {"tray": true, "autostart": true}
```

- **Tray**: an icon (the app's own) in the system tray with *Open* and *Quit*; clicking it opens the window. Closing the
  last window leaves the app running there. It's a StatusNotifierItem, which KDE, most other desktops and GNOME with
  the AppIndicator extension show. Where nothing shows tray icons, the window opens as usual and closing it minimises
  it instead (`keepRunning`), so the app still keeps running. The panel's watcher can go away while the app runs
  (GNOME unloads the AppIndicator extension on the lock screen; a shell or panel restart): the app stays on, the icon
  comes back with the watcher, and starting the app again shows its window meanwhile. Needs phpxe-desktop 0.5.25 or
  newer; before that the app ended with the watcher. `PHPXE_NO_TRAY=1` turns the tray off.
- **Autostart**: installing writes `~/.config/autostart/<id>.desktop`, which starts the app at login with
  `--background` (no window where there's a tray, else a minimised one). The panel often starts after the apps at login:
  the icon appears whenever it does, and the app waits up to 30 seconds for it before opening its window minimised.
  Windows the app opens by itself at start (desktop widgets) work before any main window has opened. Uninstalling removes it. The person's choice
  wins: `phpxe.app.autostart(false)` / `Desktop::Autostart(false)` keeps the file with `Hidden=true`, and a later install
  leaves it alone.
- `phpxe.tray.set({tooltip, attention})` / `Desktop::SetTray($tooltip, $attention)` changes the icon's tooltip and
  marks it as needing attention.
- **Staying on is optional**: `"background": {"tray": true, "keepRunning": false}` shows the icon but ends with the last
  window, and `phpxe.app.keepRunning(true)` / `Desktop::KeepRunning(true)` turns staying on for this run (the app's own
  setting; ask from `onStart` at every start, with `Autostart()` for starting at login). `null` = the manifest's again.
- **Timer**: `"timer": {"path": "/tick", "minutes": 30}` GETs that path every half hour while the app runs (the first
  after 30 minutes: use `onStart` for one at start), with the run's token, window or not. What it answers is ignored.

## A local API

`"localApi": ["/v1/"]` lets other programs **of the same OS user** call those paths of the running app, and nothing
else: no sign-in, never the network.

- At start the app writes `$XDG_RUNTIME_DIR/phpxe-desktop/services/<id>.json` (else `/tmp/phpxe-desktop-<uid>/services`;
  the folder is 0700, the file 0600). It holds the address, the paths and a secret made for this run, and is removed
  when the app ends.
- A request to those paths must carry `X-Phpxe-Secret`. The secret header is removed before PHP sees it.
- Requests with an `Origin` header (web pages in a browser) are refused, and so is every other path.
- In the app, `$_SERVER['PHPXE_LOCAL_API'] === '1'` (`LocalApi::IsLocalCall()`) marks such a request.

From another PHP program, `Phpxe\Desktop\LocalApi` finds the app and sends the secret:

```php
use Phpxe\Desktop\LocalApi;

$agent = LocalApi::Find('dev.xe.agent');        // null when it isn't running
$reply = $agent?->Post('/v1/chat', [...], ["X-My-App-Key: $key"]);   // extra headers of your own
foreach (LocalApi::Running() as $app) echo "$app->name $app->url\n";
```

Any other language reads the same JSON file and sends the header.

## The OS from PHP

`Phpxe\Desktop\Desktop` is always loaded in a desktop app. It is also the composer package
`acidtumbleweed/phpxe-desktop`, so the same code runs in a browser, where `IsDesktop()` is false.

```php
use Phpxe\Desktop\Desktop;

if (Desktop::IsDesktop()) {
    $db = Desktop::DataDir() . '/notes.sqlite';             // ~/.local/share/<id>/notes.sqlite
    $file = Desktop::OpenFile(['filters' => [['name' => 'Text', 'extensions' => ['txt', 'md']]]]);
    $path = Desktop::SaveFile(['name' => 'export.txt']);    // null when cancelled
    Desktop::Notify('Exported', basename($path));
    Desktop::OpenWindow('/notes/3', ['width' => 600, 'height' => 500]);
    Desktop::Emit('saved', ['id' => 3]);                    // to the pages: phpxe.on('saved', …)
}
```

| Method | |
|---|---|
| `IsDesktop()`, `IsDev()`, `Id()`, `Args()` | Where it's running and what it was started with. |
| `Profile()`, `ProfileDir()` | The profile this run is (`--profile=<name>`, see [Installing](#installing)) and its folder, or null. |
| `AppFile()` | The app's own file (`PHPXE_APP_FILE`), so it can start another copy of itself (`--profile=…`); null in `run`. |
| `DataDir($sub)`, `CacheDir($sub)`, `AppDir()` | Its folders (created when asked for). |
| `OpenWindow($url, $opts)`, `CloseWindow($label)`, `SetTitle($title, $label)`, `Windows()` | Windows. |
| `Emit($name, $data, $label)` | An event for the pages. |
| `OpenFile`, `OpenFiles`, `OpenFolder`, `SaveFile`, `Message` | Dialogs (they wait for the answer). |
| `Notify`, `GetClipboard`, `SetClipboard`, `OpenExternal` | Notifications, the clipboard, the browser or the file's own app. |
| `Autostart($on)`, `KeepRunning($on)`, `SetTray($tooltip, $attention)` | Starting at login, the tray icon (see [Background apps](#background-apps)). |
| `Call($command, $args)`, `Quit()` | Any launcher command. |

PHP is the app's way to the file system and the network, as on any server: `file_get_contents`, PDO, curl and so on
work, with the user's own rights.

## The OS from JavaScript

`window.phpxe` is defined on the app's own pages only. Every call returns a promise. Frames inside a page (an
`<iframe>` of another site, a sandboxed preview) don't get it: each window's bridge carries a secret for that window,
and a message without it is ignored.

```js
await phpxe.app.info();                         // {id, name, version, data, cache, …}
await phpxe.window.open('/about', {width: 500, height: 400, label: 'about'});
await phpxe.window.setTitle('Untitled — Notes');
await phpxe.window.maximize(); await phpxe.window.fullscreen(true); await phpxe.window.close();
await phpxe.dialog.open({multiple: true, filters: [{name: 'Images', extensions: ['png', 'jpg']}]});  // paths
await phpxe.dialog.save({name: 'notes.txt'});   // a path or null
await phpxe.dialog.message('Delete it?', {buttons: 'yesno', kind: 'warning'});  // true/false
await phpxe.notify('Done', 'Everything is saved.');
await phpxe.clipboard.write('text'); await phpxe.clipboard.read();
await phpxe.app.autostart(); await phpxe.app.autostart(false);  // starts at login? / switch it
await phpxe.app.keepRunning(true);  // stay in the tray when the last window closes (this run; null = the manifest's)
await phpxe.tray.set({tooltip: '3 requests today', attention: true});
await phpxe.shell.open('https://example.com');  // the browser (pages open web addresses only; files from PHP)
await phpxe.window.bounds();                    // {x, y, width, height} on the screen
await phpxe.window.move(40, 60); await phpxe.window.setLayer('below');  // normal | below | above
phpxe.on('saved', (data) => …);                 // events from Desktop::Emit or phpxe.emit
phpxe.on('window.moved', ({x, y}) => …);        // this window was moved (by the person or by move())
await phpxe.window.open('/tabs', {bar: 36, shortcuts: ['ctrl+t', 'ctrl+w']});  // a bar over views (tabs), see below
const v = await phpxe.view.open('https://example.com/', {label: 'tabs'});      // a view in that window
```

Every `window.*` call acts on the window that asks, or on another one given its `label` in the options.

### Desktop widgets

A window can sit on the desktop like an OS widget: `phpxe.window.open(url, {desktop: true, …})` (or
`Desktop::OpenWindow($url, [...])` from PHP). `desktop` stands for all of these, and each can also be asked for alone:

| Option | `desktop: true` | |
|---|---|---|
| `frameless` | yes | No title bar or borders. |
| `transparent` | yes | What the page leaves see-through shows the desktop (with a compositor; without one it's black). |
| `layer` | `below` | `normal`, `below` (under other windows) or `above`. |
| `allWorkspaces` | yes | On every workspace. |
| `skipTaskbar` | yes | Not in the taskbar or the window switcher. |
| `focus` | no | Doesn't take the keyboard when it opens. |
| `resizable` | — | A desktop window takes the size it's given (`width`, `height`, `window.setSize`), never the manifest's `minWidth`/`minHeight`. |
| `x`, `y` | | Where its top left corner goes (logical pixels). |

A frameless window has no title bar to drag, so the page offers a handle: call `phpxe.window.drag()` on its
`mousedown` and the window follows the pointer while the button is held. `window.moved` tells the page where it ended
up, to keep it for the next start. `window.list` marks desktop windows (`desktop: true`), and showing the app (the tray's
Open, a second start, `app.activate`) shows its own window, never one of them. Windows on Wayland can't be placed or
kept below others, so an app with desktop windows sets `window.backend` to `x11` (XWayland). xe-widget
is built this way.

### Browser windows

`phpxe.window.open('http://127.0.0.1:8123/', {browser: true, label: 'site'})` shows another site in a window of the
app: a web project's own server while it's being made (xe-developer's Preview), a local tool's page. Only http(s)
addresses; without `browser`, a window only shows the app's own pages. The page gets no `window.phpxe` and can't call
the app (the bridge runs only on the app's own origin, and only with its window's key); its title becomes the window's,
the right-click menu and the inspector are the browser's own, and `window.list` marks it `browser: true`. Showing the
app never brings one forward. `window.reload` / `window.focus` / `window.close` with its `label` work on it as usual.

### Views: tabs under a bar

An app that shows other sites as a browser does (a web site wrapped as an app, a tab strip over a site) opens a window
with a **bar**: `phpxe.window.open('/tabs', {bar: 36})`. The app's page then takes the top 36 pixels of the window,
and **views** fill the rest: web pages of any site, each a tab, one shown at a time. The page is the tab strip, the
address bar, whatever the app wants; the views are the sites.

```js
const v = await phpxe.view.open('https://example.com/');          // a new view, shown ({show: false}: behind)
await phpxe.view.show(v); await phpxe.view.close(v);
await phpxe.view.load(v, 'https://example.com/about'); await phpxe.view.back(v); await phpxe.view.forward(v);
await phpxe.view.reload(v); await phpxe.view.stop(v); await phpxe.view.zoom(v, 1.25);
await phpxe.view.list();        // [{view, window, url, title, loading, progress, canGoBack, canGoForward, shown}]
await phpxe.view.move(v, 'other');   // to another window with a bar (its tab now)
await phpxe.window.setBar(0);        // the bar's height (0 hides it); on a window opened without one, gives it a bar and views
phpxe.on('view.title', ({view, title}) => …);
phpxe.on('view.url', ({view, url, canGoBack, canGoForward}) => …);
phpxe.on('view.loading', ({view, loading, progress}) => …);
phpxe.on('view.icon', ({view, icon}) => …);           // the page's icon (an address), when it has one
phpxe.on('view.fullscreen', ({view, on}) => …);       // a video gone full screen: the bar is hidden meanwhile
phpxe.on('view.closed', ({view}) => …);               // the page closed itself (window.close())
phpxe.on('view.newWindow', ({view, url, new: n, kind}) => …);  // see below
```

A view's page gets no `window.phpxe` (it's another site) and keeps its own right-click menu; its downloads go to
Downloads with a notification, like a window's; the side buttons of a mouse go back and forward; a page that hangs or
crashes is restarted like an app page. `view.*` calls name the view (`view.open` takes the window's `label` in its
options, else the caller's); `view.list` without a `label` lists every window's.

**New windows.** When a page asks for a window (`window.open`, `target="_blank"`, a middle or Ctrl click on a link),
the launcher makes a view for it, hidden, and tells the bar page `view.newWindow` with the view that asked (`view`),
the address (`url`), the new view (`new`) and how it was asked for (`kind`: `popup` = the page's own `window.open` or
`target="_blank"`, `link` = a middle or Ctrl click, which a browser would open in the background). The page decides: `view.show(new)` makes it a tab here,
`view.move(new, label)` puts it in another window (one it opened with a bar first), `view.close(new)` drops it (and
opens the address some other way, say in another app). A view opened by a page through `window.open` is related to
it, so a sign-in pop-up still reaches the page that opened it (`window.opener`, `postMessage`) and can close itself.

**Shortcuts.** A window opened with `shortcuts: ['ctrl+t', 'ctrl+w', 'ctrl+tab', 'ctrl+shift+tab', 'ctrl+l',
'alt+left', 'f5']` hears those key combinations wherever the keyboard is in the window, a view's page included, as
`window.shortcut` (`{key: 'ctrl+t'}`), and the page never gets them; `window.setShortcuts([...])` replaces the list
(the way a window the launcher opened, the app's first, gets its shortcuts, after `setBar`). Modifiers `ctrl`, `shift`, `alt`, `super`; keys
are letters, digits, `f1`–`f24`, `tab`, `left`/`right`/`up`/`down`, `enter`, `escape`, `space`, `backspace`,
`delete`, `home`/`end`, `pageup`/`pagedown`, `plus`/`minus`/`equal`, and a few punctuation names.

The windows behave like an app's:

- Links to other sites open in the browser.
- `target="_blank"` and `window.open` on the app's own address open another app window.
- Downloads are saved to Downloads, with a notification.
- There's no browser right-click menu (text fields keep theirs).
- `<html>` gets the class `phpxe-desktop`.
- While developing, F5 reloads and F12 opens the inspector.

## xepress as a desktop app

[`examples/xepress`](examples/xepress) is xepress with a manifest. Its storage, uploads and compiled themes live in
the app's data folder (`XEPRESS_STORAGE`, `XEPRESS_UPLOADS`, `XEPRESS_BUILD`). It rebuilds them when the package
changes (`XEPRESS_SOURCE={hash}`), and updates come as new files instead of the in-app updater
(`XEPRESS_UPDATES=0`).

```bash
examples/xepress/prepare.sh
phpxe-desktop run examples/xepress/app
phpxe-desktop build examples/xepress/app
```

## Building phpxe-desktop

```bash
sudo apt install libwebkit2gtk-4.1-dev libgtk-3-dev libxdo-dev libssl-dev build-essential
cd launcher && cargo build --release      # target/release/phpxe-desktop
cargo test                               # unit tests
tests/e2e.sh launcher/target/release/phpxe-desktop   # end to end under Xvfb (xvfb, dbus-x11, php)
```

To run apps, a computer needs WebKitGTK 4.1 (`libwebkit2gtk-4.1-0`, already on Ubuntu desktops). `phpxe-desktop
doctor` checks it all.

## Layout

| Path | |
|---|---|
| `launcher/src/main.rs` | App or tool: a payload at the end of its own file decides. |
| `launcher/src/cli.rs` | `new`, `run` (watch + reload), `build`, `inspect`, `runtime`, `doctor`, `info`. |
| `launcher/src/settings.rs` | Settings for app windows (settings.json): applied first thing in every app, `settings`. |
| `launcher/src/manifest.rs` | `phpxe-desktop.json` and the app's places (`{data}` …). |
| `launcher/src/payload.rs` | The single file: trailer, unpacking into the cache by hash. |
| `launcher/src/package.rs`, `assets/protect.php` | Building: excludes, the zip, which runtime to bundle, strip/pack. |
| `launcher/src/sign.rs` | Signing keys, `.sig` files, verifying. |
| `launcher/src/runtime.rs`, `pack.rs`, `version.rs` | Bundled and system PHPs, the runtime config, packing, version ranges. |
| `launcher/src/server.rs`, `assets/router.php` | PHP's server, the token, mounts, the front controller. |
| `launcher/src/app.rs`, `assets/bridge.js` | Windows, `window.phpxe`, the control socket for PHP, dialogs, notifications, clipboard. |
| `launcher/src/install.rs` | `--install` / `--uninstall`. |
| `launcher/src/tray.rs`, `autostart.rs` | The tray icon (StatusNotifierItem + dbusmenu over gio), starting at login. |
| `php/src/Desktop.php`, `LocalApi.php` | The PHP library (composer `acidtumbleweed/phpxe-desktop`); calling another app's local API. |
| `examples/hello` | The template (`new`), a phpxe app. |
| `examples/todo` | The guide's tutorial app: a to-do list (SQLite, forms, dialogs, a file save). |
| `examples/xepress` | xepress as a desktop app. |
| `guide/` | The guide as an xepress content pack (`guide/README.md` says how to import it). |
| `tests/e2e.sh`, `tests/e2e/app` | End-to-end tests. |
