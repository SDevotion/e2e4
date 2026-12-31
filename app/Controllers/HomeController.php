<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\Paginator;
use App\Models\Feed;
use App\Models\Reads;

/**
 * Главная — лента новых сообщений с пагинацией.
 * Категории/разделы и топ авторов приходят из ViewModels\Layout (правая колонка),
 * поэтому контроллер отвечает только за содержимое левой колонки.
 *
 * Метки прочитанного берутся срезом по темам страницы (Reads::mapFor), а не
 * всей историей читателя (Reads::map): бейдж «Непрочитанное» нужен только
 * карточкам этой страницы, стоимость не растёт с числом прочитанных тем.
 */
final class HomeController extends Controller
{
    public function index(): void
    {
        $result = Feed::page(Paginator::currentPage());
        $items  = $result['items'];

        $this->view('home/index', [
            'title'         => 'Главная',
            'items'         => $items,
            'pagination'    => $result,
            'reads'         => Auth::check()
                ? Reads::mapFor(Auth::id(), array_map(static fn (array $it): int => (int)$it['topic_id'], $items))
                : [],
            'readsBaseline' => Auth::check() ? Reads::baseline(Auth::id()) : 0,
        ]);
    }
}