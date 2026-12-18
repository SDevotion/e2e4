<?php
declare(strict_types=1);

namespace App\Core;

final class Paginator
{
    public const PER_PAGE = 15;

    public static function currentPage(): int
    {
        return max(1, (int)($_GET['page'] ?? 1));
    }

    /** Нарезка любого массива: items / total / page / pages */
    public static function paginate(array $items, int $page): array
    {
        $total = count($items);
        $pages = max(1, (int)ceil($total / self::PER_PAGE));
        $page = min(max(1, $page), $pages);
        return [
            'items' => array_slice($items, ($page - 1) * self::PER_PAGE, self::PER_PAGE),
            'total' => $total,
            'page'  => $page,
            'pages' => $pages,
        ];
    }

    /** Ссылка на страницу: сохраняет текущие GET-параметры (например, фильтр статуса) */
    public static function url(int $page): string
    {
        $query = $_GET;
        unset($query['page']);
        $query['page'] = max(1, $page);
        return url(Request::path() . '?' . http_build_query($query));
    }
}