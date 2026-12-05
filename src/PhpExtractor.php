<?php
declare(strict_types=1);

namespace Hamsterwork\HwWpHookmap;

use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard as PrettyPrinter;

final class PhpExtractor
{
    private const OPS = [
        'add_action' => ['kind' => 'action', 'mode' => 'register'],
        'add_filter' => ['kind' => 'filter', 'mode' => 'register'],
        'remove_action' => ['kind' => 'action', 'mode' => 'remove'],
        'remove_filter' => ['kind' => 'filter', 'mode' => 'remove'],
        'do_action' => ['kind' => 'action', 'mode' => 'fire'],
        'apply_filters' => ['kind' => 'filter', 'mode' => 'fire'],
        'has_action' => ['kind' => 'action', 'mode' => 'mention'],
        'has_filter' => ['kind' => 'filter', 'mode' => 'mention'],
        'did_action' => ['kind' => 'action', 'mode' => 'mention'],
        'doing_action' => ['kind' => 'action', 'mode' => 'mention'],
        'doing_filter' => ['kind' => 'filter', 'mode' => 'mention'],
    ];

    private Parser $parser;
    private PrettyPrinter $printer;
    private SymbolIndex $index;
    private CoreHooks $core;

    /** @var list<array{file: string, message: string}> */
    public array $parseErrors = [];

    public function __construct(SymbolIndex $index, CoreHooks $core)
    {
        $factory = new ParserFactory();
        $this->parser = $factory->createForNewestSupportedVersion();
        $this->printer = new PrettyPrinter();
        $this->index = $index;
        $this->core = $core;
    }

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
        $files = $this->discover($config);
        foreach ($files as $file) {
            $ast = $this->parse($file['absolute'], $file['relative']);
            if ($ast !== null) {
                $this->index->addFile($file['relative'], $ast);
            }
        }

        $registrations = [];
        $removals = [];
        $fires = [];
        $mentions = [];
        $dynamics = [];

