<?php
declare(strict_types=1);

namespace Hamsterwork\HwWpHookmap\Report;

use Hamsterwork\HwWpHookmap\Util;

final class MarkdownReport
{
    /** @param array<string, mixed> $model */
    public function render(array $model): string
    {
        $meta = $model['meta'];
        $counts = $meta['counts'];
        $rootName = basename((string) $meta['root']);
        $out = [];
        $out[] = '# hw-wp-hookmap — ' . $this->esc($rootName);
        $out[] = '';
        $out[] = 'Generated ' . $meta['generatedAt'] . ' by hw-wp-hookmap ' . $meta['version']
            . ' in ' . $meta['durationMs'] . ' ms.';
        $out[] = '';
        $out[] = 'Root: `' . $meta['root'] . '`';
        if (($meta['config'] ?? null) !== null) {
            $out[] = '';
            $out[] = 'Config: `' . $meta['config'] . '`';
        }
        $out[] = '';
        $out[] = '## Summary';
        $out[] = '';
        $out[] = '| Metric | Value |';
        $out[] = '| --- | ---: |';
        foreach ([
            'Hooks' => $counts['hooks'],
            'PHP hooks' => $counts['phpHooks'],
            'JS hooks' => $counts['jsHooks'],
            'Registrations' => $counts['registrations'],
            'Fire sites' => $counts['fires'],
            'Removals' => $counts['removals'],
            'Dynamic / unresolved' => $counts['dynamic'],
            'Core hooks' => $counts['coreHooks'],
            'Not fired in repo' => $counts['orphaned'],
            'No listener in repo' => $counts['unheard'],
            'Unresolved callbacks' => $counts['undefinedCallbacks'],
            'Priority collisions' => $counts['priorityCollisions'],
            'Cross-runtime names' => $counts['crossRuntime'],
            'Parse errors' => $counts['parseErrors'],
        ] as $label => $value) {
            $out[] = '| ' . $label . ' | ' . $value . ' |';
        }
        $out[] = '';
        $out[] = 'Files scanned: ' . $meta['files']['php'] . ' PHP, ' . $meta['files']['js'] . ' JS/TS.';

        $out[] = '';
        $out[] = '## Diagnostics';
        $out[] = '';
        $this->dynamic($out, $model);
        $this->orphaned($out, $model);
        $this->unheard($out, $model);
        $this->undefined($out, $model);
        $this->collisions($out, $model);
        $this->crossRuntime($out, $model);
        $this->typos($out, $model);
        $this->parseErrors($out, $model);

        $out[] = '## Modules';
        $out[] = '';
        $out[] = '| Module | Hooks | Registrations | Fires | Files |';
        $out[] = '| --- | ---: | ---: | ---: | ---: |';
        foreach ($model['modules'] as $module) {
            $out[] = '| `' . $this->esc($module['module']) . '` | ' . $module['hooks'] . ' | ' . $module['registrations'] . ' | ' . $module['fires'] . ' | ' . $module['files'] . ' |';
        }

        $out[] = '';
        $out[] = '## Top hooks';
        $out[] = '';
        $top = array_values($model['hooks']);
        usort($top, static fn (array $a, array $b): int => [$b['counts']['registrations'], $b['counts']['fires'], $a['name']] <=> [$a['counts']['registrations'], $a['counts']['fires'], $b['name']]);
        $out[] = '| Hook | Runtime | Kind | Registrations | Fires | Core |';
        $out[] = '| --- | --- | --- | ---: | ---: | --- |';
        foreach (array_slice($top, 0, 40) as $hook) {
            $out[] = '| `' . $this->esc($hook['name']) . '` | ' . $hook['runtime'] . ' | ' . $hook['kind'] . ' | ' . $hook['counts']['registrations'] . ' | ' . $hook['counts']['fires'] . ' | ' . ($hook['core'] ? 'yes' : '') . ' |';
        }

        $out[] = '';
        $out[] = '## All hooks by module';
        $out[] = '';
        $byModule = [];
        foreach ($model['hooks'] as $hook) {
            foreach ($hook['modules'] as $module) {
                $byModule[$module][] = $hook;
            }
        }
        ksort($byModule);
        foreach ($byModule as $module => $hooks) {
            $out[] = '### `' . $this->esc($module) . '`';
            $out[] = '';
            $out[] = '| Hook | Runtime | Kind | Regs | Fires | Core | Files |';
            $out[] = '| --- | --- | --- | ---: | ---: | --- | --- |';
            usort($hooks, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));
            foreach ($hooks as $hook) {
                $files = implode('<br>', array_map(fn (string $f): string => '`' . $this->esc($f) . '`', array_slice($hook['files'], 0, 2)));
                $out[] = '| `' . $this->esc($hook['name']) . '` | ' . $hook['runtime'] . ' | ' . $hook['kind'] . ' | ' . $hook['counts']['registrations'] . ' | ' . $hook['counts']['fires'] . ' | ' . ($hook['core'] ? 'yes' : '') . ' | ' . $files . ' |';
            }
            $out[] = '';
        }

