<?php
declare(strict_types=1);

namespace Hamsterwork\HwWpHookmap;

final class JsExtractor
{
    private const OPS = [
        'addAction' => ['kind' => 'action', 'mode' => 'register'],
        'addFilter' => ['kind' => 'filter', 'mode' => 'register'],
        'removeAction' => ['kind' => 'action', 'mode' => 'remove'],
        'removeFilter' => ['kind' => 'filter', 'mode' => 'remove'],
        'doAction' => ['kind' => 'action', 'mode' => 'fire'],
        'applyFilters' => ['kind' => 'filter', 'mode' => 'fire'],
    ];

    /**
     * @return array{
     *   files: int,
     *   registrations: list<array<string, mixed>>,
     *   removals: list<array<string, mixed>>,
     *   fires: list<array<string, mixed>>,
     *   mentions: list<array<string, mixed>>,
     *   dynamics: list<array<string, mixed>>
     * }
     */
    public function scan(Config $config): array
    {
        $root = $config->root;
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if (!$file->isFile()) {
                continue;
            }
            $absolute = Util::normalize($file->getPathname());
            $relative = Util::relative($root, $absolute);
            $ext = strtolower(pathinfo($relative, PATHINFO_EXTENSION));
            if (!in_array($ext, ['js', 'jsx', 'ts', 'tsx', 'mjs', 'cjs'], true)) {
                continue;
            }
            if (str_ends_with(strtolower($relative), '.min.js')) {
                continue;
            }
            if (!$this->included($relative, $config->include) || Util::matches($relative, $config->exclude)) {
                continue;
            }
            if ($file->getSize() > 4 * 1024 * 1024) {
                continue;
            }
            $files[] = ['absolute' => $absolute, 'relative' => $relative];
        }
        usort($files, static fn (array $a, array $b): int => strcmp($a['relative'], $b['relative']));

        $definitions = [];
        $fileImports = [];
        foreach ($files as $file) {
            $code = (string) file_get_contents($file['absolute']);
            $fileImports[$file['relative']] = $this->imports($code);
            foreach ($this->definitions($code, $file['relative']) as $name => $definition) {
                $definitions[$name] ??= $definition;
            }
        }

        $registrations = [];
        $removals = [];
        $fires = [];
        $mentions = [];
        $dynamics = [];

        foreach ($files as $file) {
            $code = (string) file_get_contents($file['absolute']);
            $relative = $file['relative'];
            $imports = $fileImports[$relative] ?? [];
            $calls = $this->findCalls($code, $imports);
            foreach ($calls as $call) {
                $op = $call['op'];
                $meta = self::OPS[$op];
                $args = $this->parseArgs($code, $call['argsStart']);
                if ($args === []) {
                    continue;
                }
                $hook = $this->hook($args[0]);
                $expression = Util::truncate($args[0]);
                $dynamic = $hook['dynamic'];
                $hookName = $dynamic ? ($hook['family'] ?? $hook['value'] ?? '*') : ($hook['value'] ?? '*');
                $base = [
                    'runtime' => 'js',
                    'hook' => $hookName,
                    'family' => $hook['family'],
                    'expression' => $expression,
                    'kind' => $meta['kind'],
                    'file' => $relative,
                    'line' => $call['line'],
                    'module' => Util::moduleOf($relative),
                    'confidence' => $hook['confidence'],
                    'dynamic' => $dynamic,
                    'core' => false,
                ];
                if ($dynamic) {
                    $dynamics[] = [
                        'runtime' => 'js',
                        'op' => $op,
                        'hook' => $hookName,
                        'family' => $hook['family'],
                        'expression' => $expression,
                        'file' => $relative,
                        'line' => $call['line'],
                        'confidence' => $hook['confidence'],
                    ];
                }

                if ($meta['mode'] === 'fire') {
                    $base['function'] = $op;
                    $base['caller'] = $this->caller($code, $call['offset'], $relative);
                    $fires[] = $base;
                    continue;
                }

                [$namespace, $callbackRaw, $priorityRaw] = $this->registrationArgs($args);
                $callback = $this->callback($callbackRaw, $relative, $call['line'], $definitions);
                if ($callback['kind'] === 'missing' && str_starts_with($op, 'remove')) {
                    $callback = [
                        'kind' => 'namespace',
                        'display' => $namespace !== null ? '(all callbacks in namespace ' . $namespace . ')' : '(all callbacks)',
                        'raw' => '',
                        'defined' => true,
                        'definition' => null,
                    ];
                }
                if ($callback['kind'] !== 'namespace' && $callback['defined'] === false && $callback['kind'] !== 'closure' && $callback['kind'] !== 'arrow') {
                    $dynamics[] = [
                        'runtime' => 'js',
                        'op' => $op,
                        'hook' => $hookName,
                        'family' => $hook['family'],
                        'expression' => $expression,
                        'callback' => $callback['display'],
                        'file' => $relative,
                        'line' => $call['line'],
                        'confidence' => 'dynamic',
                    ];
                    $base['dynamicCallback'] = true;
                }
                $base['function'] = $op;
                $base['callback'] = $callback;
                $base['namespace'] = $namespace;
                $base['priority'] = is_numeric($priorityRaw) ? (int) $priorityRaw : 10;
                if ($meta['mode'] === 'remove') {
                    $removals[] = $base;
                } else {
                    $registrations[] = $base;
                }
            }
        }

