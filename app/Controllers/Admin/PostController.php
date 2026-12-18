<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Request;
use App\Core\Session;
use App\Models\ModerationLog;
use App\Models\Settings;

/**
 * Раздел админки «Сообщения» (категория «Форум»): размеры сообщения и
 * заголовка темы, длина превью и окно редактирования. Право — admin.content.
 * Сохранение пишется в лог модерации.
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

        $maxLength      = (int)Request::input('max_length', (string)$current['max_length']);
        $minLength      = (int)Request::input('min_length', (string)$current['min_length']);
        $titleMinLength = (int)Request::input('title_min_length', (string)$current['title_min_length']);
        $titleMaxLength = (int)Request::input('title_max_length', (string)$current['title_max_length']);
        $excerptLength  = (int)Request::input('excerpt_length', (string)$current['excerpt_length']);
        $editWindow     = (int)Request::input('edit_window', (string)$current['edit_window']);

        $errors = [];
        if ($maxLength < Settings::POST_MIN_MAX_LENGTH || $maxLength > Settings::POST_MAX_MAX_LENGTH) {
            $errors[] = 'Максимальный размер сообщения: укажите число символов от '
                . Settings::POST_MIN_MAX_LENGTH . ' до ' . Settings::POST_MAX_MAX_LENGTH . '.';
        }
        if ($minLength < Settings::POST_MIN_MIN_LENGTH || $minLength > Settings::POST_MAX_MIN_LENGTH) {
            $errors[] = 'Минимальный размер сообщения: укажите число символов от '
                . Settings::POST_MIN_MIN_LENGTH . ' до ' . Settings::POST_MAX_MIN_LENGTH . ' (0 — без минимума).';
        }
        if ($minLength > $maxLength) {
            $errors[] = 'Минимальный размер сообщения не может превышать максимальный.';
        }
        if ($titleMinLength < Settings::POST_MIN_TITLE_MIN_LENGTH || $titleMinLength > Settings::POST_MAX_TITLE_MIN_LENGTH) {
            $errors[] = 'Минимальная длина заголовка: укажите число символов от '
                . Settings::POST_MIN_TITLE_MIN_LENGTH . ' до ' . Settings::POST_MAX_TITLE_MIN_LENGTH . '.';
        }
        if ($titleMaxLength < Settings::POST_MIN_TITLE_MAX_LENGTH || $titleMaxLength > Settings::POST_MAX_TITLE_MAX_LENGTH) {
            $errors[] = 'Максимальная длина заголовка: укажите число символов от '
                . Settings::POST_MIN_TITLE_MAX_LENGTH . ' до ' . Settings::POST_MAX_TITLE_MAX_LENGTH . '.';
        }
        if ($titleMinLength > $titleMaxLength) {
            $errors[] = 'Минимальная длина заголовка не может превышать максимальную.';
        }
        if ($excerptLength < Settings::POST_MIN_EXCERPT_LENGTH || $excerptLength > Settings::POST_MAX_EXCERPT_LENGTH) {
            $errors[] = 'Длина превью сообщения: укажите число символов от '
                . Settings::POST_MIN_EXCERPT_LENGTH . ' до ' . Settings::POST_MAX_EXCERPT_LENGTH . '.';
        }
        if ($editWindow < 0 || $editWindow > Settings::POST_MAX_EDIT_WINDOW) {
            $errors[] = 'Время редактирования: укажите число минут от 0 до '
                . Settings::POST_MAX_EDIT_WINDOW . ' (0 — бессрочно).';
        }

        $fields = [
            'max_length'       => $maxLength,
            'min_length'       => $minLength,
            'title_min_length' => $titleMinLength,
            'title_max_length' => $titleMaxLength,
            'excerpt_length'   => $excerptLength,
            'edit_window'      => $editWindow,
        ];

        if ($errors) {
            foreach ($errors as $error) Session::flash('error', $error);
            Session::flashOld($fields + ['form' => 'posts']);
            redirect('/admin/posts');
        }

        Settings::savePosts($fields);

        $changes = ModerationLog::diff($current, $fields, [
            'max_length'       => 'максимальный размер сообщения',
            'min_length'       => 'минимальный размер сообщения',
            'title_min_length' => 'минимальная длина заголовка',
            'title_max_length' => 'максимальная длина заголовка',
            'excerpt_length'   => 'длина превью сообщения',
            'edit_window'      => 'время редактирования, мин',
        ]);

        ModerationLog::record(
            'post.settings',
            $changes === [] ? 'Настройки сообщений сохранены без изменений' : 'Настройки сообщений: ' . implode('; ', $changes),
            0,
            $fields
        );

        Session::flash('success', 'Настройки сообщений сохранены.');
        redirect('/admin/posts');
    }
}