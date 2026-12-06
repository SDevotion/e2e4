<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\Paginator;
use App\Models\Feed;
use App\Models\Reads;
use App\Models\Section;
use App\Models\Topic;

/**
 * Раздел: список тем теми же карточками, что и на главной (Feed + partials/feed/item).
 */
final class SectionController extends Controller
{
    public function show(string $id): void
    {
        $section = Section::find((int)$id);
        if (!$section) $this->abort(404, 'Раздел не найден.');

        $result = Topic::forSection((int)$id, Paginator::currentPage());

        $this->view('section/show', [
            'title'         => $section['title'],
            'section'       => $section,
            'items'         => Feed::forTopics($result['items']),
            'pagination'    => $result,
            'reads'         => Auth::check() ? Reads::map(Auth::id()) : [],
            'readsBaseline' => Auth::check() ? Reads::baseline(Auth::id()) : 0,
        ]);
    }
}