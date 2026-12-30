<?php

declare(strict_types=1);

namespace MorningBrief\Http;

final class View
{
    public function __construct(
        private readonly string $directory,
        private readonly string $basePath,
    ) {
    }

    /** @param array<string, mixed> $data */
    public function render(string $template, array $data = [], ?string $layout = 'layout'): string
    {
        $data['base'] = $this->basePath;
        $data['e'] = static fn (?string $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $data['url'] = fn (string $path): string => $this->basePath . $path;
        $content = $this->include($template, $data);
        if ($layout === null) {
            return $content;
        }
        $data['content'] = $content;
        $data['view_name'] = $template;
        return $this->include($layout, $data);
    }

    /** @param array<string, mixed> $data */
    private function include(string $template, array $data): string
    {
        $file = $this->directory . '/' . $template . '.php';
        if (!is_file($file)) {
            throw new \RuntimeException('View not found.');
        }
        extract($data, EXTR_SKIP);
        ob_start();
        include $file;
        return (string) ob_get_clean();
    }
}
