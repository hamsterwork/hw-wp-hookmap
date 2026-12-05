<?php
declare(strict_types=1);

namespace Hamsterwork\HwWpHookmap;

final class Scanner
{
    public const VERSION = '0.1.0';

    /**
     * @return array<string, mixed>
     */
    public function scan(Config $config): array
    {
        $started = microtime(true);
        $core = new CoreHooks();
        $index = new SymbolIndex();

        $php = [
            'files' => 0,
            'registrations' => [],
            'removals' => [],
            'fires' => [],
            'mentions' => [],
            'dynamics' => [],
            'errors' => [],
        ];
        if ($config->php) {
            $extractor = new PhpExtractor($index, $core);
            $php = $extractor->scan($config);
            $php['errors'] = $extractor->parseErrors;
        }

        $js = [
            'files' => 0,
            'registrations' => [],
            'removals' => [],
            'fires' => [],
            'mentions' => [],
            'dynamics' => [],
            'errors' => [],
        ];
        if ($config->js) {
            $js = (new JsExtractor())->scan($config);
        }

        $hooks = [];
        $this->merge($hooks, $php['registrations'], 'registrations', $core);
        $this->merge($hooks, $php['removals'], 'removals', $core);
        $this->merge($hooks, $php['fires'], 'fires', $core);
        $this->merge($hooks, $php['mentions'], 'mentions', $core);
        $this->merge($hooks, $js['registrations'], 'registrations', $core);
        $this->merge($hooks, $js['removals'], 'removals', $core);
        $this->merge($hooks, $js['fires'], 'fires', $core);
        $this->merge($hooks, $js['mentions'], 'mentions', $core);

        foreach ($hooks as &$hook) {
            usort($hook['registrations'], static fn (array $a, array $b): int => [$a['priority'], $a['callback']['display']] <=> [$b['priority'], $b['callback']['display']]);
            usort($hook['removals'], static fn (array $a, array $b): int => [$a['priority'], $a['file'], $a['line']] <=> [$b['priority'], $b['file'], $b['line']]);
            usort($hook['fires'], static fn (array $a, array $b): int => [$a['file'], $a['line']] <=> [$b['file'], $b['line']]);
            $hook['modules'] = array_values(array_unique($hook['modules']));
            sort($hook['modules']);
            $hook['files'] = array_values(array_unique($hook['files']));
            sort($hook['files']);
            $hook['counts'] = [
                'registrations' => count($hook['registrations']),
                'removals' => count($hook['removals']),
                'fires' => count($hook['fires']),
                'mentions' => count($hook['mentions']),
            ];
        }
        unset($hook);
        uasort($hooks, static fn (array $a, array $b): int => strcmp($a['runtime'] . ':' . $a['name'], $b['runtime'] . ':' . $b['name']));

        $dynamics = array_merge($php['dynamics'], $js['dynamics']);
        $diagnostics = $this->diagnostics($hooks, $dynamics, $php['errors'], $core);

        $counts = [
            'hooks' => count($hooks),
            'phpHooks' => count(array_filter($hooks, static fn (array $h): bool => $h['runtime'] === 'php')),
            'jsHooks' => count(array_filter($hooks, static fn (array $h): bool => $h['runtime'] === 'js')),
            'registrations' => count($php['registrations']) + count($js['registrations']),
            'phpRegistrations' => count($php['registrations']),
            'jsRegistrations' => count($js['registrations']),
            'removals' => count($php['removals']) + count($js['removals']),
            'fires' => count($php['fires']) + count($js['fires']),
            'phpFires' => count($php['fires']),
            'jsFires' => count($js['fires']),
            'dynamic' => count($dynamics),
            'coreHooks' => count(array_filter($hooks, static fn (array $h): bool => $h['core'] === true)),
            'orphaned' => count($diagnostics['orphaned']),
            'unheard' => count($diagnostics['unheard']),
            'undefinedCallbacks' => count($diagnostics['undefinedCallbacks']),
            'priorityCollisions' => count($diagnostics['priorityCollisions']),
            'crossRuntime' => count($diagnostics['crossRuntime']),
            'parseErrors' => count($php['errors']),
        ];

        $modules = [];
        foreach ($hooks as $hook) {
            foreach ([['registrations', $hook['registrations']], ['fires', $hook['fires']]] as [$kind, $rows]) {
                foreach ($rows as $row) {
                    $module = $row['module'];
                    $modules[$module] ??= ['module' => $module, 'hooks' => [], 'registrations' => 0, 'fires' => 0, 'files' => []];
                    $modules[$module]['hooks'][$hook['id']] = true;
                    if ($kind === 'registrations') {
                        $modules[$module]['registrations']++;
                    } else {
                        $modules[$module]['fires']++;
                    }
                    $modules[$module]['files'][$row['file']] = true;
                }
            }
        }
        foreach ($modules as &$module) {
            $module['hooks'] = count($module['hooks']);
            $module['files'] = count($module['files']);
        }
        unset($module);
        uasort($modules, static fn (array $a, array $b): int => [$b['registrations'] + $b['fires'], $a['module']] <=> [$a['registrations'] + $a['fires'], $b['module']]);

        return [
            'meta' => [
                'tool' => 'hw-wp-hookmap',
                'version' => self::VERSION,
                'generatedAt' => gmdate('c'),
                'durationMs' => (int) round((microtime(true) - $started) * 1000),
                'root' => $config->root,
                'config' => $config->path,
                'files' => ['php' => (int) $php['files'], 'js' => (int) $js['files']],
                'counts' => $counts,
                'configResolved' => $config->toArray(),
            ],
            'hooks' => $hooks,
            'modules' => $modules,
            'diagnostics' => $diagnostics,
        ];
    }

