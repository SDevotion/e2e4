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
 */
final class HomeController extends Controller
{
    public function index(): void
    {
        $result = Feed::page(Paginator::currentPage());

        $this->view('home/index', [
            'title'         => 'Главная',
            'items'         => $result['items'],
            'pagination'    => $result,
            'reads'         => Auth::check() ? Reads::map(Auth::id()) : [],
            'readsBaseline' => Auth::check() ? Reads::baseline(Auth::id()) : 0,
        ]);
    }
}