<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Request;
use App\Models\Attachment;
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
 *
 * Механика формы настроек (чтение полей, диапазоны, отказ, лог) общая
 * для разделов и живёт в SettingsForm; здесь остаются политики раздела.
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
            'enabled'          => SettingsForm::bool('enabled'),
            'max_file_mb'      => SettingsForm::int('max_file_mb', (string)Settings::ATT_DEFAULT_MAX_FILE_MB),
            'max_total_mb'     => SettingsForm::int('max_total_mb', (string)Settings::ATT_DEFAULT_MAX_TOTAL_MB),
            'max_files'        => SettingsForm::int('max_files', (string)Settings::ATT_DEFAULT_MAX_FILES),
            'extensions'       => Settings::normalizeExtensions(Request::post('extensions', '')),
            'thumbs'           => SettingsForm::bool('thumbs'),
            'thumb_width'      => SettingsForm::int('thumb_width', '240'),
            'thumb_height'     => SettingsForm::int('thumb_height', '160'),
            'image_max_width'  => SettingsForm::int('image_max_width', '1920'),
            'image_max_height' => SettingsForm::int('image_max_height', '1080'),
            'resize_width'     => SettingsForm::int('resize_width', '1280'),
            'resize_height'    => SettingsForm::int('resize_height', '720'),
            'dedup_probe'      => SettingsForm::bool('dedup_probe', !empty($current['dedup_probe']) ? '1' : '0'),
        ];

        $errors = SettingsForm::collect(array_merge([
            SettingsForm::rangeError($fields['max_file_mb'], 'Размер одного файла', Settings::ATT_MIN_FILE_MB, Settings::ATT_MAX_FILE_MB, 'МБ'),
            SettingsForm::rangeError($fields['max_total_mb'], 'Суммарный размер', Settings::ATT_MIN_FILE_MB, Settings::ATT_MAX_TOTAL_MB, 'МБ'),
            // Межполевое правило — только для суммарного в допустимом диапазоне:
            // иначе сообщения о диапазоне достаточно.
            ($fields['max_total_mb'] >= Settings::ATT_MIN_FILE_MB && $fields['max_total_mb'] < $fields['max_file_mb'])
                ? 'Суммарный размер не может быть меньше размера одного файла.' : null,
            SettingsForm::rangeError($fields['max_files'], 'Количество файлов', Settings::ATT_MIN_FILES, Settings::ATT_MAX_FILES),
            $fields['extensions'] === [] ? 'Укажите хотя бы один разрешённый формат (например: jpg, png, pdf, zip).' : null,
        ], SettingsForm::pixels($fields, [
            'thumb_width' => 'Ширина миниатюры', 'thumb_height' => 'Высота миниатюры',
            'image_max_width' => 'Максимальная ширина изображения', 'image_max_height' => 'Максимальная высота изображения',
            'resize_width' => 'Ширина уменьшения', 'resize_height' => 'Высота уменьшения',
        ], Settings::ATT_DIM_MIN, Settings::ATT_DIM_MAX)));

        if ($errors) {
            $old = SettingsForm::joined($fields, 'extensions');
            $old['dedup_probe'] = $fields['dedup_probe'] ? '1' : '0';
            SettingsForm::reject(
                $errors,
                // tab — состояние вида (GET-чтение), не поле мутации: из query допустимо.
                $old + ['form' => 'attachments', 'tab' => Request::input('tab', 'main')],
                '/admin/attachments'
            );
        }

        Settings::saveAttachments($fields);

        SettingsForm::saved(
            SettingsForm::joined($current, 'extensions'),
            SettingsForm::joined($fields, 'extensions'),
            [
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
            ],
            'attachment.settings',
            'Настройки вложений',
            '/admin/attachments'
        );
    }
}