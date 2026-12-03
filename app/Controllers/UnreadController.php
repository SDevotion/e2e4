<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\Paginator;
use App\Core\Session;
use App\Models\Reads;
use App\Models\Section;
use App\Models\User;

final class UnreadController extends Controller
{
    public function index(): void
    {
        $this->requireAuth();

        $topics = Reads::unreadTopics(Auth::id());
        $result = Paginator::paginate($topics, Paginator::currentPage());

        $authorIds = [];
        $sectionIds = [];
        foreach ($result['items'] as $topic) {
            $authorIds[] = (int)$topic['author_id'];
            $authorIds[] = (int)$topic['last_post_user_id'];
            $sectionIds[] = (int)$topic['section_id'];
        }

        $sections = [];
        foreach (array_unique($sectionIds) as $sectionId) {
            $section = Section::find((int)$sectionId);
            if ($section) $sections[(int)$sectionId] = $section;
        }

        $this->view('unread/index', [
            'title'      => 'Непрочитанные',
            'topics'     => $result['items'],
            'pagination' => $result,
            'users'      => User::mapFor($authorIds),
            'sections'   => $sections,
            'total'      => count($topics),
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