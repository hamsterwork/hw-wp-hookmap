<?php
declare(strict_types=1);

namespace Hamsterwork\HwWpHookmap;

final class Cli
{
    /** @return array<string, mixed> */
    private array $opts = [];

    /** @var list<string> */
    private array $pos = [];

    public function run(array $argv): int
    {
        $args = array_slice($argv, 1);
        $command = 'help';
        if ($args !== []) {
            $command = array_shift($args);
        }
        $this->parseOptions($args);

        try {
            return match ($command) {
                'scan' => $this->scan(),
                'report' => $this->report(),
                'callbacks' => $this->callbacks(),
                'fires' => $this->fires(),
                'dynamic' => $this->diagnostic('dynamic'),
                'orphans', 'orphaned' => $this->diagnostic('orphaned'),
                'unheard' => $this->diagnostic('unheard'),
                'trace' => $this->trace(),
                'doctor' => $this->doctor(),
                'version', '--version', '-V' => $this->version(),
                'help', '--help', '-h' => $this->help(),
                default => $this->unknown($command),
            };
        } catch (\Throwable $e) {
            fwrite(STDERR, 'hw-wp-hookmap: ' . $e->getMessage() . "\n");
            if (getenv('HW_WP_HOOKMAP_DEBUG') !== false) {
                fwrite(STDERR, $e->getTraceAsString() . "\n");
            }
            return 1;
        }
    }

    /** @param list<string> $args */
    private function parseOptions(array $args): void
    {
        $this->opts = [
            'json' => false,
            'no-js' => false,
            'no-php' => false,
            'runtime' => null,
            'limit' => 50,
            'config' => null,
            'root' => null,
            'out' => null,
        ];
        $this->pos = [];
        foreach ($args as $arg) {
            if ($arg === '--json') {
                $this->opts['json'] = true;
            } elseif ($arg === '--no-js') {
                $this->opts['no-js'] = true;
            } elseif ($arg === '--no-php') {
                $this->opts['no-php'] = true;
            } elseif ($arg === '--help' || $arg === '-h') {
                $this->opts['help'] = true;
            } elseif (str_starts_with($arg, '--config=')) {
                $this->opts['config'] = substr($arg, 9);
            } elseif (str_starts_with($arg, '--root=')) {
                $this->opts['root'] = substr($arg, 7);
            } elseif (str_starts_with($arg, '--out=')) {
                $this->opts['out'] = substr($arg, 6);
            } elseif (str_starts_with($arg, '--runtime=')) {
                $this->opts['runtime'] = substr($arg, 10);
            } elseif (str_starts_with($arg, '--limit=')) {
                $this->opts['limit'] = max(1, (int) substr($arg, 8));
            } else {
                $this->pos[] = $arg;
            }
        }
    }

    private function scan(): int
    {
        if (($this->opts['help'] ?? false) === true) {
            return $this->help();
        }
        $root = $this->pos[0] ?? ($this->opts['root'] ?? getcwd());
        $config = Config::load((string) $root, $this->opts['config']);
        if ($this->opts['no-js']) {
            $config->js = false;
        }
        if ($this->opts['no-php']) {
            $config->php = false;
        }
        if (is_string($this->opts['out']) && $this->opts['out'] !== '') {
            $config->output = $this->opts['out'];
        }

        $model = (new Scanner())->scan($config);
        $paths = (new Writer())->write($model, $config);
        $counts = $model['meta']['counts'];

        fwrite(STDOUT, 'hw-wp-hookmap ' . Scanner::VERSION . "\n");
        fwrite(STDOUT, 'Root:   ' . $config->root . "\n");
        if ($config->path !== null) {
            fwrite(STDOUT, 'Config: ' . $config->path . "\n");
        }
        fwrite(STDOUT, sprintf(
            "Scanned: %d PHP, %d JS/TS files in %d ms\n",
            $model['meta']['files']['php'],
            $model['meta']['files']['js'],
            $model['meta']['durationMs']
        ));
        fwrite(STDOUT, sprintf(
            "Hooks:   %d (PHP %d, JS %d)\n",
            $counts['hooks'],
            $counts['phpHooks'],
            $counts['jsHooks']
        ));
        fwrite(STDOUT, sprintf(
            "Records: %d registrations (PHP %d, JS %d), %d fires, %d removals\n",
            $counts['registrations'],
            $counts['phpRegistrations'],
            $counts['jsRegistrations'],
            $counts['fires'],
            $counts['removals']
        ));
        fwrite(STDOUT, sprintf(
            "Gaps:    %d dynamic, %d unheard, %d orphaned, %d unresolved callbacks, %d priority collisions\n",
            $counts['dynamic'],
            $counts['unheard'],
            $counts['orphaned'],
            $counts['undefinedCallbacks'],
            $counts['priorityCollisions']
        ));
        if ($counts['parseErrors'] > 0) {
            fwrite(STDOUT, 'Parse errors: ' . $counts['parseErrors'] . " (see hooks.md)\n");
        }
        fwrite(STDOUT, "Wrote:\n  " . $this->relative($config->root, $paths['json']) . "\n  " . $this->relative($config->root, $paths['markdown']) . "\n  " . $this->relative($config->root, $paths['html']) . "\n");
        return 0;
    }

