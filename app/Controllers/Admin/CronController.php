<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Auth;
use App\Core\Backup;
use App\Core\Cron;
use App\Core\Queue;
use App\Core\Session;
use App\Models\ModerationLog;

/**
 * «Диспетчер задач» (категория «Обслуживание»): очередь, псевдо-cron
 * и принудительный запуск группы задач. Доступ — admin.access (как у всей
 * панели, через BaseController). Замок группы внутри Cron не даст пересечься
 * с автоматическим проходом.
 */
final class CronController extends BaseController
{
    public function index(): void
    {
        $this->view('admin/cron', [
            'title'        => 'Диспетчер задач',
            'queue'        => Queue::stats(),
            'cron'         => Cron::status(),
            'cronDeferred' => Cron::canDefer(),
            'backupLast'   => Backup::lastTime(BASE_PATH . '/backups'),
        ]);
    }

    public function run(string $job): void
    {
        $this->throttle('cron.run', 10, 300, '/admin/cron', (string)Auth::id());

        if (!isset(Cron::JOBS[$job])) {
            Session::flash('error', 'Неизвестная группа задач.');
            redirect('/admin/cron');
        }

        $result = Cron::forceRun($job);
        if (empty($result['ok'])) {
            Session::flash('error', (string)($result['error'] ?? 'Не удалось запустить группу.'));
            redirect('/admin/cron');
        }

        $stats   = is_array($result['result'] ?? null) ? $result['result'] : [];
        $summary = $job === 'queue'
            ? 'задач выполнено: ' . (int)($stats['processed'] ?? 0)
                . ', ошибок: ' . (int)($stats['failed'] ?? 0)
                . ', тем опубликовано: ' . (int)($stats['published'] ?? 0)
            : 'каталогов корзины убрано: ' . (int)($stats['purged'] ?? 0);

        $actor = Auth::user();
        ModerationLog::add(
            'cron.run',
            (int)$actor['id'],
            (string)$actor['username'],
            'Ручной запуск «' . Cron::JOBS[$job]['label'] . '»: ' . $summary,
            0,
            ['job' => $job, 'result' => $stats]
        );

        Session::flash('success', 'Группа «' . Cron::JOBS[$job]['label'] . '» выполнена: ' . $summary . '.');
        redirect('/admin/cron');
    }
}