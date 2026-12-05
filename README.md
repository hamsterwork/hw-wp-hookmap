# hw-wp-hookmap

[github.com/hamsterwork/hw-wp-hookmap](https://github.com/hamsterwork/hw-wp-hookmap)

Static PHP + JavaScript hook map for WordPress. It answers the questions WordPress
makes hardest:

- What runs on `init`, in priority order?
- Who fires `wifly_localize`?
- Which callbacks are attached to a hook but never fire?
- Which hooks are fired but have no listener in this repo?
- Which names are dynamic families such as `save_post_*`?
- Which names are used in both PHP and JS?

It is a **separate tool** from WordPress's `wp-hooks` script handle and from the
`@wordpress/hooks` JS library. It scans source; it does not run WordPress.

## Install

```sh
git clone https://github.com/hamsterwork/hw-wp-hookmap.git
cd hw-wp-hookmap
composer install
ln -sf "$PWD/bin/hw-wp-hookmap" ~/.local/bin/hw-wp-hookmap
```

Requires PHP 8.2+.

## Usage

```sh
cd path/to/wordpress-project
hw-wp-hookmap scan
hw-wp-hookmap callbacks init
hw-wp-hookmap fires wifly_localize
hw-wp-hookmap trace 'Wifly_Lottery::localize'
hw-wp-hookmap dynamic
hw-wp-hookmap orphans
hw-wp-hookmap unheard
```

`scan` writes to `.hw-wp-hookmap/` by default:

- `hooks.json` — the full graph and diagnostics
- `hooks.md` — a readable report
- `hooks.html` — a local, self-contained explorer (no CDN, no server)

Open `hooks.html` directly in a browser. File links use `vscode://file/...`.

The scan is a **snapshot**, not a watcher. Rerun `hw-wp-hookmap scan` after
meaningful changes: new or renamed hooks, moved callbacks, new modules, or a
changed priority. `hw-wp-hookmap report` regenerates the Markdown/HTML from the
existing JSON without rescanning.

### Options

```
hw-wp-hookmap scan [path] [--config=FILE] [--out=DIR] [--no-php] [--no-js]
hw-wp-hookmap callbacks <hook> [--runtime=php|js] [--json]
hw-wp-hookmap fires <hook> [--runtime=php|js] [--json]
hw-wp-hookmap trace <callback-or-class> [--json]
hw-wp-hookmap dynamic|orphans|unheard [--limit=N] [--json]
hw-wp-hookmap report
hw-wp-hookmap doctor
```

## Config

Optional `hw-wp-hookmap.json` in the project root:

```json
{
  "exclude": ["drafts/", "theme/tests/", "theme/stubs/"],
  "output": ".hw-wp-hookmap"
}
```

Defaults exclude `vendor/`, `node_modules/`, `dist/`, `build/`, `.git/`,
`.codegraph/`, `.hw-wp-hookmap/` and similar directories at any depth. An
`exclude` pattern that contains a slash is rooted at the project root; a bare
name matches any path segment. `include` can bring a path back.

## What it extracts

**PHP** (`nikic/php-parser`):

- `add_action`, `add_filter`, `do_action`, `apply_filters`, `remove_action`,
  `remove_filter`, `has_action`, `has_filter`, `did_action`, `doing_action`,
  `doing_filter`
- literal hooks, concatenations, class constants (`self::CPT`), `::class`,
  namespaced functions, `use` aliases
- callbacks: `'function'`, `[$this, 'method']`, `[Class::class, 'method']`,
  `'Class::method'`, closures, arrows, first-class callables
- priorities and accepted argument counts
- dynamic names recorded as families: `save_post_*`, `manage_*_posts_columns`,
  `*_edit_form_fields`

**JavaScript/TypeScript**:

- `wp.hooks.addAction/addFilter/doAction/applyFilters/removeAction/removeFilter`
- `import { addFilter } from '@wordpress/hooks'` (including aliases)
- literal and template hook names; dynamic prefixes as families
- closures, arrows and named callbacks; the `namespace` argument and priority

## Diagnostics

- `dynamic` — names/callbacks chosen at runtime, grouped by family where possible
- `orphaned` — registered here but not fired here (core hooks excluded)
- `unheard` — fired here but no listener here (core hooks excluded)
- `undefinedCallbacks` — not declared in this repo (core/plugin functions or a
  missing method)
- `priorityCollisions` — same hook and priority; registration order decides
- `crossRuntime` — the same name exists in PHP and JS
- `possibleTypos` — one or two characters from a core hook name
- `parseErrors`

## Limits

- Static only: hooks registered conditionally at runtime, dynamic hook names,
  and callbacks held in variables remain unresolved. Use `wp eval`/Query Monitor
  for runtime truth.
- PHP callbacks such as `[$renderer, 'method']` are recorded but the receiver type
  is not inferred, so they may be unresolved.
- WordPress core is known for names/descriptions, not for every runtime listener.
  `orphaned` and `unheard` mean “not in this repo”, not “broken”.
- JSX/TSX hooks inside generated bundles are only seen if the source is present.

## Relationship to CodeGraph and hw-memory

These tools sit at different layers, which is why they are separate rather than
features of one binary:

- [**CodeGraph**](https://github.com/colbymchenry/codegraph) builds the symbol
  and call graph: functions, methods, callers, callees, routes, imports. It is
  what answers “what calls this?” and “what breaks if I change it?”.
- [**hw-memory**](https://github.com/hamsterwork/hw-memory) is durable project
  memory: decisions, gotchas, debt, reminders and changelog facts. It does not
  parse source or build a code graph.
- [**hw-wp-hookmap**](https://github.com/hamsterwork/hw-wp-hookmap) is the
  static hook layer: it resolves the strings WordPress uses for wiring.

The split matters because WordPress hooks are **strings**, not symbols.
`add_action( 'init', [ $this, 'register' ] )` gives CodeGraph a call to
`add_action`, not an edge to `register`; `hw-memory` can remember *why* the hook
exists but cannot tell you *who listens*. hw-wp-hookmap fills that gap. It does
not duplicate CodeGraph’s symbol graph or hw-memory’s durable notes.

A practical split for a WordPress repo:

| Question | Tool |
| --- | --- |
| Who calls this function / what breaks? | CodeGraph |
| Who registers or fires this hook? | hw-wp-hookmap |
| Why did we choose this hook/contract? | hw-memory |
| What should the agent know next session? | hw-memory |

## Roadmap

v0.1 is deliberately static and report-oriented: a snapshot plus a local HTML
explorer, with no MCP server and no runtime WordPress boot.

The next step is **not** another agent-side tool. We intend to fork
[CodeGraph](https://github.com/colbymchenry/codegraph), add a WordPress hook
resolver (literal hooks, array callbacks, closures, priorities), and open a PR
to the upstream owner. That keeps hook edges in the code graph where agents
already look, instead of maintaining a parallel navigation layer. `wp-lsp` was
considered and is not being adopted for now.

Until that lands, hw-wp-hookmap remains the source of truth for hook wiring and
the input for the upstream resolver design.
