<?php
declare(strict_types=1);

namespace Hamsterwork\HwWpHookmap;

final class CoreHooks
{
    /** @var array<string, array{kinds: list<string>, description: ?string}> */
    private array $hooks = [];

    public function __construct()
    {
        $base = dirname(__DIR__) . '/vendor/wp-hooks/wordpress-core/hooks';
        foreach (['actions' => 'action', 'filters' => 'filter'] as $file => $kind) {
            $path = $base . '/' . $file . '.json';
            if (!is_file($path)) {
                continue;
            }
            $decoded = json_decode((string) file_get_contents($path), true);
            if (!is_array($decoded) || !isset($decoded['hooks']) || !is_array($decoded['hooks'])) {
                continue;
            }
            foreach ($decoded['hooks'] as $hook) {
                if (!is_array($hook) || !isset($hook['name']) || !is_string($hook['name'])) {
                    continue;
                }
                $name = $hook['name'];
                $this->hooks[$name] ??= ['kinds' => [], 'description' => null];
                $this->hooks[$name]['kinds'][] = $kind;
                if ($this->hooks[$name]['description'] === null && isset($hook['doc']) && is_array($hook['doc'])) {
                    $doc = $hook['doc'];
                    foreach (['short_description', 'description'] as $key) {
                        if (isset($doc[$key]) && is_string($doc[$key]) && $doc[$key] !== '') {
                            $text = trim(preg_replace('/\s+/', ' ', strip_tags($doc[$key])) ?? '');
                            if ($text !== '') {
                                $this->hooks[$name]['description'] = Util::truncate($text, 240);
                                break;
                            }
                        }
                    }
                }
            }
        }
        foreach ($this->hooks as &$hook) {
            $hook['kinds'] = Util::unique($hook['kinds']);
        }
        unset($hook);
    }

    public function has(string $name): bool
    {
        return isset($this->hooks[$name]);
    }

    /** @return list<string> */
    public function kinds(string $name): array
    {
        return $this->hooks[$name]['kinds'] ?? [];
    }

    public function description(string $name): ?string
    {
        return $this->hooks[$name]['description'] ?? null;
    }

    public function count(): int
    {
        return count($this->hooks);
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_keys($this->hooks);
    }
}