        return implode("\n", $out) . "\n";
    }

    /** @param list<string> $out */
    private function dynamic(array &$out, array $model): void
    {
        $rows = $model['diagnostics']['dynamic'];
        $out[] = '### Dynamic / unresolved (' . count($rows) . ')';
        $out[] = '';
        if ($rows === []) {
            $out[] = 'None.';
            $out[] = '';
            return;
        }
        $out[] = '| Runtime | Op | Hook / family | Expression | File |';
        $out[] = '| --- | --- | --- | --- | --- |';
        foreach (array_slice($rows, 0, 200) as $row) {
            $out[] = '| ' . $row['runtime'] . ' | ' . $this->esc($row['op']) . ' | `' . $this->esc($row['hook']) . '` | `' . $this->esc(Util::truncate((string) $row['expression'], 120)) . '` | `' . $this->esc($row['file'] . ':' . $row['line']) . '` |';
        }
        $out[] = '';
    }

    /** @param list<string> $out */
    private function orphaned(array &$out, array $model): void
    {
        $rows = $model['diagnostics']['orphaned'];
        $out[] = '### Registered but not fired in this repo (' . count($rows) . ')';
        $out[] = '';
        if ($rows === []) {
            $out[] = 'None.';
            $out[] = '';
            return;
        }
        $out[] = 'A listener whose hook is not fired anywhere in this repository (it may be fired by WordPress core or another plugin; core hooks are excluded).';
        $out[] = '';
        $out[] = '| Hook | Runtime | Kind | Registrations | Files | Callbacks |';
        $out[] = '| --- | --- | --- | ---: | --- | --- |';
        foreach (array_slice($rows, 0, 200) as $row) {
            $out[] = '| `' . $this->esc($row['name']) . '` | ' . $row['runtime'] . ' | ' . $row['kind'] . ' | ' . $row['registrations'] . ' | ' . $this->files($row['files']) . ' | ' . $this->esc(implode(', ', $row['callbacks'])) . ' |';
        }
        $out[] = '';
    }

    /** @param list<string> $out */
    private function unheard(array &$out, array $model): void
    {
        $rows = $model['diagnostics']['unheard'];
        $out[] = '### Fired but no listener in this repo (' . count($rows) . ')';
        $out[] = '';
        if ($rows === []) {
            $out[] = 'None.';
            $out[] = '';
            return;
        }
        $out[] = 'A `do_action` / `apply_filters` whose hook has no listener here (WordPress core or another plugin may listen; core hooks are excluded).';
        $out[] = '';
        $out[] = '| Hook | Runtime | Kind | Fires | Files | Callers |';
        $out[] = '| --- | --- | --- | ---: | --- | --- |';
        foreach (array_slice($rows, 0, 200) as $row) {
            $out[] = '| `' . $this->esc($row['name']) . '` | ' . $row['runtime'] . ' | ' . $row['kind'] . ' | ' . $row['fires'] . ' | ' . $this->files($row['files']) . ' | ' . $this->esc(implode(', ', $row['callers'])) . ' |';
        }
        $out[] = '';
    }

    /** @param list<string> $out */
    private function undefined(array &$out, array $model): void
    {
        $rows = $model['diagnostics']['undefinedCallbacks'];
        $out[] = '### Unresolved callbacks (' . count($rows) . ')';
        $out[] = '';
        if ($rows === []) {
            $out[] = 'None.';
            $out[] = '';
            return;
        }
        $out[] = 'Callbacks that are not declared in this repository. They may be WordPress core or another plugin; methods missing from an in-repo class are more suspicious.';
        $out[] = '';
        $out[] = '| Runtime | Callback | Kind | Count | Hooks | Sites |';
        $out[] = '| --- | --- | --- | ---: | --- | --- |';
        foreach (array_slice($rows, 0, 200) as $row) {
            $out[] = '| ' . $row['runtime'] . ' | `' . $this->esc($row['callback']) . '` | ' . $row['kind'] . ' | ' . $row['count'] . ' | ' . $this->esc(implode(', ', array_slice($row['hooks'], 0, 8))) . ' | ' . $this->files(array_slice($row['files'], 0, 4)) . ' |';
        }
        $out[] = '';
    }

    /** @param list<string> $out */
    private function collisions(array &$out, array $model): void
    {
        $rows = $model['diagnostics']['priorityCollisions'];
        $out[] = '### Priority collisions (' . count($rows) . ')';
        $out[] = '';
        if ($rows === []) {
            $out[] = 'None.';
            $out[] = '';
            return;
        }
        $out[] = 'These are not necessarily bugs; they show same-priority callbacks whose order is registration order.';
        $out[] = '';
        $out[] = '| Hook | Runtime | Priority | Callbacks |';
        $out[] = '| --- | --- | ---: | --- |';
        foreach (array_slice($rows, 0, 200) as $row) {
            $callbacks = array_map(static fn (array $c): string => $c['callback'] . ' @ ' . $c['file'] . ':' . $c['line'], $row['callbacks']);
            $out[] = '| `' . $this->esc($row['hook']) . '` | ' . $row['runtime'] . ' | ' . $row['priority'] . ' | ' . $this->esc(implode('<br>', $callbacks)) . ' |';
        }
        $out[] = '';
    }

    /** @param list<string> $out */
    private function crossRuntime(array &$out, array $model): void
    {
        $rows = $model['diagnostics']['crossRuntime'];
        $out[] = '### Names used in both PHP and JS (' . count($rows) . ')';
        $out[] = '';
        if ($rows === []) {
            $out[] = 'None.';
            $out[] = '';
            return;
        }
        $out[] = 'The same hook name exists in the PHP and JavaScript hook systems. They are separate runtimes; make sure that is intentional.';
        $out[] = '';
        $out[] = '| Name |';
        $out[] = '| --- |';
        foreach ($rows as $row) {
            $out[] = '| `' . $this->esc($row['name']) . '` |';
        }
        $out[] = '';
    }

    /** @param list<string> $out */
    private function typos(array &$out, array $model): void
    {
        $rows = $model['diagnostics']['possibleTypos'];
        $out[] = '### Possible core-hook typos (' . count($rows) . ')';
        $out[] = '';
        if ($rows === []) {
            $out[] = 'None.';
            $out[] = '';
            return;
        }
        $out[] = 'Hooks that are not core and are not wired in this repo, but are one or two characters from a core hook name.';
        $out[] = '';
        $out[] = '| Hook | Runtime | Suggestions |';
        $out[] = '| --- | --- | --- |';
        foreach (array_slice($rows, 0, 100) as $row) {
            $suggestions = array_map(static fn (array $s): string => $s['name'] . ' (' . $s['distance'] . ')', $row['suggestions']);
            $out[] = '| `' . $this->esc($row['name']) . '` | ' . $row['runtime'] . ' | ' . $this->esc(implode(', ', $suggestions)) . ' |';
        }
        $out[] = '';
    }

    /** @param list<string> $out */
    private function parseErrors(array &$out, array $model): void
    {
        $rows = $model['diagnostics']['parseErrors'];
        $out[] = '### Parse errors (' . count($rows) . ')';
        $out[] = '';
        if ($rows === []) {
            $out[] = 'None.';
            $out[] = '';
            return;
        }
        $out[] = '| File | Error |';
        $out[] = '| --- | --- |';
        foreach (array_slice($rows, 0, 50) as $row) {
            $out[] = '| `' . $this->esc($row['file']) . '` | ' . $this->esc($row['message']) . ' |';
        }
        $out[] = '';
    }

    /** @param list<string> $files */
    private function files(array $files): string
    {
        return implode('<br>', array_map(fn (string $f): string => '`' . $this->esc($f) . '`', $files));
    }

    private function esc(string $value): string
    {
        return str_replace(['|', "\n"], ['\\|', ' '], $value);
    }
}
