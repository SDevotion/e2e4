<?php
declare(strict_types=1);

namespace App\Core;

use App\ViewModels\Layout;

final class View
{
    /**
     * Шаблон + каркас. Для публичного layout 'main' каркас сам получает данные
     * шапки и правой колонки (Layout::data()): контроллеры их не передают.
     * Данные контроллера всегда приоритетнее данных каркаса (оператор +).
     */
    public static function render(string $template, array $data = [], string $layout = 'main'): string
    {
        $content = self::capture($template, $data);
        $shared  = $layout === 'main' ? Layout::data() : [];

        return self::capture('layouts/' . $layout, $data + ['content' => $content] + $shared);
    }

    public static function partial(string $template, array $data = []): string
    {
        return self::capture($template, $data);
    }

    private static function capture(string $template, array $data): string
    {
        $file = APP_PATH . '/Views/' . $template . '.php';
        if (!is_file($file)) throw new \RuntimeException('Шаблон не найден: ' . $template);
        extract($data, EXTR_SKIP);
        ob_start();
        require $file;
        return (string)ob_get_clean();
    }
}