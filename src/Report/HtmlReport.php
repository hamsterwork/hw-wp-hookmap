<?php
declare(strict_types=1);

namespace Hamsterwork\HwWpHookmap\Report;

final class HtmlReport
{
    /** @param array<string, mixed> $model */
    public function render(array $model): string
    {
        $templatePath = dirname(__DIR__, 2) . '/templates/report.html';
        if (!is_file($templatePath)) {
            throw new \RuntimeException('Report template not found: ' . $templatePath);
        }
        $title = basename((string) $model['meta']['root']);
        $json = json_encode($model, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $json = str_replace('</', '<\\/', $json);
        $html = (string) file_get_contents($templatePath);
        return str_replace(
            ['{{TITLE}}', '{{DATA}}'],
            [htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), $json],
            $html
        );
    }
}
