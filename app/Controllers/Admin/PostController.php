<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Models\Settings;

/**
 * Раздел админки «Сообщения» (категория «Форум»): размеры сообщения и
 * заголовка темы, длина превью и окно редактирования. Право — admin.content.
 * Сохранение пишется в лог модерации.
 *
 * Механика формы настроек (чтение полей, диапазоны, отказ, лог) общая
 * для разделов и живёт в SettingsForm; здесь остаются политики раздела.
 */
final class PostController extends BaseController
{
    public function index(): void
    {
        $this->requirePermission('admin.content');

        $this->view('admin/posts', [
            'title'    => 'Сообщения',
            'settings' => Settings::posts(),
        ]);
    }

    public function update(): void
    {
        $this->requirePermission('admin.content');
        $current = Settings::posts();

        $fields = [
            'max_length'       => SettingsForm::int('max_length', (string)$current['max_length']),
            'min_length'       => SettingsForm::int('min_length', (string)$current['min_length']),
            'title_min_length' => SettingsForm::int('title_min_length', (string)$current['title_min_length']),
            'title_max_length' => SettingsForm::int('title_max_length', (string)$current['title_max_length']),
            'excerpt_length'   => SettingsForm::int('excerpt_length', (string)$current['excerpt_length']),
            'edit_window'      => SettingsForm::int('edit_window', (string)$current['edit_window']),
        ];

        $errors = SettingsForm::collect([
            SettingsForm::rangeError($fields['max_length'], 'Максимальный размер сообщения', Settings::POST_MIN_MAX_LENGTH, Settings::POST_MAX_MAX_LENGTH, 'символов'),
            SettingsForm::rangeError($fields['min_length'], 'Минимальный размер сообщения', Settings::POST_MIN_MIN_LENGTH, Settings::POST_MAX_MIN_LENGTH, 'символов', ' (0 — без минимума)'),
            $fields['min_length'] > $fields['max_length'] ? 'Минимальный размер сообщения не может превышать максимальный.' : null,
            SettingsForm::rangeError($fields['title_min_length'], 'Минимальная длина заголовка', Settings::POST_MIN_TITLE_MIN_LENGTH, Settings::POST_MAX_TITLE_MIN_LENGTH, 'символов'),
            SettingsForm::rangeError($fields['title_max_length'], 'Максимальная длина заголовка', Settings::POST_MIN_TITLE_MAX_LENGTH, Settings::POST_MAX_TITLE_MAX_LENGTH, 'символов'),
            $fields['title_min_length'] > $fields['title_max_length'] ? 'Минимальная длина заголовка не может превышать максимальную.' : null,
            SettingsForm::rangeError($fields['excerpt_length'], 'Длина превью сообщения', Settings::POST_MIN_EXCERPT_LENGTH, Settings::POST_MAX_EXCERPT_LENGTH, 'символов'),
            SettingsForm::rangeError($fields['edit_window'], 'Время редактирования', 0, Settings::POST_MAX_EDIT_WINDOW, 'минут', ' (0 — бессрочно)'),
        ]);

        if ($errors) {
            SettingsForm::reject($errors, $fields + ['form' => 'posts'], '/admin/posts');
        }

        Settings::savePosts($fields);

        SettingsForm::saved($current, $fields, [
            'max_length'       => 'максимальный размер сообщения',
            'min_length'       => 'минимальный размер сообщения',
            'title_min_length' => 'минимальная длина заголовка',
            'title_max_length' => 'максимальная длина заголовка',
            'excerpt_length'   => 'длина превью сообщения',
            'edit_window'      => 'время редактирования, мин',
        ], 'post.settings', 'Настройки сообщений', '/admin/posts');
    }
}