        return [
            'files' => count($files),
            'registrations' => $registrations,
            'removals' => $removals,
            'fires' => $fires,
            'mentions' => $mentions,
            'dynamics' => $dynamics,
        ];
    }

    /** @param list<string> $include */
    private function included(string $relative, array $include): bool
    {
        foreach ($include as $pattern) {
            if ($pattern === '.' || $pattern === '' || Util::matches($relative, [$pattern])) {
                return true;
            }
        }
        return false;
    }

    /** @return array<string, string> local name => imported hook function */
    private function imports(string $code): array
    {
        $out = [];
        if (preg_match_all('/import\s*\{([^}]*)\}\s*from\s*[\'"](?:@wordpress\/hooks)[\'"]/u', $code, $matches)) {
            foreach ($matches[1] as $list) {
                foreach (explode(',', $list) as $part) {
                    $part = trim($part);
                    if ($part === '') {
                        continue;
                    }
                    if (preg_match('/^([A-Za-z_$][\w$]*)\s+as\s+([A-Za-z_$][\w$]*)$/', $part, $alias)) {
                        $out[$alias[2]] = $alias[1];
                    } else {
                        $out[$part] = $part;
                    }
                }
            }
        }
        if (preg_match_all('/const\s*\{([^}]*)\}\s*=\s*wp\.hooks/u', $code, $matches)) {
            foreach ($matches[1] as $list) {
                foreach (explode(',', $list) as $part) {
                    $part = trim($part);
                    if ($part === '') {
                        continue;
                    }
                    if (preg_match('/^([A-Za-z_$][\w$]*)\s*:\s*([A-Za-z_$][\w$]*)$/', $part, $alias)) {
                        $out[$alias[2]] = $alias[1];
                    } else {
                        $out[$part] = $part;
                    }
                }
            }
        }
        return $out;
    }

    /** @return array<string, array{file: string, line: int}> */
    private function definitions(string $code, string $relative): array
    {
        $out = [];
        $patterns = [
            '/\bfunction\s+([A-Za-z_$][\w$]*)\s*\(/',
            '/\b(?:const|let|var)\s+([A-Za-z_$][\w$]*)\s*=\s*(?:async\s*)?(?:function\b|\()/',
        ];
        foreach ($patterns as $pattern) {
            if (preg_match_all($pattern, $code, $matches, PREG_OFFSET_CAPTURE)) {
                foreach ($matches[1] as $match) {
                    $name = $match[0];
                    $offset = $match[1];
                    if (isset($out[$name])) {
                        continue;
                    }
                    $out[$name] = ['file' => $relative, 'line' => substr_count(substr($code, 0, $offset), "\n") + 1];
                }
            }
        }
        return $out;
    }

    /**
     * @param array<string, string> $imports
     * @return list<array{op: string, offset: int, argsStart: int, line: int}>
     */
    private function findCalls(string $code, array $imports): array
    {
        $calls = [];
        $pattern = '/(?<![\w$.])wp\s*\.\s*hooks\s*\.\s*(addAction|addFilter|doAction|applyFilters|removeAction|removeFilter)\s*\(/u';
        if (preg_match_all($pattern, $code, $matches, PREG_OFFSET_CAPTURE)) {
            foreach ($matches[0] as $i => $match) {
                $calls[] = [
                    'op' => $matches[1][$i][0],
                    'offset' => $match[1],
                    'argsStart' => $match[1] + strlen($match[0]),
                    'line' => substr_count(substr($code, 0, $match[1]), "\n") + 1,
                ];
            }
        }
        if ($imports !== []) {
            $names = [];
            foreach ($imports as $local => $original) {
                if (isset(self::OPS[$original])) {
                    $names[] = $local;
                }
            }
            if ($names !== []) {
                $bare = '/(?<![\w$.])(' . implode('|', array_map(static fn (string $n): string => preg_quote($n, '/'), $names)) . ')\s*\(/u';
                if (preg_match_all($bare, $code, $matches, PREG_OFFSET_CAPTURE)) {
                    foreach ($matches[0] as $i => $match) {
                        $op = $matches[1][$i][0];
                        if (isset($imports[$op])) {
                            $op = $imports[$op];
                        }
                        if (!isset(self::OPS[$op])) {
                            continue;
                        }
                        $calls[] = [
                            'op' => $op,
                            'offset' => $match[1],
                            'argsStart' => $match[1] + strlen($match[0]),
                            'line' => substr_count(substr($code, 0, $match[1]), "\n") + 1,
                        ];
                    }
                }
            }
        }
        usort($calls, static fn (array $a, array $b): int => $a['offset'] <=> $b['offset']);
        return $calls;
    }

    /** @return list<string> */
    private function parseArgs(string $code, int $pos): array
    {
        $args = [];
        $length = strlen($code);
        $start = $pos;
        $depth = 0;
        $quote = null;
        for ($i = $pos; $i < $length; $i++) {
            $c = $code[$i];
            if ($quote !== null) {
                if ($c === '\\') {
                    $i++;
                    continue;
                }
                if ($quote === '`' && $c === '$' && ($code[$i + 1] ?? '') === '{') {
                    $depth++;
                    $i++;
                    continue;
                }
                if ($quote === '`' && $c === '}' && $depth > 0) {
                    $depth--;
                    continue;
                }
                if ($c === $quote && ($quote !== '`' || $depth === 0)) {
                    $quote = null;
                }
                continue;
            }
            if ($c === '/' && ($code[$i + 1] ?? '') === '/') {
                $i += 2;
                while ($i < $length && $code[$i] !== "\n") {
                    $i++;
                }
                continue;
            }
            if ($c === '/' && ($code[$i + 1] ?? '') === '*') {
                $i += 2;
                while ($i + 1 < $length && !($code[$i] === '*' && $code[$i + 1] === '/')) {
                    $i++;
                }
                $i++;
                continue;
            }
            if ($c === "'" || $c === '"' || $c === '`') {
                $quote = $c;
                continue;
            }
            if ($c === '(' || $c === '[' || $c === '{') {
                $depth++;
                continue;
            }
            if ($c === ')' || $c === ']' || $c === '}') {
                if ($c === ')' && $depth === 0) {
                    $args[] = trim(substr($code, $start, $i - $start));
                    return array_values(array_filter($args, static fn (string $a): bool => $a !== ''));
                }
                $depth--;
                continue;
            }
            if ($c === ',' && $depth === 0) {
                $args[] = trim(substr($code, $start, $i - $start));
                $start = $i + 1;
            }
        }
        return array_values(array_filter($args, static fn (string $a): bool => $a !== ''));
    }

    /** @return array{0: ?string, 1: string, 2: ?string} */
    private function registrationArgs(array $args): array
    {
        $namespace = $this->stringLiteral($args[1] ?? '');
        $callback = $args[2] ?? '';
        $priority = $args[3] ?? null;
        if ($callback === '' || !$this->looksCallable($callback)) {
            if ($this->looksCallable($args[1] ?? '')) {
                $callback = $args[1];
                $namespace = null;
                $priority = $args[2] ?? null;
            }
        }
        return [$namespace, $callback, $priority];
    }

    private function looksCallable(string $raw): bool
    {
        $raw = trim($raw);
        if ($raw === '') {
            return false;
        }
        if (str_starts_with($raw, 'function') || str_starts_with($raw, 'async function')) {
            return true;
        }
        if (str_contains($raw, '=>')) {
            return true;
        }
        return (bool) preg_match('/^[A-Za-z_$][\w$]*(?:\.[A-Za-z_$][\w$]*)*$/', $raw);
    }

    /** @return array{value: ?string, family: ?string, confidence: string, dynamic: bool} */
    private function hook(string $raw): array
    {
        $raw = trim($raw);
        $literal = $this->stringLiteral($raw);
        if ($literal !== null) {
            return ['value' => $literal, 'family' => null, 'confidence' => 'literal', 'dynamic' => false];
        }
        if (str_starts_with($raw, '`') && str_ends_with($raw, '`')) {
            $template = substr($raw, 1, -1);
            $family = preg_replace('/\$\{[^}]*\}/', '*', $template);
            $family = $family !== null ? preg_replace('/\*+/', '*', $family) : null;
            return ['value' => null, 'family' => $family, 'confidence' => 'family', 'dynamic' => true];
        }
        if (preg_match('/^([\'"])(.*?)\1\s*\+\s*/s', $raw, $m)) {
            $prefix = $m[2];
            $family = $prefix . '*';
            return ['value' => null, 'family' => $family, 'confidence' => 'family', 'dynamic' => true];
        }
        return ['value' => null, 'family' => '*', 'confidence' => 'dynamic', 'dynamic' => true];
    }

    private function stringLiteral(string $raw): ?string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }
        $quote = $raw[0];
        if (($quote === "'" || $quote === '"') && str_ends_with($raw, $quote) && strlen($raw) >= 2) {
            $inner = substr($raw, 1, -1);
            if (str_contains($inner, '\\')) {
                return stripcslashes($inner);
            }
            return $inner;
        }
        if ($quote === '`' && str_ends_with($raw, '`') && !str_contains($raw, '${')) {
            return substr($raw, 1, -1);
        }
        return null;
    }

    private function callback(string $raw, string $file, int $line, array $definitions): array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return ['kind' => 'missing', 'display' => '(missing)', 'raw' => '', 'defined' => false, 'definition' => null];
        }
        if (str_starts_with($raw, 'function') || str_starts_with($raw, 'async function')) {
            $name = null;
            if (preg_match('/^(?:async\s+)?function\s+([A-Za-z_$][\w$]*)/', $raw, $m)) {
                $name = $m[1];
            }
            $display = ($name !== null ? $name : '{closure}') . '@' . $file . ':' . $line;
            return [
                'kind' => 'closure',
                'display' => $display,
                'raw' => Util::truncate($raw),
                'defined' => true,
                'definition' => ['file' => $file, 'line' => $line],
            ];
        }
        if (str_contains($raw, '=>')) {
            return [
                'kind' => 'arrow',
                'display' => '{arrow}@' . $file . ':' . $line,
                'raw' => Util::truncate($raw),
                'defined' => true,
                'definition' => ['file' => $file, 'line' => $line],
            ];
        }
        if (preg_match('/^[A-Za-z_$][\w$]*(?:\.[A-Za-z_$][\w$]*)*$/', $raw)) {
            $name = $raw;
            $lookup = str_contains($raw, '.') ? explode('.', $raw)[0] : $raw;
            $definition = $definitions[$lookup] ?? null;
            return [
                'kind' => 'function',
                'display' => $name,
                'function' => $name,
                'raw' => $name,
                'defined' => $definition !== null,
                'definition' => $definition,
            ];
        }
        return [
            'kind' => 'unknown',
            'display' => Util::truncate($raw),
            'raw' => Util::truncate($raw),
            'defined' => false,
            'definition' => null,
        ];
    }

    private function caller(string $code, int $offset, string $file): string
    {
        $before = substr($code, 0, $offset);
        $patterns = [
            '/function\s+([A-Za-z_$][\w$]*)\s*\([^)]*\)\s*\{[^{}]*$/s',
            '/(?:const|let|var)\s+([A-Za-z_$][\w$]*)\s*=\s*(?:async\s*)?(?:function\b|\()/s',
            '/([A-Za-z_$][\w$]*)\s*\([^)]*\)\s*\{[^{}]*$/s',
        ];
        foreach ($patterns as $pattern) {
            if (preg_match_all($pattern, $before, $matches, PREG_OFFSET_CAPTURE)) {
                $last = end($matches[1]);
                if ($last !== false) {
                    return $last[0];
                }
            }
        }
        return '{' . $file . '}';
    }
}
