<?php
declare(strict_types=1);

namespace Hamsterwork\HwWpHookmap;

final class Util
{
    public static function normalize(string $path): string
    {
        return str_replace('\\', '/', $path);
    }

    public static function relative(string $root, string $path): string
    {
        $root = rtrim(self::normalize($root), '/');
        $path = self::normalize($path);
        if (str_starts_with($path, $root . '/')) {
            return substr($path, strlen($root) + 1);
        }
        return ltrim($path, '/');
    }

    public static function absolute(string $root, string $relative): string
    {
        if (str_starts_with($relative, '/')) {
            return $relative;
        }
        return rtrim($root, '/') . '/' . ltrim($relative, '/');
    }

    /** @param list<string> $patterns */
    public static function matches(string $relative, array $patterns): bool
    {
        $relative = ltrim(self::normalize($relative), '/');
        foreach ($patterns as $pattern) {
            $pattern = trim(self::normalize($pattern));
            if ($pattern === '') {
                continue;
            }
            if ($pattern === '.') {
                return true;
            }
            $pattern = ltrim($pattern, '/');
            $anchored = str_contains(rtrim($pattern, '/'), '/');
            if (str_ends_with($pattern, '/')) {
                $pattern .= '**';
            }
            $regex = self::globToRegex($pattern, $anchored);
            if (preg_match($regex, $relative) === 1) {
                return true;
            }
        }
        return false;
    }

    public static function globToRegex(string $glob, bool $anchored = false): string
    {
        $out = '';
        $length = strlen($glob);
        for ($i = 0; $i < $length; $i++) {
            $c = $glob[$i];
            if ($c === '*') {
                if ($i + 1 < $length && $glob[$i + 1] === '*') {
                    $i++;
                    if ($i + 1 < $length && $glob[$i + 1] === '/') {
                        $i++;
                        $out .= '(?:.*/)?';
                    } else {
                        $out .= '.*';
                    }
                } else {
                    $out .= '[^/]*';
                }
            } elseif ($c === '?') {
                $out .= '[^/]';
            } else {
                $out .= preg_quote($c, '#');
            }
        }
        if ($anchored) {
            return '#^' . $out . '$#';
        }
        return '#(?:^|/)' . $out . '(?:$|/)#';
    }

    public static function moduleOf(string $relative): string
    {
        $relative = ltrim(self::normalize($relative), '/');
        $parts = array_values(array_filter(explode('/', $relative), static fn (string $p): bool => $p !== ''));
        if ($parts === []) {
            return 'root';
        }
        if ($parts[0] === 'theme') {
            array_shift($parts);
        }
        if ($parts === []) {
            return 'root';
        }
        $first = $parts[0];
        if (in_array($first, ['modules', 'clients', 'wp-content', 'plugins', 'themes'], true) && isset($parts[1])) {
            return $first . '/' . $parts[1];
        }
        if (in_array($first, ['core', 'tests', 'inc', 'includes', 'src', 'bin', 'service', 'scripts'], true)) {
            return $first;
        }
        return $first;
    }

    public static function json(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
    }

    public static function ensureDir(string $dir): void
    {
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create directory: ' . $dir);
        }
    }

    public static function write(string $path, string $content): void
    {
        self::ensureDir(dirname($path));
        if (file_put_contents($path, $content) === false) {
            throw new \RuntimeException('Cannot write: ' . $path);
        }
    }

    /** @param list<string> $items */
    public static function unique(array $items): array
    {
        $seen = [];
        $out = [];
        foreach ($items as $item) {
            if ($item === '' || isset($seen[$item])) {
                continue;
            }
            $seen[$item] = true;
            $out[] = $item;
        }
        return $out;
    }

    public static function truncate(string $value, int $max = 200): string
    {
        return strlen($value) <= $max ? $value : substr($value, 0, $max - 1) . '…';
    }
}
