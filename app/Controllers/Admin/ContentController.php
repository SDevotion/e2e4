<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Request;
use App\Core\Session;
use App\Models\ModerationLog;
use App\Models\Settings;

/**
 * Раздел админки «Темы и сообщения»: настройки горячих тем.
 * Всё время вводится в минутах.
 *
 * Сохранение пишет в лог модерации (content.settings) и сбрасывает гостевой
 * кэш публичных страниц — Settings::saveContent() бампает ContentVersion.
 */
final class ContentController extends BaseController
{
    public function index(): void
    {
        $this->requirePermission('admin.content');

        $this->view('admin/content', [
            'title'    => 'Темы и сообщения',
            'settings' => Settings::content(),
        ]);
    }

    public function update(): void
    {
        $this->requirePermission('admin.content');
        $current = Settings::content();

        $fields = [
            'hot_enabled'  => Request::input('hot_enabled') === '1',
            'hot_window'   => (int)Request::input('hot_window', (string)Settings::HOT_DEFAULT_WINDOW),
            'hot_posts'    => (int)Request::input('hot_posts', (string)Settings::HOT_DEFAULT_POSTS),
            'hot_duration' => (int)Request::input('hot_duration', (string)Settings::HOT_DEFAULT_DURATION),
        ];

        $errors = [];
        if ($fields['hot_window'] < Settings::HOT_MIN_WINDOW || $fields['hot_window'] > Settings::HOT_MAX_WINDOW) {
            $errors[] = 'Период подсчёта: укажите число минут от ' . Settings::HOT_MIN_WINDOW . ' до ' . Settings::HOT_MAX_WINDOW . '.';
        }
        if ($fields['hot_posts'] < Settings::HOT_MIN_POSTS || $fields['hot_posts'] > Settings::HOT_MAX_POSTS) {
            $errors[] = 'Количество сообщений: укажите число от ' . Settings::HOT_MIN_POSTS . ' до ' . Settings::HOT_MAX_POSTS . '.';
        }
        if ($fields['hot_duration'] < Settings::HOT_MIN_DURATION || $fields['hot_duration'] > Settings::HOT_MAX_DURATION) {
            $errors[] = 'Время «горячести»: укажите число минут от ' . Settings::HOT_MIN_DURATION . ' до ' . Settings::HOT_MAX_DURATION . '.';
        }

        if ($errors) {
            foreach ($errors as $error) Session::flash('error', $error);
            Session::flashOld($fields + ['form' => 'content']);
            redirect('/admin/content');
        }

        Settings::saveContent($fields);

        $changes = ModerationLog::diff($current, $fields, [
            'hot_enabled'  => 'горячие темы',
            'hot_window'   => 'период подсчёта, мин',
            'hot_posts'    => 'сообщений для горячей темы',
            'hot_duration' => 'время горячей темы, мин',
        ]);

        ModerationLog::record(
            'content.settings',
            $changes === []
                ? 'Настройки тем и сообщений сохранены без изменений'
                : 'Настройки тем и сообщений: ' . implode('; ', $changes),
            0,
            $fields
        );

        Session::flash('success', 'Настройки сохранены.');
        redirect('/admin/content');
    }
}