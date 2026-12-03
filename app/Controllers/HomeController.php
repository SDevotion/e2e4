<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Models\Category;
use App\Models\Section;
use App\Models\Stats;
use App\Models\User;

final class HomeController extends Controller
{
    public function index(): void
    {
        $stats = Stats::sectionStats();

        $authorIds = [];
        foreach ($stats as $section) {
            if (!empty($section['last']['last_post_user_id'])) {
                $authorIds[] = (int)$section['last']['last_post_user_id'];
            }
        }

        $this->view('home/index', [
            'title'      => 'Главная',
            'categories' => Category::all(),
            'sections'   => Section::grouped(),
            'stats'      => $stats,
            'users'      => User::mapFor($authorIds),
        ]);
    }
}