    /**
     * @param array<string, array<string, mixed>> $hooks
     * @param list<array<string, mixed>> $records
     */
    private function merge(array &$hooks, array $records, string $bucket, CoreHooks $core): void
    {
        foreach ($records as $record) {
            $runtime = (string) ($record['runtime'] ?? 'php');
            $name = (string) $record['hook'];
            $id = $runtime . ':' . $name;
            if (!isset($hooks[$id])) {
                $hooks[$id] = [
                    'id' => $id,
                    'name' => $name,
                    'runtime' => $runtime,
                    'kind' => (string) ($record['kind'] ?? 'unknown'),
                    'core' => (bool) ($record['core'] ?? false),
                    'family' => $record['family'] !== null,
                    'description' => $runtime === 'php' ? $core->description($name) : null,
                    'registrations' => [],
                    'removals' => [],
                    'fires' => [],
                    'mentions' => [],
                    'modules' => [],
                    'files' => [],
                ];
            }
            $hook = &$hooks[$id];
            if ($record['kind'] !== $hook['kind'] && $hook['kind'] !== 'mixed') {
                $hook['kind'] = $hook['kind'] === 'unknown' ? $record['kind'] : 'mixed';
            }
            $hook['core'] = $hook['core'] || (bool) ($record['core'] ?? false);
            $hook[$bucket][] = $record;
            $hook['modules'][] = $record['module'] ?? Util::moduleOf((string) $record['file']);
            $hook['files'][] = $record['file'];
            unset($hook);
        }
    }

