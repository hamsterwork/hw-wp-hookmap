<?php
declare(strict_types=1);

namespace Hamsterwork\HwWpHookmap;

final class Config
{
    public string $root;
    public ?string $path = null;

    /** @var list<string> */
    public array $include = ['.'];
    /** @var list<string> */
    public array $exclude = [];
    public bool $php = true;
    public bool $js = true;
    public bool $coreHooks = true;
    public string $output = '.hw-wp-hookmap';
    public int $topHooks = 50;

    /** @var list<string> */
    private const DEFAULT_EXCLUDE = [
        'vendor/',
        'node_modules/',
        '.git/',
        'dist/',
        'build/',
        'target/',
        '.venv/',
        'Pods/',
        '.next/',
        'coverage/',
        '.hw-wp-hookmap/',
        '.codegraph/',
        '.codegraph-hooks/',
        '.opencode/',
        '.playwright-mcp/',
    ];

    public static function load(string $root, ?string $configPath = null): self
    {
        $root = realpath($root) ?: $root;
        $config = new self();
        $config->root = rtrim(Util::normalize($root), '/');

        if ($configPath === null) {
            $candidate = $config->root . '/hw-wp-hookmap.json';
            if (is_file($candidate)) {
                $configPath = $candidate;
            }
        } else {
            $configPath = Util::absolute(getcwd() ?: '.', $configPath);
        }

        $user = [];
        if ($configPath !== null) {
            if (!is_file($configPath)) {
                throw new \RuntimeException('Config not found: ' . $configPath);
            }
            $decoded = json_decode((string) file_get_contents($configPath), true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($decoded)) {
                throw new \RuntimeException('Config must be a JSON object: ' . $configPath);
            }
            $user = $decoded;
            $config->path = Util::normalize($configPath);
        }

        if (isset($user['include']) && is_array($user['include'])) {
            $config->include = array_values(array_map('strval', $user['include']));
        }
        $exclude = self::DEFAULT_EXCLUDE;
        if (isset($user['exclude']) && is_array($user['exclude'])) {
            $exclude = array_merge($exclude, array_map('strval', $user['exclude']));
        }
        $config->exclude = Util::unique($exclude);

        foreach (['php', 'js', 'coreHooks'] as $flag) {
            if (array_key_exists($flag, $user)) {
                $config->{$flag} = (bool) $user[$flag];
            }
        }
        if (isset($user['output']) && is_string($user['output']) && $user['output'] !== '') {
            $config->output = $user['output'];
        }
        if (isset($user['topHooks']) && is_numeric($user['topHooks'])) {
            $config->topHooks = max(1, (int) $user['topHooks']);
        }

        return $config;
    }

    public function outputDir(): string
    {
        return Util::absolute($this->root, $this->output);
    }

    public function jsonPath(): string
    {
        return $this->outputDir() . '/hooks.json';
    }

    public function markdownPath(): string
    {
        return $this->outputDir() . '/hooks.md';
    }

    public function htmlPath(): string
    {
        return $this->outputDir() . '/hooks.html';
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'root' => $this->root,
            'config' => $this->path,
            'include' => $this->include,
            'exclude' => $this->exclude,
            'php' => $this->php,
            'js' => $this->js,
            'coreHooks' => $this->coreHooks,
            'output' => $this->output,
            'topHooks' => $this->topHooks,
        ];
    }
}
