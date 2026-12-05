<?php
declare(strict_types=1);

namespace Hamsterwork\HwWpHookmap;

final class Writer
{
    /**
     * @param array<string, mixed> $model
     * @return array{json: string, markdown: string, html: string}
     */
    public function write(array $model, Config $config): array
    {
        $dir = $config->outputDir();
        Util::ensureDir($dir);
        Util::write($config->jsonPath(), Util::json($model));
        Util::write($config->markdownPath(), (new Report\MarkdownReport())->render($model));
        Util::write($config->htmlPath(), (new Report\HtmlReport())->render($model));

        $ignore = $dir . '/.gitignore';
        if (basename($dir) === '.hw-wp-hookmap' && !is_file($ignore)) {
            Util::write($ignore, "*\n");
        }

        return [
            'json' => $config->jsonPath(),
            'markdown' => $config->markdownPath(),
            'html' => $config->htmlPath(),
        ];
    }
}
