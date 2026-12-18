<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Backup;
use App\Core\Request;
use App\Core\Session;
use App\Models\ModerationLog;
use App\Models\Settings;

/**
 * «Резервное копирование» (категория «Обслуживание»): включение, период,
 * число копий и состав данных. Право — admin.access. Ручной запуск сразу.
 */
final class BackupController extends BaseController
{
    public function index(): void
    {
        $this->requirePermission('admin.access');
        $dir = BASE_PATH . '/backups';
        $files = glob($dir . '/storage_*.tar.gz') ?: [];
        usort($files, static fn (string $a, string $b): int => (int)@filemtime($b) <=> (int)@filemtime($a));
        $copies = array_map(static fn (string $f): array => [
            'name' => basename($f), 'size' => (int)@filesize($f), 'time' => (int)@filemtime($f),
        ], $files);
        $this->view('admin/backup', [
            'title' => 'Резервное копирование', 'settings' => Settings::backup(),
            'categories' => Settings::BACKUP_CATEGORIES, 'copies' => $copies, 'last' => Backup::lastTime($dir),
        ]);
    }

    public function update(): void
    {
        $this->requirePermission('admin.access');
        $enabled = Request::input('enabled') === '1';
        $keep    = (int)Request::input('keep', '7');
        $period  = (int)Request::input('period_hours', '24');
        $errors = [];
        if ($keep < Settings::BACKUP_KEEP_MIN || $keep > Settings::BACKUP_KEEP_MAX) {
            $errors[] = 'Число копий: от ' . Settings::BACKUP_KEEP_MIN . ' до ' . Settings::BACKUP_KEEP_MAX . '.';
        }
        if ($period < Settings::BACKUP_PERIOD_MIN_H || $period > Settings::BACKUP_PERIOD_MAX_H) {
            $errors[] = 'Период: от ' . Settings::BACKUP_PERIOD_MIN_H . ' до ' . Settings::BACKUP_PERIOD_MAX_H . ' часов.';
        }
        $include = [];
        foreach (Settings::BACKUP_CATEGORIES as $key => $meta) $include[$key] = Request::input('include_' . $key) === '1';
        $fields = ['enabled' => $enabled, 'keep' => $keep, 'period_hours' => $period, 'include' => $include];
        if ($errors) {
            foreach ($errors as $error) Session::flash('error', $error);
            Session::flashOld(self::oldFields($enabled, $keep, $period, $include));
            redirect('/admin/backup');
        }
        Settings::saveBackup($fields);
        $on = array_keys(array_filter($include));
        ModerationLog::record('backup.settings',
            'Резервное копирование: ' . ($enabled ? 'включено' : 'выключено') . ', копий ' . $keep
                . ', период ' . $period . ' ч; категории: ' . ($on === [] ? 'нет' : implode(', ', $on)),
            0, $fields);
        Session::flash('success', 'Настройки резервного копирования сохранены.');
        redirect('/admin/backup');
    }

    public function run(): void
    {
        $this->requirePermission('admin.access');
        $result = Backup::runNow();
        if ($result['ok']) {
            ModerationLog::record('backup.run', 'Резервная копия создана вручную');
            Session::flash('success', 'Резервная копия создана.');
        } else {
            Session::flash('error', 'Не удалось создать копию: ' . ($result['error'] ?? 'неизвестная ошибка'));
        }
        redirect('/admin/backup');
    }

    private static function oldFields(bool $enabled, int $keep, int $period, array $include): array
    {
        $out = ['form' => 'backup', 'enabled' => $enabled ? '1' : '0', 'keep' => $keep, 'period_hours' => $period];
        foreach ($include as $key => $on) $out['include_' . $key] = $on ? '1' : '0';
        return $out;
    }
}