    private function report(): int
    {
        $config = $this->config();
        $model = $this->model($config);
        $paths = (new Writer())->write($model, $config);
        fwrite(STDOUT, "Wrote:\n  " . $this->relative($config->root, $paths['json']) . "\n  " . $this->relative($config->root, $paths['markdown']) . "\n  " . $this->relative($config->root, $paths['html']) . "\n");
        return 0;
    }

    private function callbacks(): int
    {
        $name = $this->requirePos(0, 'Usage: hw-wp-hookmap callbacks <hook> [--runtime=php|js] [--json]');
        $config = $this->config();
        $model = $this->model($config);
        $hooks = $this->findHooks($model, $name);
        if ($hooks === []) {
            fwrite(STDERR, "No hook matching '{$name}'. Run `hw-wp-hookmap scan` if the repo changed, or try `hw-wp-hookmap trace <callback>`.\n");
            return 1;
        }
        if ($this->opts['json']) {
            fwrite(STDOUT, Util::json($hooks));
            return 0;
        }
        foreach ($hooks as $hook) {
            $this->printHookHeader($hook);
            if ($hook['registrations'] === []) {
                fwrite(STDOUT, "  (no registrations in this repo)\n");
            }
            foreach ($hook['registrations'] as $registration) {
                $callback = $registration['callback']['display'];
                $flags = [];
                if (($registration['confidence'] ?? 'literal') !== 'literal') {
                    $flags[] = $registration['confidence'];
                }
                if (($registration['callback']['defined'] ?? true) === false) {
                    $flags[] = 'unresolved';
                }
                if (!empty($registration['dynamicCallback'])) {
                    $flags[] = 'dynamic callback';
                }
                $flagText = $flags !== [] ? '  [' . implode(', ', array_unique($flags)) . ']' : '';
                fwrite(STDOUT, sprintf("  %5d  %s\n         %s:%d%s\n", $registration['priority'], $callback, $registration['file'], $registration['line'], $flagText));
            }
            if ($hook['fires'] !== []) {
                fwrite(STDOUT, '  fires: ' . count($hook['fires']) . "\n");
            }
        }
        return 0;
    }

    private function fires(): int
    {
        $name = $this->requirePos(0, 'Usage: hw-wp-hookmap fires <hook> [--runtime=php|js] [--json]');
        $config = $this->config();
        $model = $this->model($config);
        $hooks = $this->findHooks($model, $name);
        if ($hooks === []) {
            fwrite(STDERR, "No hook matching '{$name}'.\n");
            return 1;
        }
        if ($this->opts['json']) {
            fwrite(STDOUT, Util::json($hooks));
            return 0;
        }
        foreach ($hooks as $hook) {
            $this->printHookHeader($hook);
            if ($hook['fires'] === []) {
                fwrite(STDOUT, "  (not fired in this repo)\n");
            }
            foreach ($hook['fires'] as $fire) {
                fwrite(STDOUT, sprintf("  %s\n         %s:%d  %s\n", $fire['caller'], $fire['file'], $fire['line'], $fire['function'] ?? ''));
            }
        }
        return 0;
    }

