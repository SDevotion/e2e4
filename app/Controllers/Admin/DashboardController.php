<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Backup;
use App\Core\Cron;
use App\Core\Profiler;
use App\Core\Queue;
use App\Models\Category;
use App\Models\Section;
use App\Models\Stats;
use App\Models\User;

final class DashboardController extends BaseController
{
    public function index(): void
    {
        $totals = Stats::totals();

        $this->view('admin/dashboard', [
            'title' => 'Сводка',
            'stats' => [
                'users'      => User::count(),
                'categories' => count(Category::all()),
                'sections'   => count(Section::all()),
                'topics'     => $totals['topics'],
                'posts'      => $totals['posts'],
            ],
            'recentUsers'  => User::recent(5),
            'recentTopics' => Stats::recent(5),
            'cpu'          => Profiler::today(),
            'queue'        => Queue::stats(),
            'cron'         => Cron::status(),
            'cronDeferred' => Cron::canDefer(),
            'backupLast'   => Backup::lastTime(BASE_PATH . '/backups'),
        ]);
    }
}