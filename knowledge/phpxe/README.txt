# phpxe

**phpxe** (PHP Executable) compiles HTML templates with components into *assemblies*: flat, precompiled instruction
lists that a tiny runtime executes in order. All the guesswork (what is markup, what is dynamic, which component is
which) happens once at build time, so a request just runs straight through the instructions.

phpxe is the successor to [Jetson](https://github.com/acidtumbleweed/Jetson). The full history is preserved here; see
[docs/ANALYSIS.md](docs/ANALYSIS.md) for a review of Jetson and what changed.

- [Packages](#packages)
- [Quick start](#quick-start)
- [Example blog](examples/blog): a complete site built from components, with instructions for running it on a server
- [Syntax by example](#syntax-by-example): variables, indexing, escaping, conditionals, conditional classes, loops
- [Components by example](#components-by-example): attributes, children, slots, `{...rest}`, component classes
- [Parser by example](#parser-by-example)
- [Compiler by example](#compiler-by-example): in memory, errors, building a site, custom elements
- [Plugins](#plugins): component libraries from Composer, e.g. Bulma
- [Assembly by example](#assembly-by-example): loading, rendering, errors, deploying
- [Reference](#reference)

## Packages

phpxe is three Composer libraries, developed together in this repository:

| Package | Path | Depends on | Deploy it? |
|---|---|---|---|
| `acidtumbleweed/phpxe-assembly` | [packages/assembly](packages/assembly) | nothing | **Yes**: the runtime |
| `acidtumbleweed/phpxe-parser` | [packages/parser](packages/parser) | nothing | No |
| `acidtumbleweed/phpxe-compiler` | [packages/compiler](packages/compiler) | assembly, parser | No (unless you want on-server compiling) |

Until the libraries are published on Packagist, install all of phpxe (the three libraries and the Bulma plugin)
straight from this repository:

```json
{
    "repositories": [{ "type": "vcs", "url": "https://github.com/acidtumbleweed/phpxe" }],
    "require": { "acidtumbleweed/phpxe": "dev-main" }
}
```

Once published separately, a site requires `phpxe-assembly` and has `phpxe-compiler` in `require-dev`. You build locally and deploy with
`composer install --no-dev`, so production can execute assemblies but cannot compile them.
[examples/site](examples/site) is a minimal version of that workflow, [examples/blog](examples/blog) is a complete
blog built from components, and [examples/bulma](examples/bulma) is a site built with the Bulma plugin.

```
 your .html ──► Parser ──► nodes ──► Compiler ──► Assembly ──► export (build/*.php|*.pxe)
                                                                     │
                     production (phpxe-assembly only): AssemblyLoader ──► Context ──► HTML
```

## Quick start

```php
use Acidtumbleweed\Phpxe\Compiler\Compiler;

$assembly = (new Compiler())->Compile('<h1>Hello, {name}!</h1>');   // compile once...

echo $assembly->CreateContext()->Set('name', 'Ann')->Render();       // ...run as often as you like
```

```html
<h1>Hello, Ann!</h1>
```

Every example below was run against phpxe; the outputs are real (blank lines left by template indentation are
trimmed for readability).

---

## Syntax by example

### Variables

Set variables from PHP with `Set()`, then use `{name}` in text or inside attribute values.

```html
<h1>Hello, {name}!</h1>
<a href="/users/{id}">Profile</a>
```

```php
$ctx->Set('name', 'Ann')->Set('id', 42);
```

```html
<h1>Hello, Ann!</h1>
<a href="/users/42">Profile</a>
```

### Indexing with `[]`

`[key]` reaches into arrays, objects and `ArrayAccess` objects, as deep as you need.

```html
<p>{user[name]} lives in {user[address][city]}.</p>
<p>First tag: {user[tags][0]}</p>
```

```php
$ctx->Set('user', ['name' => 'Ann', 'address' => ['city' => 'Phoenix'], 'tags' => ['admin', 'editor']]);
```

```html
<p>Ann lives in Phoenix.</p>
<p>First tag: admin</p>
```

### Optional variables with `?`

An undefined variable is an error (so typos don't silently render blank). Add `?` when a value is optional
(`{user[name]?}`, or `{user?[name]}`: the same).

```html
<p class="note {extra?}">{subtitle?}</p>
```

```html
<p class="note "></p>
```

When an application always provides a variable on some pages and not on others, it can declare a **default** once
instead: `"defaults": { "comments": "" }` in phpxe.json (or `CompilerConfiguration::SetDefaults()`). An unset
`{comments}` then renders as `""` everywhere, with no `?`, while every undeclared name stays strict. Defaults are
compiled into the templates, so they cost nothing when the page runs.

### Escaping

Every value is HTML-escaped. Wrap markup you trust in an `HtmlVariable` to output it as-is.

```html
<p title="{comment}">{comment}</p>
<div>{bio}</div>
```

```php
$ctx->Set('comment', '<script>alert("hi")</script>')
    ->Set('bio', new HtmlVariable('<em>Trusted</em> markup'));
```

```html
<p title="&lt;script&gt;alert(&quot;hi&quot;)&lt;/script&gt;">&lt;script&gt;alert(&quot;hi&quot;)&lt;/script&gt;</p>
<div><em>Trusted</em> markup</div>
```

**URLs from variables are checked.** In `href`, `src`, `action`, `formaction`, `poster`, `cite`, `ping`,
`xlink:href` and the like, a value that comes (even partly) from a variable must be a relative URL, use `http`,
`https`, `mailto`, `tel`, `sms` or `ftp`, or be a `data:` image (not SVG), audio or video. Anything else
(`javascript:`, `vbscript:`, `data:text/html`, however it's spelled or encoded) is written as
`about:invalid#unsafe-url`. A URL written entirely in the template isn't checked. An app that links to its own
scheme adds it once at start-up: `Runtime::$urlSchemes[] = 'notes';`.

```html
<a href="{link}">Open</a>      <!-- link = "javascript:alert(1)" → <a href="about:invalid#unsafe-url">Open</a> -->
```

The check follows the attribute, not the template: `<a {attr}="{link}">` with `attr` = `href` checks `link` the same
way when the page runs, because the name is only known then. `srcdoc="{x}"` is refused at compile time: its value is
a whole HTML document, which escaping can't make safe. Give the frame a page of its own and point `src` at it.

What escaping can't make safe, so never fill from untrusted text: event handlers (`onclick="{x}"`: the value is
JavaScript), `style="{x}"`, and the inside of `<script>` and `<style>`. Pass data to scripts through a
`data-*` attribute and read it with `dataset`.

Braces are only treated as a variable when they look like one, and never inside comments, `<script>` or `<style>`.
So CSS, JavaScript and JSON are safe to write as normal. Write `\{name}` for a literal `{name}` (a backslash only
escapes something that would otherwise be a variable; `&#123;name}` works too).

### Dynamic element names

```html
<{tag} class="title">Hi</{tag}>
```

```php
$ctx->Set('tag', 'h2');
```

The value must be a plain tag name (`h2`, `section`, `my-widget`): letters and digits, starting with a letter, with
single hyphens between. Anything else (`h2 onclick=x`, a quote, a `>`) stops the render with an error, so a value can
never add attributes or markup through the name. `<{name}>` with no attributes is not an element: it prints the
variable, like `{name}`.

```html
<h2 class="title">Hi</h2>
```

### Conditionals: `<if>`, `<else />`

```html
<if cond="{user?}">
  Welcome back, {user[name]}!
<else />
  <a href="/login">Log in</a>
</if>
```

| `$ctx->Set('user', ['name' => 'Ann'])` | no `user` set |
|---|---|
| `Welcome back, Ann!` | `<a href="/login">Log in</a>` |

### Comparisons and `<elseif />`

Add `eq`, `gt`, `gte`, `lt` or `lte` to compare. Numbers compare as numbers, everything else as text. `not` inverts
any condition.

```html
<if cond="{cart[count]}" gt="9">
  <p>That's a big order!</p>
<elseif cond="{cart[count]}" gt="0" />
  <p>{cart[count]} items in your cart.</p>
<else />
  <p>Your cart is empty.</p>
</if>

<if not cond="{role}" eq="admin"><p>No admin tools for you.</p></if>
```

```php
$ctx->Set('cart', ['count' => 3])->Set('role', 'editor');
```

```html
<p>3 items in your cart.</p>
<p>No admin tools for you.</p>
```

### Conditional classes: `class:name`

Add a class only when a condition holds. Toggles merge with the regular `class` attribute, which can still hold
anything, including variables.

```html
<foreach collection="{menu}" as="item">
  <a class="nav-link" class:active="{item[url]} eq {current}" class:new="{item[new]}" href="{item[url]}">{item[text]}</a>
</foreach>
```

```php
$ctx->Set('current', '/blog')->Set('menu', [
    ['url' => '/', 'text' => 'Home', 'new' => false],
    ['url' => '/blog', 'text' => 'Blog', 'new' => true],
]);
```

```html
<a class="nav-link" href="/">Home</a>
<a class="nav-link active new" href="/blog">Blog</a>
```

The condition uses the same words as `<if>`: `"{a}"`, `"not {a}"`, `"{a} eq {b}"`, `"{n} gt 0"`, `"not {page} eq home"`
(operators `eq`, `gt`, `gte`, `lt`, `lte`). On a component, toggles merge into the `class` attribute the component
receives.

### Loops: `<foreach>`

Loop over any array or `Traversable` (query results, generators...); `null` counts as an empty list. `as` names the current item.
A generator may yield the same key more than once, or objects as keys: every item still loops.

```html
<ul>
<foreach collection="{posts}" as="post">
  <li><a href="/post/{post[id]}">{post[title]}</a></li>
</foreach>
</ul>
```

```php
$ctx->Set('posts', [['id' => 1, 'title' => 'First'], ['id' => 2, 'title' => 'Second']]);
```

```html
<ul>
  <li><a href="/post/1">First</a></li>
  <li><a href="/post/2">Second</a></li>
</ul>
```

### Empty lists: `<else />` inside `<foreach>`

```html
<foreach collection="{posts}" as="post">
  <p>{post[title]}</p>
<else />
  <p>No posts yet.</p>
</foreach>
```

With `$ctx->Set('posts', [])`:

```html
<p>No posts yet.</p>
```

### Keys and position: `key`, `<is_first>`, `<is_last>`, `<is_at>`

```html
<foreach collection="{tags}" as="tag" key="i"><is_first>Tags: </is_first>{i}={tag}<is_last not>, </is_last><is_last>.</is_last></foreach>
```

```php
$ctx->Set('tags', ['php', 'html', 'css']);
```

```html
Tags: 0=php, 1=html, 2=css.
```

### Nested loops

```html
<foreach collection="{teams}" as="team">
  <h3>{team[name]}</h3>
  <foreach collection="{team[members]}" as="member">{member}<is_last not>, </is_last></foreach>
</foreach>
```

```php
$ctx->Set('teams', [
    ['name' => 'Core', 'members' => ['Ann', 'Bo']],
    ['name' => 'Docs', 'members' => ['Cy']],
]);
```

```html
<h3>Core</h3>
Ann, Bo
<h3>Docs</h3>
Cy
```

---

## Components by example

A component is a reusable template. The simplest one is just an HTML file in your component directory, and its file
name is its tag.

> **Tip:** use a dash in component names (`site-layout`, `ui-button`). A component named after an HTML tag, such as
> `button`, would also capture the `<button>` inside its own template.

### Attributes are variables

`components/greeting.html`:

```html
<p>Hello, {name}!</p>
```

```html
<greeting name="Ann" />
<greeting name="{user[name]}" />
```

```html
<p>Hello, Ann!</p>
<p>Hello, Bo!</p>
```

### Children: `<children />`

The markup between a component's tags is rendered wherever its template puts `<children />`.

`components/card.html`:

```html
<section class="card">
  <h2>{title}</h2>
  <children />
</section>
```

```html
<card title="Latest news">
  <p>phpxe has components!</p>
</card>
```

```html
<section class="card">
  <h2>Latest news</h2>
  <p>phpxe has components!</p>
</section>
```

### Named slots: `<slot>`

A component can take several blocks of content. Perfect for layouts.

`components/site-layout.html`:

```html
<html>
<head>
  <title>{title}</title>
  <children slot="head" />
</head>
<body>
  <children />
</body>
</html>
```

```html
<site-layout title="Home">
  <slot name="head"><link rel="stylesheet" href="/site.css"></slot>
  <h1>Welcome</h1>
</site-layout>
```

```html
<html>
<head>
  <title>Home</title>
  <link rel="stylesheet" href="/site.css">
</head>
<body>
  <h1>Welcome</h1>
</body>
</html>
```

### Passing attributes through: `{...rest}`

`{...rest}` writes every attribute that the template doesn't already use by name onto an element, so callers can add
`type`, `id`, `data-*`, `aria-*` and so on without the component listing them. `true` becomes a bare attribute and
`false` is left out.

`components/ui-button.html`:

```html
<button class="btn {variant?}" {...rest}>{label}</button>
```

```html
<ui-button label="Save" variant="primary" type="submit" disabled />
```

```html
<button class="btn primary" type="submit" disabled>Save</button>
```

`label` and `variant` are used in the template, so they aren't repeated. Also available:

- `{...attributes}` spreads every attribute, and `{attributes[name]}` reads one;
- `{...map}` spreads any array, e.g. `<a href="/" {...link[html]}>` with `['target' => '_blank', 'rel' => ['noopener']]`.

A `class` in a spread joins the element's own class instead of becoming a second `class` attribute (which browsers
ignore): `<ui-button label="Save" class="wide" />` gives `<button class="btn wide">`. Class lists are tidied: one
space between names, each name once.

Attribute names from variables (`<div {name}="1">`) and the keys of a spread are checked when the page runs: a name
with a space, a quote, `<`, `>`, `/` or `=` stops the render, so data can never add attributes such as `onclick`.

### Attributes keep their type

`count="3"` is the number 3 and `count="{n}"` is whatever `n` is, so components can compare and branch on them.

`components/stock.html`:

```html
<if cond="{count}" gt="0">{count} in stock<else />Sold out</if>
```

```html
<stock count="{n}" />
```

With `$ctx->Set('n', 0)`: `Sold out`

### Components in loops

```html
<foreach collection="{posts}" as="post">
  <card title="{post[title]}">{post[body]}</card>
</foreach>
```

```php
$ctx->Set('posts', [['title' => 'A', 'body' => 'One'], ['title' => 'B', 'body' => 'Two']]);
```

```html
<section class="card">
  <h2>A</h2>
  One
</section>
<section class="card">
  <h2>B</h2>
  Two
</section>
```

**Scoping is lexical.** A component template sees its own attributes, its own loop variables and the globals. It
never sees the caller's loop variables (`post` above isn't visible inside `card.html`). Children and slots render in
the caller's scope, which is why `{post[body]}` works between the tags.

### Component classes: logic in PHP

When a component needs logic, give it a runtime class and pair it with its template in `phpxe.json`. The class
runs before the template; anything it `Set()`s is a variable in the template.

```php
use Acidtumbleweed\Phpxe\Assembly\Component\Component;
use Acidtumbleweed\Phpxe\Assembly\Component\IComponentAttributes;
use Acidtumbleweed\Phpxe\Assembly\Context;

class Avatar extends Component
{
    public function Process(Context $ctx, IComponentAttributes $attributes): bool
    {
        $email = $attributes->GetAttribute($ctx, 'email');
        if ($email === null)
            return false;                                   // render nothing

        $ctx->Set('url', 'https://gravatar.com/avatar/' . md5(strtolower(trim($email))));
        return true;
    }
}
```

`components/user-avatar.html`:

```html
<img class="avatar" src="{url}" alt="{name}">
```

`phpxe.json`:

```json
{
    "components": {
        "user-avatar": { "class": "App\\Components\\Avatar", "template": "components/user-avatar.html" }
    }
}
```

```html
<user-avatar name="Ann" email="ann@example.com" />
<user-avatar name="Nobody" />
```

```html
<img class="avatar" src="https://gravatar.com/avatar/257c57037d384ae37ea27a07e8a01665" alt="Ann">
```

Only `Avatar` runs in production; the template is compiled into the build. Variables that `Process()` sets are local
to the component, just like its attributes.

If a class uses some attributes itself (as `Avatar` uses `email`), implement `IConsumesAttributes` to keep them out
of `{...rest}`. For compile-time behaviour, a class can extend the runtime class and implement the compiler's
`ICompilerComponent`. Compiled assemblies only reference the runtime class, so that half never needs to be deployed.

### Embedded or exported

Each component is either **embedded** into every assembly that uses it (`"embed": true`, which makes self-contained
files) or **exported** once to `build/com/<name>` and loaded on demand (the default, which keeps files small and
shared). Compiling in memory with no build directory needs embedded components.

---

## Parser by example

The parser turns markup into plain data (no instructions, no components), so editors, linters and other tools can
use it too.

```php
use Acidtumbleweed\Phpxe\Parser\Parser;

$nodes = (new Parser())->Parse('<a href="/u/{user[id]}" class="link">Hi {user[name]}</a>', 'example.html');
```

The nodes it returns, with their positions:

```
1:1  ElementNode <a> Open
       href  = text "/u/" + input {user[id]}
       class = text "link"
1:38 TextNode    text "Hi " + input {user[name]}
1:53 ElementNode <a> End
```

Each `ElementNode` has a `name`, a `closure` (`Open`, `SelfClosing`, `End`) and `attributes`. Each `TextNode` has
`segments` of `TextValue` and `InputValue`. Joining every node's `Raw()` gives back the exact source.

Syntax errors point at the problem:

```php
(new Parser())->Parse("<div>\n  <p class=\"oops>\n</div>", 'page.html');
// ParseException: Unterminated attribute value for 'class' (page.html:2:12)
```

---

## Compiler by example

### Compile in memory

```php
use Acidtumbleweed\Phpxe\Compiler\Compiler;
use Acidtumbleweed\Phpxe\Compiler\CompilerConfiguration;

$compiler = new Compiler(CompilerConfiguration::FromArray([
    'componentDirectory' => 'components',   // every components/<name>.html becomes <name>
    'embedComponents' => true,
]));

$assembly = $compiler->Compile('<card title="Hi">Body</card>', 'inline');
$assembly = $compiler->CompileFile('pages/index.html');

echo $assembly->CreateContext($compiler->Loader())->Render();   // the loader knows the compiled components
```

`Loader()` is an in-memory loader: it knows exactly the components this compiler compiled and never reads a build
folder (or anything else on disk). `CompileAll('pages')` compiles every page under a folder in a fixed order and
returns the assemblies by name, writing nothing: what `phpxe check` and the tests use.

### Compile errors

Mistakes are caught at build time, with the file, line and column:

```html
<foreach collection="{posts}" as="post">
  <if cond="{post[draft]}">Draft
</foreach>
```

```
CompileException: </foreach> found, but <if> (opened at 2:3) is still open (pages/blog.html:3:1)
```

### Build a whole site

```
my-site/
├── phpxe.json               {"componentDirectory": "components"}
├── components/
│   └── site-layout.html     <!DOCTYPE html><title>{title} · {siteName}</title><children />
└── pages/
    └── index.html           <site-layout title="Home"><h1>Hello, {user[name]}!</h1></site-layout>
```

From the command line:

```bash
vendor/bin/phpxe build pages build --config=phpxe.json
```

```
  com/site-layout
  index
Built 2 assemblies in 3ms -> build
```

`phpxe check pages` compiles everything the same way and writes nothing: the quick test for a pull request or a
pre-commit hook. Both commands exit with 1 on a compile error (named with file, line and column) and 2 when the
command line is wrong; `phpxe --help` and `phpxe --version` do what you'd expect. A `phpxe.json` key the compiler
doesn't know (a typo like `"embedd"`) is reported as a warning with a suggestion, and the build still runs.

While you work, `phpxe build pages build --watch` keeps running and builds again whenever a page, a component, a
plugin or `phpxe.json` changes (a compile error is printed and it keeps watching; Ctrl+C stops). For editors and
other tools, `--json` prints one JSON object per run instead of text: `{"ok": true, "command": "build", "built":
[...], "out": "build", "format": "native", "warnings": [], "ms": 3}`, or on an error `{"ok": false, "error": "...",
"file": "pages/bad.html", "line": 1, "column": 1, ...}` with the same exit codes.

Or from PHP:

```php
$compiler = new Compiler(CompilerConfiguration::FromFile('phpxe.json'));
$compiler->Build('pages', 'build');   // ['com/site-layout', 'index']
```

Pages mirror their folders (`pages/blog/post.html` → `build/blog/post.php`). A build lists what it wrote in
`build/.phpxe-build.json`, and the next build removes the assemblies of pages and components that are gone (only
those: other files in the folder are left alone).

| `--format` | What it writes | Use it |
|---|---|---|
| `native` (default) | Generated PHP code: each template becomes a PHP function. | Almost always. About 2× faster than Twig/Latte ([benchmarks](docs/BENCHMARKS.md)); opcache keeps it in memory. |
| `php` | The instruction graph as a PHP file (`var_export`), interpreted at runtime. | Debugging the interpreter. |
| `pxe` | The instruction graph, serialized and gzipped. | If you need assemblies as data (e.g. in APCu). Loading one only ever creates phpxe's own assembly classes (`SerializedImporter::IsAllowed`): a file naming any other class is refused. |

### Configuration (`phpxe.json`)

```json
{
    "componentDirectory": "components",
    "embedComponents": false,
    "components": {
        "user-avatar": { "class": "App\\Components\\Avatar", "template": "components/user-avatar.html" },
        "badge": { "template": "ui/badge.html", "embed": true }
    },
    "patterns": { "year": "App\\Patterns\\YearPattern" },
    "plugins": "auto",
    "publicDirectory": "public",
    "defaults": { "comments": "", "sidebar": [] }
}
```

Paths are relative to the config file. `defaults` gives variables a value for pages that don't set them (plain values:
strings, numbers, booleans, null and arrays of those); see [Optional variables](#optional-variables-with-). `plugins` can be `"auto"` (default: every installed plugin), `false`, a list of
package names, or `{ "vendor/plugin": { "prefix": "x-" } }` to rename a plugin's components. Unknown keys are
warnings (`CompilerConfiguration::Warnings()`; `phpxe build` prints them), so a misspelled option can't silently
do nothing.

### Custom elements (patterns)

A pattern turns an element into instructions at compile time. This one bakes the build year into the page, so it
costs nothing at runtime:

```php
use Acidtumbleweed\Phpxe\Assembly\Instruction\IInstruction;
use Acidtumbleweed\Phpxe\Assembly\Instruction\Instructions\HtmlInstruction;
use Acidtumbleweed\Phpxe\Compiler\CompileContext;
use Acidtumbleweed\Phpxe\Compiler\Pattern\IPattern;
use Acidtumbleweed\Phpxe\Parser\Node\ElementNode;

final class YearPattern implements IPattern
{
    public function Compile(ElementNode $element, CompileContext $ctx): ?IInstruction
    {
        return new HtmlInstruction([date('Y')]);
    }
}

$config = (new CompilerConfiguration())->AddPattern('year', new YearPattern());
```

```html
<footer>© <year /> Acme</footer>
```

```html
<footer>© 2026 Acme</footer>
```

---

## Plugins

A plugin is a Composer package that adds components (and optionally patterns, inputs, runtime services and assets).
[`phpxe-bulma`](https://github.com/acidtumbleweed/phpxe-bulma) turns the Bulma CSS framework into 32 components. Install it as a **dev** dependency:

```bash
composer require --dev acidtumbleweed/phpxe-bulma
```

The compiler finds it on its own, and its components arrive with the plugin's prefix:

```html
<bulma-button color="primary" size="large" rounded type="submit">Save</bulma-button>
<bulma-pagination current="{page}" total="{pages}" url="/orders?page=%d" />
```

```html
<button class="button is-primary is-large is-rounded" type="submit">Save</button>
<nav class="pagination" role="navigation" aria-label="Pagination">…</nav>
```

`phpxe build` also bundles what the plugin needs at runtime into `build/` (its PHP classes, an autoloader and its
services), and publishes its assets (Bulma's CSS) to your public folder. So the plugin is never installed in
production. [`examples/bulma`](examples/bulma) is a site built with it.

### Writing a plugin

A plugin is a package with `"type": "phpxe-plugin"` in its `composer.json` and a `phpxe.json` at its root:

```json
{
    "name": "bulma",
    "prefix": "bulma-",
    "componentDirectory": "components",
    "componentClass": "Acidtumbleweed\\PhpxeBulma\\Modifiers",
    "components": {
        "pagination": { "class": "Acidtumbleweed\\PhpxeBulma\\Pagination", "template": "components/pagination.html" }
    },
    "runtime": { "Acidtumbleweed\\PhpxeBulma\\": "src" },
    "services": { "bulma.pages": "Acidtumbleweed\\PhpxeBulma\\PageWindow" },
    "assets": "assets"
}
```

| Key | Meaning |
|---|---|
| `prefix` | Added to every component and pattern name (`button.html` → `<bulma-button>`). Apps can override it. |
| `componentDirectory`, `components`, `patterns`, `inputs` | Same as an app's `phpxe.json`, relative to the plugin. |
| `componentClass` | Default runtime class for the components found in `componentDirectory`. |
| `runtime` | PHP namespaces (namespace → folder) that components need at runtime. `phpxe build` copies them into `build/runtime/`. |
| `services` | Named objects for component classes: `$ctx->Service('bulma.pages')`. |
| `assets` | A folder published to `<publicDirectory>/plugins/<package>/` on build. |

## Assembly by example

This is the only package production needs.

### Load and render

```php
use Acidtumbleweed\Phpxe\Assembly\AssemblyLoader;

$loader = new AssemblyLoader(__DIR__ . '/build');

$loader->Context('index')                 // loads build/index.php (and build/com/* on demand)
    ->Set('siteName', 'Acme')
    ->Set('user', ['name' => 'Ann'])
    ->Execute();                          // echoes the page
```

```html
<!DOCTYPE html>
<title>Home · Acme</title>
<h1>Hello, Ann!</h1>
```

Use `->Render()` instead of `->Execute()` to get the HTML as a string. If the build contains plugin runtime code,
the loader includes `build/runtime.php` for you.

A name is a path inside the build (`index`, `blog/post`). Names with `..`, a hidden segment (`.env`), a leading
`/`, `\` or `:` are refused with an `AssemblyException` before any file is read, so routing a request straight to a
page (`$loader->Context($_GET['page'] ?? 'index')`) can't load a file outside the build. A name that is fine but
missing throws too: catch it and answer 404.

### Values you can set

```php
$ctx->Set('title', 'Hello')                   // string
    ->Set('count', 3)                         // int, float, bool
    ->Set('user', ['name' => 'Ann'])          // array: {user[name]}
    ->Set('post', $postObject)                // object: {post[title]} reads ->title
    ->Set('rows', $pdo->query('SELECT ...'))  // Traversable: <foreach collection="{rows}" as="row">
    ->Set('body', new HtmlVariable($html));   // trusted markup, not escaped
```

### Runtime errors

```php
try
{
    $html = $loader->Context('index')->Set('siteName', 'Acme')->Render();   // forgot 'user'
}
catch (AssemblyException $e)
{
    echo $e->getMessage();
    // Undefined variable {user} (index.html:4:12). Set it, or write {user?} where it may be missing.
}
```

Errors name the template and the line and column where the variable is written (`components/card.html:2:5` inside a
component).

`Render()` emits nothing when it fails, so you can show an error page instead of half a page.

### One assembly, many requests

An `Assembly` holds no request data, so it can be cached and reused freely. Each request gets its own `Context`:

```php
$assembly = $loader->Load('index');

foreach (['Ann', 'Bo'] as $name)
    echo $assembly->CreateContext($loader)->Set('siteName', 'Acme')->Set('user', ['name' => $name])->Render();
```

With the default native format, opcache already keeps compiled pages in shared memory, which is faster than APCu,
memcached or Redis ([measured](docs/BENCHMARKS.md#where-to-store-assemblies-the-memcache-question)). Interpreted
`.pxe` assemblies can additionally be cached in APCu with a key prefix:
`new AssemblyLoader($dir, new SerializedImporter(), 'my-site:')`. Each entry is tied to its own file's modification
time, so rebuilding one page (or the whole build) is never served stale.

### Deploy

**The build folder is the deployable unit.** In production you need:

| Upload | Why |
|---|---|
| `vendor/` from `composer install --no-dev --optimize-autoloader` | Only `phpxe-assembly` (plugins and the compiler are dev dependencies). |
| `build/` | Compiled pages and components, plus any plugin runtime code. |
| `public/` | Your front controller and assets (including published plugin assets). |
| Your app code | Whatever your front controller uses, such as data access and component classes. |

Templates (`pages/`, `components/`), `phpxe.json`, compile-time classes and plugins stay on your machine.

Treat the build folder like PHP code: `.php` assemblies *are* code, and `.pxe` files are unserialized. Only deploy
builds you made, and keep the folder outside the web root (nothing in it is meant to be fetched directly).

**Other platforms.** phpxe is pure PHP and runs anywhere PHP 8.2 does; the test suite runs on Linux and Windows in CI.
Two things to know when a build travels: assembly names are paths and keep their case, and macOS and Windows file
systems don't care about case while Linux does, so name pages and components in lower case and write them the same
way in templates. Templates saved with a UTF-8 byte order mark (some Windows editors add one) compile the same: the
mark is dropped.

---

## Reference

### Variables

| Syntax | Meaning |
|---|---|
| `{name}` | A variable: in text, in attribute values, or as `<{name}>`. HTML-escaped. |
| `{name[key]}`, `{name[0][key]}` | Index into arrays, `ArrayAccess` objects and object properties. |
| `{name?}` | Optional: renders nothing if undefined. Without `?`, undefined is an error. |
| `<{tag} ...>...</{tag}>` | A dynamically named element. |
| `class:name="{a}"`, `class:name="{a} eq {b}"` | Add `name` to the element's classes when the condition holds (`not`, `eq`, `gt`, `gte`, `lt`, `lte`). |
| `<el {...rest}>` | In a component template: the attributes the template doesn't use by name. |
| `<el {...attributes}>`, `{attributes[name]}` | In a component template: all attributes, as a spread or a map. |
| `<el {...map}>` | Spread any array as attributes (`true` = bare, `false`/`null` = omitted, lists joined with spaces). |

### Elements

| Element | Meaning |
|---|---|
| `<if cond="{x}">…<elseif cond="{y}" />…<else />…</if>` | Conditional. `not` inverts; `eq`, `gt`, `gte`, `lt`, `lte="value"` compare. Undefined is false. |
| `<foreach collection="{list}" as="item" key="k">…<else />…</foreach>` | Loop; `<else />` runs for an empty list. |
| `<is_first>`, `<is_last>`, `<is_at index="2">` | Inside a loop, each with optional `not`. |
| `<children />`, `<children slot="name" />` | In a component template: the caller's content, or a named slot. |
| `<slot name="name">…</slot>` | Directly inside a component invocation: content for a named slot. |

**Truthiness:** `false`, `0`, `0.0`, `''`, `null`, `[]` and empty `Countable`s are false. Note that `'0'` is true.

`<?php` tags are rejected; logic belongs in component classes or your back end.

## Performance

Per request, rendering a blog page with a layout and 20 component instances (PHP 8.3, opcache;
[full results](docs/BENCHMARKS.md)):

| phpxe | plain PHP | Twig | Blade | Latte | Smarty |
|---|---|---|---|---|---|
| **83 µs** | 52 µs | 168 µs | 220 µs | 192 µs | 190 µs |

Through nginx + PHP-FPM that's **11,028 requests/s against Twig's 6,873**. The whole test suite runs against both
execution modes (native and interpreted) to keep them identical.

## Development

```bash
composer install
composer test                      # interpreted
PHPXE_NATIVE=1 composer test       # the same suite against generated (native) code
php -d apc.enable_cli=1 vendor/bin/phpunit   # also runs the APCu tests
packages/compiler/bin/phpxe check tests/Fixtures/components   # compile the fixtures, write nothing
```

CI runs the suite on PHP 8.2, 8.3 and 8.4 on Ubuntu and on PHP 8.3 on Windows, then builds [examples/site](examples/site)
with the command line tool and fetches its pages through PHP's built-in server on each of them. A pushed version tag tells every
repository built with phpxe about the release, and each opens a pull request that updates and tests itself
([docs/UPDATES.md](docs/UPDATES.md)). `.gitattributes` keeps every text
file in the repository on LF line endings, so templates and generated code compare the same everywhere.
[docs/AUDIT-2026-12.md](docs/AUDIT-2026-12.md) is the latest audit of the code base (security, performance, ease
of use, portability): what was fixed and what's on the backlog.

## License

MIT
