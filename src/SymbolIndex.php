<?php
declare(strict_types=1);

namespace Hamsterwork\HwWpHookmap;

use PhpParser\Node;
use PhpParser\Node\Stmt;

final class SymbolIndex
{
    /**
     * @var array<string, array{file: string, line: int}>
     */
    public array $functions = [];

    /**
     * @var array<string, list<string>>
     */
    public array $functionsShort = [];

    /**
     * @var array<string, array{file: string, line: int, parent: ?string, traits: list<string>, methods: array<string, array{file: string, line: int}>}>
     */
    public array $classes = [];

    /**
     * @var array<string, ?string> value of class constants; null when not statically known
     */
    public array $constants = [];

    public function addFile(string $relative, array $ast): void
    {
        $this->walk($ast, $relative, '', null);
    }

    private function walk(array $nodes, string $file, string $namespace, ?string $class): void
    {
        foreach ($nodes as $node) {
            if (!$node instanceof Node) {
                continue;
            }
            if ($node instanceof Stmt\Namespace_) {
                $ns = $node->name?->toString() ?? '';
                $this->walk($node->stmts, $file, $ns, null);
                continue;
            }
            if ($node instanceof Stmt\Use_ || $node instanceof Stmt\GroupUse) {
                continue;
            }
            if ($node instanceof Stmt\ClassLike) {
                if ($node->name === null) {
                    $this->walk($node->stmts, $file, $namespace, $class);
                    continue;
                }
                $fqn = $namespace !== '' ? $namespace . '\\' . $node->name->toString() : $node->name->toString();
                $parent = null;
                $traits = [];
                if ($node instanceof Stmt\Class_ && $node->extends !== null) {
                    $parent = $this->resolveName($node->extends->toString(), $namespace);
                }
                foreach ($node->stmts as $stmt) {
                    if ($stmt instanceof Stmt\TraitUse) {
                        foreach ($stmt->traits as $trait) {
                            $traits[] = $this->resolveName($trait->toString(), $namespace);
                        }
                    }
                }
                $this->classes[$fqn] = [
                    'file' => $file,
                    'line' => $node->getStartLine(),
                    'parent' => $parent,
                    'traits' => Util::unique($traits),
                    'methods' => [],
                ];
                foreach ($node->stmts as $stmt) {
                    if ($stmt instanceof Stmt\ClassMethod) {
                        $this->classes[$fqn]['methods'][strtolower($stmt->name->toString())] = [
                            'file' => $file,
                            'line' => $stmt->getStartLine(),
                        ];
                    } elseif ($stmt instanceof Stmt\ClassConst) {
                        foreach ($stmt->consts as $const) {
                            $this->constants[$fqn . '::' . $const->name->toString()] = $this->constValue($const->value, $namespace);
                        }
                    }
                }
                $this->walk($node->stmts, $file, $namespace, $fqn);
                continue;
            }
            if ($node instanceof Stmt\Function_) {
                $fqn = $namespace !== '' ? $namespace . '\\' . $node->name->toString() : $node->name->toString();
                $this->functions[$fqn] = ['file' => $file, 'line' => $node->getStartLine()];
                $short = strtolower($node->name->toString());
                $this->functionsShort[$short][] = $fqn;
                $this->walk($node->stmts, $file, $namespace, $class);
                continue;
            }
            if ($node instanceof Stmt\Const_) {
                foreach ($node->consts as $const) {
                    $name = $const->name->toString();
                    $fqn = $namespace !== '' ? $namespace . '\\' . $name : $name;
                    $this->constants[$fqn] = $this->constValue($const->value, $namespace);
                }
                continue;
            }
            foreach ($node->getSubNodeNames() as $name) {
                $value = $node->{$name};
                if ($value instanceof Node) {
                    $this->walk([$value], $file, $namespace, $class);
                } elseif (is_array($value)) {
                    $this->walk($value, $file, $namespace, $class);
                }
            }
        }
    }

    private function constValue(Node $node, string $namespace): ?string
    {
        if ($node instanceof Node\Scalar\String_) {
            return $node->value;
        }
        if ($node instanceof Node\Scalar\Int_) {
            return (string) $node->value;
        }
        if ($node instanceof Node\Expr\BinaryOp\Concat) {
            $left = $this->constValue($node->left, $namespace);
            $right = $this->constValue($node->right, $namespace);
            return $left !== null && $right !== null ? $left . $right : null;
        }
        if ($node instanceof Node\Expr\ConstFetch) {
            $name = strtolower($node->name->toString());
            return match ($name) {
                'true' => '1',
                'false' => '',
                'null' => '',
                default => null,
            };
        }
        return null;
    }

    private function resolveName(string $name, string $namespace): string
    {
        $name = ltrim($name, '\\');
        if ($name === '') {
            return '';
        }
        $first = explode('\\', $name)[0];
        if (strtolower($first) === 'namespace') {
            return $namespace . '\\' . ltrim(substr($name, strlen($first)), '\\');
        }
        if ($namespace !== '' && !str_contains($name, '\\')) {
            return $namespace . '\\' . $name;
        }
        return $name;
    }

    public function methodExists(string $class, string $method): bool
    {
        return $this->methodDefinition($class, $method) !== null;
    }

    /** @return array{file: string, line: int}|null */
    public function methodDefinition(string $class, string $method, array $visited = []): ?array
    {
        $class = ltrim($class, '\\');
        $key = strtolower($class);
        if (isset($visited[$key])) {
            return null;
        }
        $visited[$key] = true;
        if (!isset($this->classes[$class])) {
            return null;
        }
        $info = $this->classes[$class];
        $methodKey = strtolower($method);
        if (isset($info['methods'][$methodKey])) {
            return $info['methods'][$methodKey];
        }
        foreach ($info['traits'] as $trait) {
            $found = $this->methodDefinition($trait, $method, $visited);
            if ($found !== null) {
                return $found;
            }
        }
        if ($info['parent'] !== null) {
            return $this->methodDefinition($info['parent'], $method, $visited);
        }
        return null;
    }

    public function classExists(string $class): bool
    {
        return isset($this->classes[ltrim($class, '\\')]);
    }

    /** @param list<string> $candidates */
    public function findClass(array $candidates): ?string
    {
        foreach ($candidates as $candidate) {
            $candidate = ltrim($candidate, '\\');
            if ($candidate !== '' && isset($this->classes[$candidate])) {
                return $candidate;
            }
        }
        return null;
    }

    /** @param list<string> $candidates */
    public function findFunction(array $candidates): ?string
    {
        foreach ($candidates as $candidate) {
            $candidate = ltrim($candidate, '\\');
            if ($candidate !== '' && isset($this->functions[$candidate])) {
                return $candidate;
            }
        }
        return null;
    }

    /** @return array{file: string, line: int}|null */
    public function functionDefinition(string $function): ?array
    {
        return $this->functions[ltrim($function, '\\')] ?? null;
    }

    public function constant(string $class, string $constant): ?string
    {
        return $this->constants[ltrim($class, '\\') . '::' . $constant] ?? null;
    }

    public function countClasses(): int
    {
        return count($this->classes);
    }

    public function countFunctions(): int
    {
        return count($this->functions);
    }
}
