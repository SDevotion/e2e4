<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Request;
use App\Core\Session;
use App\Models\Attachment;
use App\Models\ModerationLog;
use App\Models\Settings;

/**
 * Раздел админки «Вложения» (категория «Форум»): вкладки «Настройки»
 * (лимиты и форматы), «Изображения» (миниатюры и размеры) и «Хранение»
 * (пробник по хэшу и сводка контент-адресуемого хранилища). Право —
 * admin.content, как у «Тем» и «Сообщений». Сохранение — в лог модерации.
 *
 * Тумблера «дедупликация» нет: один файл на уникальное содержимое — это
 * устройство хранилища, а не опция. Настройка только одна — dedup_probe
 * (отправлять ли байты повторно, если файл уже есть). Она читается с
 * дефолтом в ТЕКУЩЕЕ значение: старая форма без этого поля не выключит её.
 */
final class AttachmentController extends BaseController
{
    public function index(): void
    {
        $this->requirePermission('admin.content');

        // Сводка не должна ронять страницу настроек: при проблеме со схемой
        // или диском показываем пустой виджет и пишем в лог.
        $dedup = [];
        try {
            $dedup = Attachment::dedupStats();
        } catch (\Throwable $e) {
            error_log('[Admin\Attachment] dedupStats: ' . $e->getMessage());
        }

        $this->view('admin/attachments', [
            'title'    => 'Вложения',
            'settings' => Settings::attachments(),
            'dedup'    => $dedup,
        ]);
    }

    public function update(): void
    {
        $this->requirePermission('admin.content');
        $current = Settings::attachments();

        $fields = [
            'enabled'          => Request::input('enabled') === '1',
            'max_file_mb'      => (int)Request::input('max_file_mb', (string)Settings::ATT_DEFAULT_MAX_FILE_MB),
            'max_total_mb'     => (int)Request::input('max_total_mb', (string)Settings::ATT_DEFAULT_MAX_TOTAL_MB),
            'max_files'        => (int)Request::input('max_files', (string)Settings::ATT_DEFAULT_MAX_FILES),
            'extensions'       => Settings::normalizeExtensions(Request::input('extensions', '')),
            'thumbs'           => Request::input('thumbs') === '1',
            'thumb_width'      => (int)Request::input('thumb_width', '240'),
            'thumb_height'     => (int)Request::input('thumb_height', '160'),
            'image_max_width'  => (int)Request::input('image_max_width', '1920'),
            'image_max_height' => (int)Request::input('image_max_height', '1080'),
            'resize_width'     => (int)Request::input('resize_width', '1280'),
            'resize_height'    => (int)Request::input('resize_height', '720'),
            'dedup_probe'      => Request::input('dedup_probe', !empty($current['dedup_probe']) ? '1' : '0') === '1',
        ];

        $errors = [];
        if ($fields['max_file_mb'] < Settings::ATT_MIN_FILE_MB || $fields['max_file_mb'] > Settings::ATT_MAX_FILE_MB) {
            $errors[] = 'Размер одного файла: укажите число МБ от ' . Settings::ATT_MIN_FILE_MB . ' до ' . Settings::ATT_MAX_FILE_MB . '.';
        }
        if ($fields['max_total_mb'] < Settings::ATT_MIN_FILE_MB || $fields['max_total_mb'] > Settings::ATT_MAX_TOTAL_MB) {
            $errors[] = 'Суммарный размер: укажите число МБ от ' . Settings::ATT_MIN_FILE_MB . ' до ' . Settings::ATT_MAX_TOTAL_MB . '.';
        }
        if ($fields['max_total_mb'] >= Settings::ATT_MIN_FILE_MB && $fields['max_total_mb'] < $fields['max_file_mb']) {
            $errors[] = 'Суммарный размер не может быть меньше размера одного файла.';
        }
        if ($fields['max_files'] < Settings::ATT_MIN_FILES || $fields['max_files'] > Settings::ATT_MAX_FILES) {
            $errors[] = 'Количество файлов: укажите число от ' . Settings::ATT_MIN_FILES . ' до ' . Settings::ATT_MAX_FILES . '.';
        }
        if ($fields['extensions'] === []) {
            $errors[] = 'Укажите хотя бы один разрешённый формат (например: jpg, png, pdf, zip).';
        }
        foreach ([
            'thumb_width' => 'Ширина миниатюры', 'thumb_height' => 'Высота миниатюры',
            'image_max_width' => 'Максимальная ширина изображения', 'image_max_height' => 'Максимальная высота изображения',
            'resize_width' => 'Ширина уменьшения', 'resize_height' => 'Высота уменьшения',
        ] as $key => $label) {
            if ($fields[$key] < Settings::ATT_DIM_MIN || $fields[$key] > Settings::ATT_DIM_MAX) {
                $errors[] = $label . ': укажите число пикселей от ' . Settings::ATT_DIM_MIN . ' до ' . Settings::ATT_DIM_MAX . '.';
            }
        }

        if ($errors) {
            foreach ($errors as $error) Session::flash('error', $error);
            $old = $fields;
            $old['extensions'] = implode(', ', $fields['extensions']);
            $old['dedup_probe'] = $fields['dedup_probe'] ? '1' : '0';
            Session::flashOld($old + ['form' => 'attachments', 'tab' => Request::input('tab', 'main')]);
            redirect('/admin/attachments');
        }

        Settings::saveAttachments($fields);

        $logCurrent = $current;
        $logCurrent['extensions'] = implode(', ', $current['extensions']);
        $logFields = $fields;
        $logFields['extensions'] = implode(', ', $fields['extensions']);

        $changes = ModerationLog::diff($logCurrent, $logFields, [
            'enabled'          => 'вложения включены',
            'max_file_mb'      => 'размер одного файла, МБ',
            'max_total_mb'     => 'суммарный размер, МБ',
            'max_files'        => 'количество файлов',
            'extensions'       => 'разрешённые форматы',
            'thumbs'           => 'миниатюры',
            'thumb_width'      => 'ширина миниатюры',
            'thumb_height'     => 'высота миниатюры',
            'image_max_width'  => 'макс. ширина изображения',
            'image_max_height' => 'макс. высота изображения',
            'resize_width'     => 'ширина уменьшения',
            'resize_height'    => 'высота уменьшения',
            'dedup_probe'      => 'пробник по хэшу (без передачи байтов)',
        ]);

        ModerationLog::record(
            'attachment.settings',
            $changes === [] ? 'Настройки вложений сохранены без изменений' : 'Настройки вложений: ' . implode('; ', $changes),
            0,
            $logFields
        );

        Session::flash('success', 'Настройки вложений сохранены.');
        redirect('/admin/attachments');
    }
}