    private function diagnostic(string $key): int
    {
        $config = $this->config();
        $model = $this->model($config);
        $rows = $model['diagnostics'][$key] ?? [];
        if ($this->opts['json']) {
            fwrite(STDOUT, Util::json($rows));
            return 0;
        }
        $labels = [
            'dynamic' => 'Dynamic / unresolved hook sites',
            'orphaned' => 'Registered but not fired in this repo',
            'unheard' => 'Fired but no listener in this repo',
        ];
        fwrite(STDOUT, ($labels[$key] ?? $key) . ': ' . count($rows) . "\n");
        $limit = (int) $this->opts['limit'];
        foreach (array_slice($rows, 0, $limit) as $row) {
            if ($key === 'dynamic') {
                fwrite(STDOUT, sprintf("  [%s] %s %s  %s  %s:%d\n", $row['runtime'], $row['op'], $row['hook'], $row['expression'], $row['file'], $row['line']));
            } elseif ($key === 'orphaned') {
                fwrite(STDOUT, sprintf("  [%s] %s  regs=%d  %s\n", $row['runtime'], $row['name'], $row['registrations'], implode(', ', array_slice($row['callbacks'], 0, 4))));
            } else {
                fwrite(STDOUT, sprintf("  [%s] %s  fires=%d  %s\n", $row['runtime'], $row['name'], $row['fires'], implode(', ', array_slice($row['callers'], 0, 3))));
            }
        }
        if (count($rows) > $limit) {
            fwrite(STDOUT, '  ... ' . (count($rows) - $limit) . " more (see hooks.md or --limit)\n");
        }
        return 0;
    }

    private function trace(): int
    {
        $needle = strtolower($this->requirePos(0, 'Usage: hw-wp-hookmap trace <callback-or-class>'));
        $config = $this->config();
        $model = $this->model($config);
        $rows = [];
        foreach ($model['hooks'] as $hook) {
            foreach ($hook['registrations'] as $registration) {
                $hay = strtolower(($registration['callback']['display'] ?? '') . ' ' . ($registration['callback']['raw'] ?? '') . ' ' . ($registration['callback']['class'] ?? ''));
                if (str_contains($hay, $needle)) {
                    $rows[] = ['hook' => $hook, 'registration' => $registration];
                }
            }
        }
        if ($this->opts['json']) {
            fwrite(STDOUT, Util::json($rows));
            return 0;
        }
        if ($rows === []) {
            fwrite(STDERR, "No registration matching '{$needle}'.\n");
            return 1;
        }
        foreach ($rows as $row) {
            $hook = $row['hook'];
            $registration = $row['registration'];
            fwrite(STDOUT, sprintf(
                "%s  [%s %s]  priority %d\n  %s\n  %s:%d\n",
                $hook['name'],
                $hook['runtime'],
                $hook['kind'],
                $registration['priority'],
                $registration['callback']['display'],
                $registration['file'],
                $registration['line']
            ));
        }
        return 0;
    }

    private function doctor(): int
    {
        $root = $this->opts['root'] ?? getcwd();
        $config = Config::load((string) $root, $this->opts['config']);
        fwrite(STDOUT, 'hw-wp-hookmap ' . Scanner::VERSION . "\n");
        fwrite(STDOUT, 'PHP:      ' . PHP_VERSION . (version_compare(PHP_VERSION, '8.2.0', '>=') ? ' (ok)' : ' (needs >= 8.2)') . "\n");
        $core = new CoreHooks();
        fwrite(STDOUT, 'Core:     ' . $core->count() . " hooks loaded from wp-hooks/wordpress-core\n");
        fwrite(STDOUT, 'Template: ' . (is_file(dirname(__DIR__) . '/templates/report.html') ? 'ok' : 'MISSING') . "\n");
        fwrite(STDOUT, 'Root:     ' . $config->root . "\n");
        fwrite(STDOUT, 'Config:   ' . ($config->path ?? 'none (defaults)') . "\n");
        fwrite(STDOUT, 'Index:    ' . (is_file($config->jsonPath()) ? $config->jsonPath() : 'none — run `hw-wp-hookmap scan`') . "\n");
        if (is_file($config->jsonPath())) {
            $model = $this->model($config);
            $counts = $model['meta']['counts'];
            fwrite(STDOUT, 'Contents: ' . $counts['hooks'] . ' hooks, ' . $counts['registrations'] . ' registrations, ' . $counts['fires'] . " fires\n");
        }
        return 0;
    }

