<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Profiler;

/**
 * Главная панели администрации: «CPU сегодня», «Кэш и HTTP» и блок категорий
 * настроек со ссылками на разделы. Очередь и псевдо-cron переехали на
 * отдельную страницу «Диспетчер задач» (/admin/cron).
 */
final class DashboardController extends BaseController
{
    public function index(): void
    {
        $this->view('admin/dashboard', [
            'title' => 'Сводка',
            'cpu'   => Profiler::today(),
        ]);
    }
}