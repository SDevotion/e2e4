<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\Paginator;
use App\Models\Reads;
use App\Models\Section;
use App\Models\Topic;
use App\Models\User;

final class SectionController extends Controller
{
    public function show(string $id): void
    {
        $section = Section::find((int)$id);
        if (!$section) $this->abort(404, 'Раздел не найден.');

        $result = Topic::forSection((int)$id, Paginator::currentPage());

        $authorIds = [];
        foreach ($result['items'] as $topic) {
            $authorIds[] = (int)$topic['author_id'];
            $authorIds[] = (int)$topic['last_post_user_id'];
        }

        $this->view('section/show', [
            'title'         => $section['title'],
            'section'       => $section,
            'topics'        => $result['items'],
            'pagination'    => $result,
            'users'         => User::mapFor($authorIds),
            'reads'         => Auth::check() ? Reads::map(Auth::id()) : [],
            'readsBaseline' => Auth::check() ? Reads::baseline(Auth::id()) : 0,
        ]);
    }
}