    /**
     * @param array<string, array<string, mixed>> $hooks
     * @param list<array<string, mixed>> $dynamics
     * @param list<array{file: string, message: string}> $parseErrors
     * @return array<string, list<array<string, mixed>>>
     */
    private function diagnostics(array $hooks, array $dynamics, array $parseErrors, CoreHooks $core): array
    {
        $orphaned = [];
        $unheard = [];
        $undefined = [];
        $collisions = [];
        $crossRuntime = [];
        $byName = [];

        foreach ($hooks as $hook) {
            $byName[$hook['name']][$hook['runtime']] = true;
            $regs = $hook['counts']['registrations'];
            $fires = $hook['counts']['fires'];
            if (!$hook['family'] && $regs > 0 && $fires === 0 && !$hook['core'] && !$this->coreLike($hook['name'])) {
                $orphaned[] = $this->diagnosticHook($hook, 'not fired in this repository');
            }
            if (!$hook['family'] && $fires > 0 && $regs === 0 && $hook['counts']['removals'] === 0 && !$hook['core'] && !$this->coreLike($hook['name'])) {
                $unheard[] = $this->diagnosticHook($hook, 'no listener in this repository');
            }
            foreach ($hook['registrations'] as $registration) {
                $callback = $registration['callback'];
                if (($callback['defined'] ?? true) === false && !in_array($callback['kind'], ['closure', 'arrow', 'variable', 'unknown'], true)) {
                    $key = $hook['runtime'] . ':' . $callback['display'];
                    $undefined[$key] ??= [
                        'runtime' => $hook['runtime'],
                        'callback' => $callback['display'],
                        'kind' => $callback['kind'],
                        'hooks' => [],
                        'files' => [],
                        'count' => 0,
                    ];
                    $undefined[$key]['hooks'][] = $hook['name'];
                    $undefined[$key]['files'][] = $registration['file'] . ':' . $registration['line'];
                    $undefined[$key]['count']++;
                }
            }
            $byPriority = [];
            foreach ($hook['registrations'] as $registration) {
                $byPriority[(int) $registration['priority']][] = $registration;
            }
            foreach ($byPriority as $priority => $rows) {
                if (count($rows) < 2) {
                    continue;
                }
                $collisions[] = [
                    'runtime' => $hook['runtime'],
                    'hook' => $hook['name'],
                    'priority' => $priority,
                    'count' => count($rows),
                    'callbacks' => array_map(static fn (array $r): array => [
                        'callback' => $r['callback']['display'],
                        'file' => $r['file'],
                        'line' => $r['line'],
                    ], $rows),
                ];
            }
        }

        foreach ($undefined as &$entry) {
            $entry['hooks'] = Util::unique($entry['hooks']);
            $entry['files'] = Util::unique($entry['files']);
        }
        unset($entry);

        foreach ($byName as $name => $runtimes) {
            if (isset($runtimes['php'], $runtimes['js'])) {
                $crossRuntime[] = ['name' => $name];
            }
        }

        $possibleTypos = [];
        $coreNames = [];
        foreach ($core->names() as $name) {
            $coreNames[strtolower($name)] = $name;
        }
        foreach (array_merge($orphaned, $unheard) as $entry) {
            $name = $entry['name'];
            if (str_contains($name, '*') || $this->coreLike($name) || strlen($name) < 4) {
                continue;
            }
            $lower = strtolower($name);
            $best = [];
            foreach ($coreNames as $coreLower => $coreName) {
                if (abs(strlen($coreLower) - strlen($lower)) > 2) {
                    continue;
                }
                $distance = levenshtein($lower, $coreLower);
                if ($distance > 0 && $distance <= 2) {
                    $best[] = ['name' => $coreName, 'distance' => $distance];
                }
            }
            if ($best === []) {
                continue;
            }
            usort($best, static fn (array $a, array $b): int => $a['distance'] <=> $b['distance']);
            $possibleTypos[] = [
                'name' => $name,
                'runtime' => $entry['runtime'],
                'suggestions' => array_slice($best, 0, 3),
            ];
        }

        usort($orphaned, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));
        usort($unheard, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));
        usort($collisions, static fn (array $a, array $b): int => [$a['hook'], $a['priority']] <=> [$b['hook'], $b['priority']]);
        usort($crossRuntime, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));
        usort($possibleTypos, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));
        uasort($undefined, static fn (array $a, array $b): int => [$b['count'], $a['callback']] <=> [$a['count'], $b['callback']]);

        return [
            'dynamic' => $dynamics,
            'orphaned' => $orphaned,
            'unheard' => $unheard,
            'undefinedCallbacks' => array_values($undefined),
            'priorityCollisions' => $collisions,
            'crossRuntime' => $crossRuntime,
            'possibleTypos' => $possibleTypos,
            'parseErrors' => $parseErrors,
        ];
    }

    private function coreLike(string $name): bool
    {
        foreach ([
            'save_post_*',
            'edit_post_*',
            'delete_post_*',
            'manage_*_columns',
            'manage_*_custom_column',
            'manage_edit-*_columns',
            'wp_ajax_*',
            'wp_ajax_nopriv_*',
            'admin_post_*',
            'admin_post_nopriv_*',
            '*_edit_form_fields',
            '*_add_form_fields',
            'create_*',
            'edited_*',
            'deleted_term',
            'get_*_metadata',
            'update_*_metadata',
            'delete_*_metadata',
            'added_*_meta',
            'updated_*_meta',
            'deleted_*_meta',
        ] as $pattern) {
            if (fnmatch($pattern, $name)) {
                return true;
            }
        }
        return false;
    }

    /** @return array<string, mixed> */
    private function diagnosticHook(array $hook, string $reason): array
    {
        return [
            'name' => $hook['name'],
            'runtime' => $hook['runtime'],
            'kind' => $hook['kind'],
            'reason' => $reason,
            'registrations' => $hook['counts']['registrations'],
            'fires' => $hook['counts']['fires'],
            'files' => array_slice($hook['files'], 0, 10),
            'callbacks' => array_map(static fn (array $r): string => $r['callback']['display'], array_slice($hook['registrations'], 0, 10)),
            'callers' => array_map(static fn (array $r): string => $r['caller'] . ' @ ' . $r['file'] . ':' . $r['line'], array_slice($hook['fires'], 0, 10)),
        ];
    }
}
