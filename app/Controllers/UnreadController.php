<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\Paginator;
use App\Core\Session;
use App\Models\Feed;
use App\Models\Reads;

/**
 * Непрочитанные: те же карточки, что и на главной.
 * Ссылка ведёт без ?page/#anchor — TopicController сам посадит на первое
 * непрочитанное сообщение (landing), поэтому обещание страницы сохраняется.
 */
final class UnreadController extends Controller
{
    public function index(): void
    {
        $this->requireAuth();

        $result = Reads::unreadPage(Auth::id(), Paginator::currentPage());

        $this->view('unread/index', [
            'title'         => 'Непрочитанные',
            'items'         => Feed::forTopics($result['items'], true),
            'pagination'    => $result,
            'total'         => $result['total'],
            'reads'         => Reads::map(Auth::id()),
            'readsBaseline' => Reads::baseline(Auth::id()),
        ]);
    }

    public function markAll(): void
    {
        $this->requireAuth();
        $this->throttle('unread.markAll', 10, 300, '/unread', (string)Auth::id());

        $count = Reads::markAll(Auth::id());
        Session::flash('success', $count > 0
            ? 'Отмечено прочитанными тем: ' . $count . '.'
            : 'Все темы уже прочитаны.');
        redirect('/unread');
    }
}