    private function version(): int
    {
        fwrite(STDOUT, 'hw-wp-hookmap ' . Scanner::VERSION . "\n");
        return 0;
    }

    private function help(): int
    {
        fwrite(STDOUT, <<<TXT
hw-wp-hookmap — PHP + JS hook map for WordPress

Usage:
  hw-wp-hookmap scan [path] [--config=FILE] [--out=DIR] [--no-js|--no-php]
  hw-wp-hookmap callbacks <hook> [--runtime=php|js] [--json]
  hw-wp-hookmap fires <hook> [--runtime=php|js] [--json]
  hw-wp-hookmap trace <callback-or-class> [--json]
  hw-wp-hookmap dynamic|orphans|unheard [--limit=N] [--json]
  hw-wp-hookmap report
  hw-wp-hookmap doctor
  hw-wp-hookmap version

Notes:
  - Reads hw-wp-hookmap.json from the project root (optional).
  - Writes hooks.json, hooks.md and hooks.html to .hw-wp-hookmap/ by default.
  - PHP hooks: add_action/add_filter/do_action/apply_filters/remove_*.
  - JS hooks: wp.hooks.* and @wordpress/hooks imports.
  - `wp-hooks` in WordPress is the JS script handle; this tool is separate.
TXT
        );
        fwrite(STDOUT, "\n");
        return 0;
    }

    private function unknown(string $command): int
    {
        fwrite(STDERR, "Unknown command '{$command}'. Run `hw-wp-hookmap help`.\n");
        return 1;
    }

    private function config(): Config
    {
        $root = $this->opts['root'] ?? getcwd();
        $config = Config::load((string) $root, $this->opts['config']);
        if (is_string($this->opts['out']) && $this->opts['out'] !== '') {
            $config->output = $this->opts['out'];
        }
        return $config;
    }

    /** @return array<string, mixed> */
    private function model(Config $config): array
    {
        $path = $config->jsonPath();
        if (!is_file($path)) {
            throw new \RuntimeException("No index at {$path}. Run `hw-wp-hookmap scan` first.");
        }
        $decoded = json_decode((string) file_get_contents($path), true);
        if (!is_array($decoded)) {
            throw new \RuntimeException("Broken index at {$path}.");
        }
        return $decoded;
    }

    /** @return list<array<string, mixed>> */
    private function findHooks(array $model, string $name): array
    {
        $runtime = $this->opts['runtime'];
        $exact = [];
        $family = [];
        $contains = [];
        foreach ($model['hooks'] as $hook) {
            if ($runtime !== null && $hook['runtime'] !== $runtime) {
                continue;
            }
            if ($hook['name'] === $name) {
                $exact[] = $hook;
            } elseif ($hook['family'] && $hook['name'] !== '*' && fnmatch($hook['name'], $name)) {
                $family[] = $hook;
            } elseif (stripos($hook['name'], $name) !== false) {
                $contains[] = $hook;
            }
        }
        if ($exact !== []) {
            return $exact;
        }
        if ($family !== []) {
            return $family;
        }
        return array_slice($contains, 0, 20);
    }

    /** @param array<string, mixed> $hook */
    private function printHookHeader(array $hook): void
    {
        $core = $hook['core'] ? ' · core' : '';
        fwrite(STDOUT, sprintf("%s — %s · %s%s\n", $hook['name'], $hook['runtime'], $hook['kind'], $core));
    }

    private function requirePos(int $index, string $usage): string
    {
        if (!isset($this->pos[$index]) || $this->pos[$index] === '') {
            throw new \RuntimeException($usage);
        }
        return $this->pos[$index];
    }

    private function relative(string $root, string $path): string
    {
        $root = rtrim(Util::normalize($root), '/');
        $path = Util::normalize($path);
        return str_starts_with($path, $root . '/') ? substr($path, strlen($root) + 1) : $path;
    }

}