        foreach ($files as $file) {
            $ast = $this->parse($file['absolute'], $file['relative']);
            if ($ast === null) {
                continue;
            }
            $fileUses = $this->collectUses($ast);
            $ctx = [
                'namespace' => '',
                'class' => null,
                'function' => null,
                'uses' => $fileUses,
                'file' => $file['relative'],
            ];
            $this->walk($ast, $ctx, $registrations, $removals, $fires, $mentions, $dynamics);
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

    /** @return list<array{absolute: string, relative: string}> */
    private function discover(Config $config): array
    {
        $root = $config->root;
        $out = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if (!$file->isFile()) {
                continue;
            }
            $absolute = Util::normalize($file->getPathname());
            $relative = Util::relative($root, $absolute);
            if (!str_ends_with(strtolower($relative), '.php') && !str_ends_with(strtolower($relative), '.phtml')) {
                continue;
            }
            if (!$this->included($relative, $config->include) || Util::matches($relative, $config->exclude)) {
                continue;
            }
            if ($file->getSize() > 4 * 1024 * 1024) {
                continue;
            }
            $out[] = ['absolute' => $absolute, 'relative' => $relative];
        }
        usort($out, static fn (array $a, array $b): int => strcmp($a['relative'], $b['relative']));
        return $out;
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

    private function parse(string $absolute, string $relative): ?array
    {
        try {
            return $this->parser->parse((string) file_get_contents($absolute));
        } catch (Error $error) {
            $this->parseErrors[] = ['file' => $relative, 'message' => $error->getMessage()];
            return null;
        }
    }

    /**
     * @param array<string, mixed> $ctx
     * @param list<array<string, mixed>> $registrations
     * @param list<array<string, mixed>> $removals
     * @param list<array<string, mixed>> $fires
     * @param list<array<string, mixed>> $mentions
     * @param list<array<string, mixed>> $dynamics
     */
    private function walk(
        Node|array $node,
        array $ctx,
        array &$registrations,
        array &$removals,
        array &$fires,
        array &$mentions,
        array &$dynamics
    ): void {
        if (is_array($node)) {
            foreach ($node as $child) {
                if ($child instanceof Node) {
                    $this->walk($child, $ctx, $registrations, $removals, $fires, $mentions, $dynamics);
                }
            }
            return;
        }

        if ($node instanceof Stmt\Namespace_) {
            $ctx['namespace'] = $node->name?->toString() ?? '';
            $ctx['uses'] = $this->mergeUses($ctx['uses'], $this->collectUses($node->stmts));
            $this->walk($node->stmts, $ctx, $registrations, $removals, $fires, $mentions, $dynamics);
            return;
        }

        if ($node instanceof Stmt\ClassLike) {
            if ($node->name !== null) {
                $ctx['class'] = $ctx['namespace'] !== ''
                    ? $ctx['namespace'] . '\\' . $node->name->toString()
                    : $node->name->toString();
            }
            $this->walk($node->stmts, $ctx, $registrations, $removals, $fires, $mentions, $dynamics);
            return;
        }

        if ($node instanceof Stmt\Function_) {
            $ctx['function'] = $ctx['namespace'] !== ''
                ? $ctx['namespace'] . '\\' . $node->name->toString()
                : $node->name->toString();
            $this->walk($node->stmts, $ctx, $registrations, $removals, $fires, $mentions, $dynamics);
            return;
        }

        if ($node instanceof Stmt\ClassMethod) {
            $class = $ctx['class'] ?? '';
            $ctx['function'] = $class !== '' ? $class . '::' . $node->name->toString() : $node->name->toString();
            $this->walk($node->stmts, $ctx, $registrations, $removals, $fires, $mentions, $dynamics);
            return;
        }

        if ($node instanceof Stmt\Use_ || $node instanceof Stmt\GroupUse) {
            return;
        }

        if ($node instanceof Expr\FuncCall) {
            $this->processCall($node, $ctx, $registrations, $removals, $fires, $mentions, $dynamics);
        }

        foreach ($node->getSubNodeNames() as $name) {
            $value = $node->{$name};
            if ($value instanceof Node) {
                $this->walk($value, $ctx, $registrations, $removals, $fires, $mentions, $dynamics);
            } elseif (is_array($value)) {
                $this->walk($value, $ctx, $registrations, $removals, $fires, $mentions, $dynamics);
            }
        }
    }

    /**
     * @param array<string, mixed> $ctx
     * @param list<array<string, mixed>> $registrations
     * @param list<array<string, mixed>> $removals
     * @param list<array<string, mixed>> $fires
     * @param list<array<string, mixed>> $mentions
     * @param list<array<string, mixed>> $dynamics
     */
    private function processCall(
        Expr\FuncCall $call,
        array $ctx,
        array &$registrations,
        array &$removals,
        array &$fires,
        array &$mentions,
        array &$dynamics
    ): void {
        if (!$call->name instanceof Name) {
            return;
        }
        $op = strtolower($call->name->getLast());
        if (!isset(self::OPS[$op])) {
            return;
        }
        $args = $call->getArgs();
        if ($args === []) {
            return;
        }
        $meta = self::OPS[$op];
        $hook = $this->resolveHook($args[0]->value, $ctx);
        $expression = $hook['expression'] ?? $this->printExpr($args[0]->value);
        $confidence = $hook['confidence'];
        $dynamic = $hook['dynamic'];
        $family = $hook['family'];
        $hookName = $dynamic ? ($family ?? $hook['value'] ?? '*') : ($hook['value'] ?? '*');

        $base = [
            'runtime' => 'php',
            'hook' => $hookName,
            'family' => $family,
            'expression' => Util::truncate($expression),
            'kind' => $meta['kind'],
            'file' => $ctx['file'],
            'line' => $call->getStartLine(),
            'module' => Util::moduleOf((string) $ctx['file']),
            'confidence' => $confidence,
            'dynamic' => $dynamic,
            'core' => !$dynamic && $this->core->has($hookName),
        ];

        if ($dynamic) {
            $dynamics[] = [
                'runtime' => 'php',
                'op' => $op,
                'hook' => $hookName,
                'family' => $family,
                'expression' => Util::truncate($expression),
                'file' => $ctx['file'],
                'line' => $call->getStartLine(),
                'confidence' => $confidence,
            ];
        }

        if ($meta['mode'] === 'fire') {
            $base['function'] = $op;
            $base['caller'] = $this->caller($ctx);
            $fires[] = $base;
            return;
        }

        if ($meta['mode'] === 'mention') {
            $base['function'] = $op;
            $mentions[] = $base;
            return;
        }

        $callbackArg = $args[1]->value ?? null;
        $callback = $callbackArg !== null ? $this->resolveCallback($callbackArg, $ctx) : [
            'kind' => 'missing',
            'display' => '(missing)',
            'raw' => '',
            'defined' => false,
            'definition' => null,
        ];
        $base['function'] = $op;
        $base['callback'] = $callback;
        $base['priority'] = isset($args[2]) ? $this->resolveInt($args[2]->value, 10) : 10;
        $base['acceptedArgs'] = isset($args[3]) ? $this->resolveInt($args[3]->value, 1) : 1;

        if (in_array($callback['kind'], ['variable', 'unknown'], true)) {
            $base['dynamicCallback'] = true;
            $dynamics[] = [
                'runtime' => 'php',
                'op' => $op,
                'hook' => $hookName,
                'family' => $family,
                'expression' => Util::truncate($expression),
                'callback' => $callback['display'],
                'file' => $ctx['file'],
                'line' => $call->getStartLine(),
                'confidence' => $callback['defined'] ? 'resolved' : 'dynamic',
            ];
        }

        if ($meta['mode'] === 'remove') {
            $removals[] = $base;
        } else {
            $registrations[] = $base;
        }
    }

    /**
     * @param array<string, mixed> $ctx
     * @return array{value: ?string, family: ?string, confidence: string, dynamic: bool, expression: ?string}
     */
    private function resolveHook(Node $expr, array $ctx): array
    {
        $expression = $this->printExpr($expr);
        [$value, $confidence, $dynamic] = $this->resolveExpr($expr, $ctx);
        if ($value !== null && !$dynamic) {
            return ['value' => $value, 'family' => null, 'confidence' => $confidence, 'dynamic' => false, 'expression' => $expression];
        }
        $template = $value ?? $this->templateOf($expr, $ctx);
        $family = $this->familyOf($template);
        return [
            'value' => $value,
            'family' => $family,
            'confidence' => $family !== null && $family !== '*' ? 'family' : 'dynamic',
            'dynamic' => true,
            'expression' => $expression,
        ];
    }

    /**
     * @param array<string, mixed> $ctx
     * @return array{0: ?string, 1: string, 2: bool}
     */
    private function resolveExpr(Node $expr, array $ctx): array
    {
        if ($expr instanceof Scalar\String_) {
            return [$expr->value, 'literal', false];
        }
        if ($expr instanceof Scalar\Int_) {
            return [(string) $expr->value, 'literal', false];
        }
        if ($expr instanceof Scalar\InterpolatedString) {
            return [$this->templateOf($expr, $ctx), 'family', true];
        }
        if ($expr instanceof Scalar\MagicConst\Namespace_) {
            return [(string) ($ctx['namespace'] ?? ''), 'resolved', false];
        }
        if ($expr instanceof Scalar\MagicConst\Class_) {
            return [(string) ($ctx['class'] ?? ''), 'resolved', false];
        }
        if ($expr instanceof Scalar\MagicConst\Function_) {
            return [(string) ($ctx['function'] ?? ''), 'resolved', false];
        }
        if ($expr instanceof Expr\BinaryOp\Concat) {
            [$left, $lc, $ld] = $this->resolveExpr($expr->left, $ctx);
            [$right, $rc, $rd] = $this->resolveExpr($expr->right, $ctx);
            if ($left !== null && $right !== null && !$ld && !$rd) {
                return [$left . $right, $lc === 'literal' && $rc === 'literal' ? 'literal' : 'resolved', false];
            }
            $template = ($left ?? $this->templateOf($expr->left, $ctx)) . ($right ?? $this->templateOf($expr->right, $ctx));
            return [$template, 'family', true];
        }
        if ($expr instanceof Expr\ClassConstFetch) {
            $class = $this->classFromExpr($expr->class, $ctx);
            if (!$expr->name instanceof Node\Identifier) {
                return [null, 'dynamic', true];
            }
            $constant = $expr->name->toString();
            if (strtolower($constant) === 'class') {
                return [$class, 'resolved', false];
            }
            if ($class !== null) {
                $value = $this->index->constant($class, $constant);
                if ($value !== null) {
                    return [$value, 'resolved', false];
                }
            }
            return [null, 'dynamic', true];
        }
        if ($expr instanceof Expr\ConstFetch) {
            $name = $expr->name->toString();
            $lower = strtolower($name);
            if ($lower === 'true') {
                return ['1', 'literal', false];
            }
            if (in_array($lower, ['false', 'null'], true)) {
                return ['', 'literal', false];
            }
            $fqn = ($ctx['namespace'] ?? '') !== '' ? $ctx['namespace'] . '\\' . $name : $name;
            $value = $this->index->constants[$fqn] ?? null;
            if ($value !== null) {
                return [$value, 'resolved', false];
            }
            return [null, 'dynamic', true];
        }
        return [null, 'dynamic', true];
    }

    /**
     * @param array<string, mixed> $ctx
     */
    private function templateOf(Node $expr, array $ctx): string
    {
        if ($expr instanceof Scalar\String_) {
            return $expr->value;
        }
        if ($expr instanceof Scalar\InterpolatedString) {
            $out = '';
            foreach ($expr->parts as $part) {
                if (is_string($part)) {
                    $out .= $part;
                } elseif ($part instanceof \PhpParser\Node\InterpolatedStringPart) {
                    $out .= $part->value;
                } elseif ($part instanceof Node) {
                    $out .= '{' . $this->printExpr($part) . '}';
                }
            }
            return $out;
        }
        if ($expr instanceof Expr\BinaryOp\Concat) {
            return $this->templateOf($expr->left, $ctx) . $this->templateOf($expr->right, $ctx);
        }
        if ($expr instanceof Expr\ClassConstFetch && $expr->name instanceof Node\Identifier) {
            $class = $this->classFromExpr($expr->class, $ctx);
            if (strtolower($expr->name->toString()) === 'class' && $class !== null) {
                return $class;
            }
            return '{' . ($class !== null ? $class . '::' : '') . $expr->name->toString() . '}';
        }
        if ($expr instanceof Expr\ConstFetch) {
            return '{' . $expr->name->toString() . '}';
        }
        return '{' . $this->printExpr($expr) . '}';
    }

    private function familyOf(?string $template): ?string
    {
        if ($template === null || $template === '') {
            return null;
        }
        $family = preg_replace('/\{[^}]*\}/', '*', $template);
        if ($family === null) {
            return null;
        }
        $family = preg_replace('/\*+/', '*', $family);
        return $family;
    }

    /**
     * @param array<string, mixed> $ctx
     */
    private function resolveCallback(Node $expr, array $ctx): array
    {
        if ($expr instanceof Expr\Array_) {
            $items = array_values(array_filter($expr->items, static fn ($item): bool => $item instanceof Node\ArrayItem && $item->value instanceof Node));
            $class = null;
            if (isset($items[0]) && $items[0]->value instanceof Node) {
                if ($items[0]->value instanceof Expr\Variable && $items[0]->value->name === 'this') {
                    $class = $ctx['class'] ?? null;
                } else {
                    $class = $this->classFromExpr($items[0]->value, $ctx);
                }
            }
            $method = null;
            if (isset($items[1]) && $items[1]->value instanceof Scalar\String_) {
                $method = $items[1]->value->value;
            }
            if ($class !== null && $method !== null) {
                $definition = $this->index->methodDefinition($class, $method);
                return [
                    'kind' => 'method',
                    'display' => $class . '::' . $method,
                    'class' => $class,
                    'method' => $method,
                    'raw' => $this->printExpr($expr),
                    'defined' => $definition !== null,
                    'definition' => $definition,
                ];
            }
            return [
                'kind' => 'method',
                'display' => $this->printExpr($expr),
                'class' => $class,
                'method' => $method,
                'raw' => $this->printExpr($expr),
                'defined' => false,
                'definition' => null,
            ];
        }

        if ($expr instanceof Scalar\String_) {
            $raw = $expr->value;
            if (str_contains($raw, '::')) {
                [$class, $method] = explode('::', $raw, 2);
                $candidates = $this->classCandidates($class, $ctx);
                $found = $this->index->findClass($candidates);
                $definition = $found !== null ? $this->index->methodDefinition($found, $method) : null;
                return [
                    'kind' => 'method',
                    'display' => ($found ?? $class) . '::' . $method,
                    'class' => $found ?? $class,
                    'method' => $method,
                    'raw' => $raw,
                    'defined' => $definition !== null,
                    'definition' => $definition,
                ];
            }
            $candidates = $this->functionCandidates($raw, $ctx);
            $found = $this->index->findFunction($candidates);
            return [
                'kind' => 'function',
                'display' => $found ?? $raw,
                'function' => $found ?? $raw,
                'raw' => $raw,
                'defined' => $found !== null,
                'definition' => $found !== null ? $this->index->functionDefinition($found) : null,
            ];
        }

        if ($expr instanceof Expr\Closure || $expr instanceof Expr\ArrowFunction) {
            $kind = $expr instanceof Expr\Closure ? 'closure' : 'arrow';
            $display = '{' . $kind . '}@' . $ctx['file'] . ':' . $expr->getStartLine();
            return [
                'kind' => $kind,
                'display' => $display,
                'raw' => $display,
                'defined' => true,
                'definition' => ['file' => $ctx['file'], 'line' => $expr->getStartLine()],
            ];
        }

        if ($expr instanceof Expr\Variable) {
            $name = is_string($expr->name) ? '$' . $expr->name : '$?';
            return ['kind' => 'variable', 'display' => $name, 'raw' => $name, 'defined' => false, 'definition' => null];
        }

        if ($expr instanceof Expr\StaticCall && $expr->name instanceof Node\Identifier) {
            $class = $this->classFromExpr($expr->class, $ctx);
            $method = $expr->name->toString();
            $definition = $class !== null ? $this->index->methodDefinition($class, $method) : null;
            return [
                'kind' => 'method',
                'display' => ($class ?? '?') . '::' . $method,
                'class' => $class,
                'method' => $method,
                'raw' => $this->printExpr($expr),
                'defined' => $definition !== null,
                'definition' => $definition,
            ];
        }

        if ($expr instanceof Expr\MethodCall && $expr->name instanceof Node\Identifier) {
            $class = $expr->var instanceof Expr\Variable && $expr->var->name === 'this' ? ($ctx['class'] ?? null) : null;
            $method = $expr->name->toString();
            $definition = $class !== null ? $this->index->methodDefinition($class, $method) : null;
            return [
                'kind' => 'method',
                'display' => ($class ?? '?') . '->' . $method,
                'class' => $class,
                'method' => $method,
                'raw' => $this->printExpr($expr),
                'defined' => $definition !== null,
                'definition' => $definition,
            ];
        }

        return [
            'kind' => 'unknown',
            'display' => $this->printExpr($expr),
            'raw' => $this->printExpr($expr),
            'defined' => false,
            'definition' => null,
        ];
    }

    /**
     * @param array<string, mixed> $ctx
     */
    private function classFromExpr(Node $expr, array $ctx): ?string
    {
        if ($expr instanceof Name) {
            $name = $expr->toString();
            $lower = strtolower($name);
            if ($lower === 'self' || $lower === 'static') {
                return $ctx['class'] ?? null;
            }
            if ($lower === 'parent') {
                $class = $ctx['class'] ?? null;
                return $class !== null ? ($this->index->classes[$class]['parent'] ?? null) : null;
            }
            $candidates = $this->classCandidates($name, $ctx);
            return $this->index->findClass($candidates) ?? $candidates[0] ?? null;
        }
        if ($expr instanceof Scalar\String_) {
            $candidates = $this->classCandidates($expr->value, $ctx);
            return $this->index->findClass($candidates) ?? $candidates[0] ?? null;
        }
        if ($expr instanceof Expr\ClassConstFetch && $expr->name instanceof Node\Identifier && strtolower($expr->name->toString()) === 'class') {
            return $this->classFromExpr($expr->class, $ctx);
        }
        if ($expr instanceof Scalar\MagicConst\Class_) {
            return $ctx['class'] ?? null;
        }
        return null;
    }

    /**
     * @param array<string, mixed> $ctx
     * @return list<string>
     */
    private function classCandidates(string $raw, array $ctx): array
    {
        $raw = ltrim(trim($raw), '\\');
        if ($raw === '') {
            return [];
        }
        $lower = strtolower($raw);
        if ($lower === 'self' || $lower === 'static') {
            return $ctx['class'] !== null ? [$ctx['class']] : [];
        }
        if ($lower === 'parent') {
            $class = $ctx['class'] ?? null;
            $parent = $class !== null ? ($this->index->classes[$class]['parent'] ?? null) : null;
            return $parent !== null ? [$parent] : [];
        }
        $candidates = [$raw];
        $parts = explode('\\', $raw);
        $first = strtolower($parts[0]);
        $uses = $ctx['uses']['classes'] ?? [];
        if (isset($uses[$first])) {
            $rest = array_slice($parts, 1);
            $candidates[] = $uses[$first] . ($rest !== [] ? '\\' . implode('\\', $rest) : '');
        }
        if (($ctx['namespace'] ?? '') !== '') {
            $candidates[] = $ctx['namespace'] . '\\' . $raw;
        }
        return Util::unique($candidates);
    }

    /**
     * @param array<string, mixed> $ctx
     * @return list<string>
     */
    private function functionCandidates(string $raw, array $ctx): array
    {
        $raw = ltrim(trim($raw), '\\');
        if ($raw === '') {
            return [];
        }
        $candidates = [$raw];
        $parts = explode('\\', $raw);
        $first = strtolower($parts[0]);
        $uses = $ctx['uses']['functions'] ?? [];
        if (isset($uses[$first])) {
            $rest = array_slice($parts, 1);
            $candidates[] = $uses[$first] . ($rest !== [] ? '\\' . implode('\\', $rest) : '');
        }
        if (($ctx['namespace'] ?? '') !== '') {
            $candidates[] = $ctx['namespace'] . '\\' . $raw;
        }
        return Util::unique($candidates);
    }

    /**
     * @param array<string, mixed> $ctx
     */
    private function caller(array $ctx): string
    {
        $function = $ctx['function'] ?? null;
        if (is_string($function) && $function !== '') {
            return $function;
        }
        return '{' . $ctx['file'] . '}';
    }

    private function resolveInt(Node $expr, int $default): int
    {
        if ($expr instanceof Scalar\Int_) {
            return $expr->value;
        }
        if ($expr instanceof Scalar\String_ && is_numeric($expr->value)) {
            return (int) $expr->value;
        }
        if ($expr instanceof Expr\UnaryMinus && $expr->expr instanceof Scalar\Int_) {
            return -$expr->expr->value;
        }
        return $default;
    }

    private function printExpr(Node $expr): string
    {
        try {
            return $expr instanceof Expr ? $this->printer->prettyPrintExpr($expr) : $this->printer->prettyPrint([$expr]);
        } catch (\Throwable) {
            return $expr::class;
        }
    }

    /**
     * @param array{classes: array<string, string>, functions: array<string, string>} $base
     * @param array{classes: array<string, string>, functions: array<string, string>} $extra
     * @return array{classes: array<string, string>, functions: array<string, string>}
     */
    private function mergeUses(array $base, array $extra): array
    {
        return [
            'classes' => $base['classes'] + $extra['classes'],
            'functions' => $base['functions'] + $extra['functions'],
        ];
    }

    /**
     * @param list<Node> $stmts
     * @return array{classes: array<string, string>, functions: array<string, string>}
     */
    private function collectUses(array $stmts): array
    {
        $out = ['classes' => [], 'functions' => []];
        foreach ($stmts as $stmt) {
            if ($stmt instanceof Stmt\Use_) {
                $type = $stmt->type;
                foreach ($stmt->uses as $use) {
                    $name = $use->name->toString();
                    $alias = $use->alias?->toString() ?? basename(str_replace('\\', '/', $name));
                    if ($type === Stmt\Use_::TYPE_FUNCTION) {
                        $out['functions'][strtolower($alias)] = $name;
                    } elseif ($type === Stmt\Use_::TYPE_NORMAL) {
                        $out['classes'][strtolower($alias)] = $name;
                    }
                }
            } elseif ($stmt instanceof Stmt\GroupUse) {
                $prefix = $stmt->prefix->toString();
                foreach ($stmt->uses as $use) {
                    $name = $prefix . '\\' . $use->name->toString();
                    $alias = $use->alias?->toString() ?? $use->name->getLast();
                    if ($stmt->type === Stmt\Use_::TYPE_FUNCTION) {
                        $out['functions'][strtolower($alias)] = $name;
                    } elseif ($stmt->type === Stmt\Use_::TYPE_NORMAL) {
                        $out['classes'][strtolower($alias)] = $name;
                    }
                }
            }
        }
        return $out;
    }
}
