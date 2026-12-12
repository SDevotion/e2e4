<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Request;
use App\Core\Session;
use App\Models\ModerationLog;
use App\Models\Post;
use App\Models\Settings;

/**
 * Раздел админки «Сообщения» (категория «Форум»): максимальный размер
 * сообщения (в символах) и окно редактирования (в минутах, 0 — бессрочно).
 * Право — admin.content. Сохранение пишется в лог модерации.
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

        $maxLength  = (int)Request::input('max_length', (string)Post::MAX_BODY);
        $editWindow = (int)Request::input('edit_window', '0');

        $errors = [];
        if ($maxLength < Settings::POST_MIN_MAX_LENGTH || $maxLength > Settings::POST_MAX_MAX_LENGTH) {
            $errors[] = 'Максимальный размер сообщения: укажите число символов от '
                . Settings::POST_MIN_MAX_LENGTH . ' до ' . Settings::POST_MAX_MAX_LENGTH . '.';
        }
        if ($editWindow < 0 || $editWindow > Settings::POST_MAX_EDIT_WINDOW) {
            $errors[] = 'Время редактирования: укажите число минут от 0 до '
                . Settings::POST_MAX_EDIT_WINDOW . ' (0 — бессрочно).';
        }

        $fields = [
            'max_length'  => $maxLength,
            'edit_window' => $editWindow,
        ];

        if ($errors) {
            foreach ($errors as $error) Session::flash('error', $error);
            Session::flashOld($fields + ['form' => 'posts']);
            redirect('/admin/posts');
        }

        Settings::savePosts($fields);

        $changes = ModerationLog::diff($current, $fields, [
            'max_length'  => 'максимальный размер сообщения',
            'edit_window' => 'время редактирования, мин',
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