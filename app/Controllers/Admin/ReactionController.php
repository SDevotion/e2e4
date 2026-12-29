<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\ReactionForm;
use App\Core\Paginator;
use App\Core\Request;
use App\Core\Session;
use App\Models\ModerationLog;
use App\Models\Reaction;
use App\Models\Settings;

/**
 * Раздел админки «Реакции» (категория «Форум»): настройки, глобальный
 * каталог (загрузка/правка/удаление/тумблер отображения) и вкладка личных
 * реакций всех пользователей. Право — admin.content, как у «Опросов».
 * Сохранение — в лог модерации; настройки бампают ContentVersion.
 * Страницы раздела — только чтение: файлы-сироты дочистает cron-группа
 * «dedup» (Reaction::gcFiles), побочного удаления файлов на GET нет.
 *
 * Механика формы каталога (название, приём файла, позиция, отказы) общая с
 * личными реакциями пользователя и живёт в App\Controllers\ReactionForm;
 * здесь остаются политики админки: право admin.content, position/is_visible,
 * имена форм, адреса возврата и записи лога модерации.
 *
 * Механика формы настроек (чтение полей, диапазоны, отказ, лог) общая
 * для разделов и живёт в SettingsForm; здесь остаются политики раздела.
 */
final class ReactionController extends BaseController
{
    public function index(): void
    {
        $this->requirePermission('admin.content');
        $catalog = Reaction::catalog();
        // Счётчики использований — одним GROUP BY, без запроса на каждую строку.
        $usage = Reaction::usageCounts();
        $this->view('admin/reactions', [
            'title' => 'Реакции', 'settings' => Settings::reactions(),
            'catalog' => $catalog, 'usage' => $usage,
        ]);
    }

    public function update(): void
    {
        $this->requirePermission('admin.content');
        $current = Settings::reactions();

        // Только POST: снятый чекбокс в POST отсутствует, а input() подмешал бы
        // $_GET и включил реакции ссылкой ?enabled=1 вопреки форме.
        $fields = [
            'enabled'        => SettingsForm::bool('enabled', true),
            'allow_self'     => SettingsForm::bool('allow_self', true),
            'max_file_kb'    => SettingsForm::int('max_file_kb', (string)$current['max_file_kb'], true),
            'max_width'      => SettingsForm::int('max_width', (string)$current['max_width'], true),
            'max_height'     => SettingsForm::int('max_height', (string)$current['max_height'], true),
            'formats'        => Settings::normalizeReactionFormats(Request::postArray('formats')),
            'personal_limit' => SettingsForm::int('personal_limit', (string)$current['personal_limit'], true),
            'max_per_post'   => SettingsForm::int('max_per_post', (string)$current['max_per_post'], true),
            'personal_quota_kb' => SettingsForm::int('personal_quota_kb', (string)$current['personal_quota_kb'], true),
        ];

        $errors = SettingsForm::collect(array_merge(
            [SettingsForm::rangeError($fields['max_file_kb'], 'Размер файла', Settings::REACT_MIN_KB, Settings::REACT_MAX_KB, 'КБ')],
            SettingsForm::pixels($fields, [
                'max_width' => 'Максимальная ширина', 'max_height' => 'Максимальная высота',
            ], Settings::REACT_DIM_MIN, Settings::REACT_DIM_MAX),
            [
                $fields['formats'] === [] ? 'Отметьте хотя бы один разрешённый формат изображения.' : null,
                SettingsForm::rangeError($fields['personal_limit'], 'Личные реакции', Settings::REACT_PERSONAL_MIN, Settings::REACT_PERSONAL_MAX),
                SettingsForm::rangeError($fields['max_per_post'], 'Реакций на сообщение', Settings::REACT_PER_POST_MIN, Settings::REACT_PER_POST_MAX),
                SettingsForm::rangeError($fields['personal_quota_kb'], 'Квота личных реакций', Settings::REACT_QUOTA_MIN, Settings::REACT_QUOTA_MAX, 'КБ'),
            ]
        ));

        if ($errors) {
            SettingsForm::reject(
                $errors,
                array_merge(SettingsForm::joined($fields, 'formats'), ['form' => 'reactions']),
                '/admin/reactions'
            );
        }

        Settings::saveReactions($fields);

        SettingsForm::saved(
            SettingsForm::joined($current, 'formats'),
            SettingsForm::joined($fields, 'formats'),
            [
                'enabled' => 'реакции включены', 'allow_self' => 'реакции на свои сообщения',
                'max_file_kb' => 'размер файла, КБ', 'max_width' => 'макс. ширина, px',
                'max_height' => 'макс. высота, px', 'formats' => 'разрешённые форматы',
                'personal_limit' => 'лимит личных реакций',
                'max_per_post' => 'реакций на сообщение', 'personal_quota_kb' => 'квота личных реакций, КБ',
            ],
            'reaction.settings',
            'Настройки реакций',
            '/admin/reactions'
        );
    }

