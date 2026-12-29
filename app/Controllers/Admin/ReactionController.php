<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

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
 */
final class ReactionController extends BaseController
{
    private const ENCODING_ERROR = 'Текст содержит недопустимые символы: ожидается корректный UTF-8 без управляющих символов.';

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
            'enabled'        => Request::post('enabled') === '1',
            'allow_self'     => Request::post('allow_self') === '1',
            'max_file_kb'    => (int)Request::post('max_file_kb', (string)$current['max_file_kb']),
            'max_width'      => (int)Request::post('max_width', (string)$current['max_width']),
            'max_height'     => (int)Request::post('max_height', (string)$current['max_height']),
            'formats'        => Settings::normalizeReactionFormats(Request::postArray('formats')),
            'personal_limit' => (int)Request::post('personal_limit', (string)$current['personal_limit']),
            'max_per_post'   => (int)Request::post('max_per_post', (string)$current['max_per_post']),
            'personal_quota_kb' => (int)Request::post('personal_quota_kb', (string)$current['personal_quota_kb']),
        ];

        $errors = [];
        if ($fields['max_file_kb'] < Settings::REACT_MIN_KB || $fields['max_file_kb'] > Settings::REACT_MAX_KB) {
            $errors[] = 'Размер файла: укажите число КБ от ' . Settings::REACT_MIN_KB . ' до ' . Settings::REACT_MAX_KB . '.';
        }
        foreach (['max_width' => 'Максимальная ширина', 'max_height' => 'Максимальная высота'] as $key => $label) {
            if ($fields[$key] < Settings::REACT_DIM_MIN || $fields[$key] > Settings::REACT_DIM_MAX) {
                $errors[] = $label . ': укажите число пикселей от ' . Settings::REACT_DIM_MIN . ' до ' . Settings::REACT_DIM_MAX . '.';
            }
        }
        if ($fields['formats'] === []) $errors[] = 'Отметьте хотя бы один разрешённый формат изображения.';
        if ($fields['personal_limit'] < Settings::REACT_PERSONAL_MIN || $fields['personal_limit'] > Settings::REACT_PERSONAL_MAX) {
            $errors[] = 'Личные реакции: укажите число от ' . Settings::REACT_PERSONAL_MIN . ' до ' . Settings::REACT_PERSONAL_MAX . '.';
        }
        if ($fields['max_per_post'] < Settings::REACT_PER_POST_MIN || $fields['max_per_post'] > Settings::REACT_PER_POST_MAX) {
            $errors[] = 'Реакций на сообщение: укажите число от ' . Settings::REACT_PER_POST_MIN . ' до ' . Settings::REACT_PER_POST_MAX . '.';
        }
        if ($fields['personal_quota_kb'] < Settings::REACT_QUOTA_MIN || $fields['personal_quota_kb'] > Settings::REACT_QUOTA_MAX) {
            $errors[] = 'Квота личных реакций: укажите число КБ от ' . Settings::REACT_QUOTA_MIN . ' до ' . Settings::REACT_QUOTA_MAX . '.';
        }

        if ($errors) {
            foreach ($errors as $error) Session::flash('error', $error);
            $old = $fields;
            $old['formats'] = implode(', ', $fields['formats']);
            Session::flashOld(array_merge($old, ['form' => 'reactions']));
            redirect('/admin/reactions');
        }

        Settings::saveReactions($fields);

        $before = $current;
        $before['formats'] = implode(', ', $current['formats']);
        $after = $fields;
        $after['formats'] = implode(', ', $fields['formats']);
        $changes = ModerationLog::diff($before, $after, [
            'enabled' => 'реакции включены', 'allow_self' => 'реакции на свои сообщения',
            'max_file_kb' => 'размер файла, КБ', 'max_width' => 'макс. ширина, px',
            'max_height' => 'макс. высота, px', 'formats' => 'разрешённые форматы',
            'personal_limit' => 'лимит личных реакций',
            'max_per_post' => 'реакций на сообщение', 'personal_quota_kb' => 'квота личных реакций, КБ',
        ]);
        ModerationLog::record('reaction.settings',
            $changes === [] ? 'Настройки реакций сохранены без изменений' : 'Настройки реакций: ' . implode('; ', $changes),
            0, $after);

        Session::flash('success', 'Настройки реакций сохранены.');
        redirect('/admin/reactions');
    }

    // ---------- Каталог (и модерация личных) ----------

    public function store(): void
    {
        $this->requirePermission('admin.content');
        $s = Settings::reactions();

        $title = trim(Request::postText('title'));
        $position = max(0, min(1000, (int)Request::post('position', '0')));
        $errors = [];
        if (Request::invalidText() !== []) $errors[] = self::ENCODING_ERROR;
        $titleError = Reaction::titleError($title);
        if ($titleError !== null) $errors[] = $titleError;
        $upload = null;
        $file = $_FILES['file'] ?? null;
        if (!is_array($file) || (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            $errors[] = 'Выберите изображение реакции.';
        } else {
            $upload = Reaction::validateUpload($file, $s);
            if (empty($upload['ok'])) $errors[] = (string)$upload['error'];
        }
        if ($errors) {
            foreach ($errors as $error) Session::flash('error', $error);
            Session::flashOld(['form' => 'reaction_new', 'title' => $title, 'position' => $position]);
            redirect('/admin/reactions');
        }

        $result = Reaction::create($title, 0, true, $position, $upload);
        if (empty($result['ok'])) {
            Session::flash('error', (string)$result['error']);
            redirect('/admin/reactions');
        }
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

        $title = trim(Request::postText('title'));
        $errors = [];
        if (Request::invalidText() !== []) $errors[] = self::ENCODING_ERROR;
        $titleError = Reaction::titleError($title);
        if ($titleError !== null) $errors[] = $titleError;
        $fields = [
            'title' => $title,
            'position' => max(0, min(1000, (int)Request::post('position', (string)$r['position']))),
            'is_visible' => Request::post('is_visible') === '1',
        ];
        $upload = null;
        $file = $_FILES['file'] ?? null;
        if (is_array($file) && (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $upload = Reaction::validateUpload($file, $s);
            if (empty($upload['ok'])) $errors[] = (string)$upload['error'];
        }
        if ($errors) {
            foreach ($errors as $error) Session::flash('error', $error);
            // Не теряем введённое: форма правки читает old() для title/position/is_visible.
            Session::flashOld([
                'form' => 'reaction_edit',
                'title' => $title,
                'position' => $fields['position'],
                'is_visible' => $fields['is_visible'] ? '1' : '0',
            ]);
            redirect('/admin/reactions/' . $r['id'] . '/edit');
        }

        $result = Reaction::update($r['id'], $fields, $upload);
        if (empty($result['ok'])) {
            Session::flash('error', (string)$result['error']);
            redirect('/admin/reactions/' . $r['id'] . '/edit');
        }
        ModerationLog::record('reaction.update', 'Реакция «' . $title . '» изменена' . ($upload !== null ? ' (заменён файл)' : ''),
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