    // ---------- Каталог (и модерация личных) ----------

    public function store(): void
    {
        $this->requirePermission('admin.content');
        $s = Settings::reactions();

        [$title, $errors] = ReactionForm::title();
        $position = ReactionForm::position();
        $file = ReactionForm::upload($s, true);
        if ($file['error'] !== null) $errors[] = $file['error'];

        if ($errors) {
            ReactionForm::reject($errors, [
                'form' => 'reaction_new', 'title' => $title, 'position' => $position,
            ], '/admin/reactions');
        }

        $upload = $file['upload'];
        $result = Reaction::create($title, 0, true, $position, $upload);
        if (empty($result['ok'])) ReactionForm::saveFailed((string)$result['error'], '/admin/reactions');
        ModerationLog::record('reaction.create', 'Реакция «' . $title . '» добавлена в каталог', 0,
            ['reaction_id' => (int)$result['id'], 'ext' => $upload['ext'], 'size' => $upload['size']]);
        Session::flash('success', 'Реакция добавлена.');
        redirect('/admin/reactions');
    }

    public function edit(string $id): void
    {
        $this->requirePermission('admin.content');
        $r = Reaction::find((int)$id);
        if ($r === null) $this->abort(404, 'Реакция не найдена.');
        $this->view('admin/reaction_form', ['title' => 'Редактирование реакции', 'reaction' => $r, 'settings' => Settings::reactions()]);
    }

    public function updateRow(string $id): void
    {
        $this->requirePermission('admin.content');
        $r = Reaction::find((int)$id);
        if ($r === null) $this->abort(404, 'Реакция не найдена.');
        $s = Settings::reactions();

        [$title, $errors] = ReactionForm::title();
        $fields = [
            'title' => $title,
            'position' => ReactionForm::position((string)$r['position']),
            'is_visible' => Request::post('is_visible') === '1',
        ];
        $file = ReactionForm::upload($s, false);
        if ($file['error'] !== null) $errors[] = $file['error'];

        $editUrl = '/admin/reactions/' . $r['id'] . '/edit';
        if ($errors) {
            // Не теряем введённое: форма правки читает old() для title/position/is_visible.
            ReactionForm::reject($errors, [
                'form' => 'reaction_edit',
                'title' => $title,
                'position' => $fields['position'],
                'is_visible' => $fields['is_visible'] ? '1' : '0',
            ], $editUrl);
        }

        $result = Reaction::update($r['id'], $fields, $file['upload']);
        if (empty($result['ok'])) ReactionForm::saveFailed((string)$result['error'], $editUrl);
        ModerationLog::record('reaction.update', 'Реакция «' . $title . '» изменена' . ($file['upload'] !== null ? ' (заменён файл)' : ''),
            0, ['reaction_id' => $r['id'], 'owner_id' => $r['owner_id']]);
        Session::flash('success', 'Реакция обновлена.');
        redirect($this->back($r));
    }

    public function visibility(string $id): void
    {
        $this->requirePermission('admin.content');
        $r = Reaction::find((int)$id);
        if ($r === null) $this->abort(404, 'Реакция не найдена.');
        $visible = Request::post('visible') === '1';
        Reaction::setVisible($r['id'], $visible);
        ModerationLog::record('reaction.visibility',
            'Реакция «' . $r['title'] . '»: ' . ($visible ? 'показана в доступных' : 'скрыта из доступных'),
            0, ['reaction_id' => $r['id'], 'owner_id' => $r['owner_id']]);
        Session::flash('success', $visible ? 'Реакция показана в доступных.' : 'Реакция скрыта из доступных.');
        redirect($this->back($r));
    }

    public function delete(string $id): void
    {
        $this->requirePermission('admin.content');
        $r = Reaction::find((int)$id);
        if ($r === null) $this->abort(404, 'Реакция не найдена.');
        $result = Reaction::delete($r['id']);
        ModerationLog::record('reaction.delete',
            'Реакция «' . $r['title'] . '» удалена (снято отметок: ' . $result['removed'] . ')',
            0, ['reaction_id' => $r['id'], 'owner_id' => $r['owner_id'], 'removed' => $result['removed']]);
        Session::flash('success', 'Реакция удалена.');
        redirect($this->back($r));
    }

    public function personal(): void
    {
        $this->requirePermission('admin.content');
        $result = Reaction::personalPage(Paginator::currentPage());
        $this->view('admin/reactions_personal', [
            'title' => 'Личные реакции', 'rows' => $result['items'], 'pagination' => $result,
        ]);
    }

    private function back(array $r): string
    {
        return $r['owner_id'] > 0 || Request::post('return') === 'personal' ? '/admin/reactions/personal' : '/admin/reactions';
    }
}