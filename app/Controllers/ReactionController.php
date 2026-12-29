<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\Db;
use App\Core\Files;
use App\Core\Gate;
use App\Core\Request;
use App\Core\Session;
use App\Models\Reaction;
use App\Models\Settings;

/**
 * Реакции: тумблер под сообщением (JSON для fetch, flash+редирект без JS),
 * раздача картинок из закрытого storage и страницы личных реакций.
 *
 * Иконка реакции видна всем, включая приватную: приватность закрывает не
 * картинку, а доступность — чужая приватная не показывается в пикере и
 * поставить её нельзя. Стоящие отметки рисуются обычной иконкой, без подмены.
 * Скрытая (is_visible=0) продолжает отдаваться — стоящие отметки не должны
 * превращаться в битые img. Доступность для постановки проверяет только сервер.
 *
 * v6.5 (perf): раздача картинки может делегироваться веб-серверу — теми же
 * константами, что и вложения (APP_XACCEL_PREFIX / APP_XSENDFILE, выключены
 * по умолчанию). Проверки доступности и сильный ETag по содержимому остаются
 * в PHP (хэш байтов лежит в строке reactions, читать файл не нужно); байты шлёт сервер — воркер
 * свободен на всё время отдачи, Range/докачку обрабатывает сервер. Тот же
 * internal-location storage покрывает и reactions/, и attachments/files/.
 */
final class ReactionController extends Controller
{
    private const ENCODING_ERROR = 'Текст содержит недопустимые символы: ожидается корректный UTF-8 без управляющих символов.';

    // ---------- Тумблер ----------

    public function toggle(string $topicId, string $postId): void
    {
        $topicId = (int)$topicId;
        $postId  = (int)$postId;
        $returnTo = $this->returnTo($topicId, $postId);

        $this->requirePermission('reaction.use');
        $s = Settings::reactions();
        if (!$s['enabled']) $this->fail(['Реакции отключены администратором.'], $returnTo);
        $this->throttle('reaction.toggle', 120, 300, $returnTo, (string)Auth::id());

        $reactionId = (int)Request::post('reaction_id', '0');
        if ($reactionId <= 0) $this->fail(['Реакция не найдена.'], $returnTo);
        $userId = Auth::id();
        // Желаемое состояние от клиента: повтор запроса (сетевой ретрай,
        // «повторить отправку» браузером) не инвертирует применённое действие.
        $desired = match (Request::post('desired')) {
            'on'    => true,
            'off'   => false,
            default => null,
        };

        // Правила постановки проверяются ВНУТРИ транзакции тумблера: снаружи
        // между проверкой и записью отметку может снять параллельный запрос, и
        // проверенное «снятие» стало бы непроверенной постановкой. Чтения здесь
        // точечные (Db::scalar / Reaction::find) — мимо per-request мемо тем и
        // сообщений, то есть видят текущее состояние БД. Снятие своей отметки
        // guard не вызывает: оно разрешено всегда.
        $guard = static function () use ($topicId, $postId, $userId, $reactionId, $s): ?string {
            $authorId = Db::scalar('SELECT author_id FROM posts WHERE topic_id = ? AND id = ?', [$topicId, $postId]);
            if ($authorId === null) return 'Сообщение не найдено.';
            $closed = Db::scalar('SELECT is_closed FROM topics WHERE id = ?', [$topicId]);
            if ($closed === null) return 'Тема не найдена.';
            if ((int)$closed === 1) return 'Тема закрыта — новые реакции недоступны.';
            if ((int)$authorId === $userId && empty($s['allow_self'])) {
                return 'Реагировать на свои сообщения запрещено настройками форума.';
            }
            $r = Reaction::find($reactionId);
            if ($r === null) return 'Реакция не найдена.';
            if (!Reaction::usableBy($r, $userId)) {
                return ($r['owner_id'] > 0 && !$r['is_public'])
                    ? 'Это приватная реакция — использовать её может только автор.'
                    : 'Эта реакция сейчас недоступна.';
            }
            return null;
        };

        $result = Reaction::toggle($topicId, $postId, $userId, $reactionId, $guard, $desired);
        if (is_string($result)) $this->fail([$result], $returnTo);
        if ($result === null) $this->fail(['Сообщение или реакция больше не существует.'], $returnTo);

        if (Request::wantsJson()) {
            // Отдаём и id доступных реакций: пока страница открыта, реакцию
            // могли скрыть, удалить или сделать приватной — клиент уберёт из
            // пикера пункты, которых больше нет. Только id, а не полный список
            // с адресами и подписями: гонять его на каждый клик незачем.
            $this->json([
                'ok'         => true,
                'items'      => Reaction::itemsFresh($topicId, $postId),
                'picker_ids' => array_column(Reaction::availableFor($userId), 'id'),
            ]);
        }
        redirect($returnTo);
    }

    private function returnTo(int $topicId, int $postId): string
    {
        $return = Request::post('return_to', '/topic/' . $topicId);
        // Возврат — только в СВОЮ тему: адрес приходит от клиента, и чужой id
        // уводил бы пользователя на другую тему после реакции.
        if (preg_match('~^/topic/(\d+)(\?page=\d+)?(#post-\d+)?$~', $return, $m) !== 1 || (int)$m[1] !== $topicId) {
            $return = topic_url($topicId, 1, 'post-' . $postId);
        }
        return $return;
    }

    private function fail(array $errors, string $returnTo): never
    {
        if (Request::wantsJson()) $this->formFail($errors);
        foreach ($errors as $error) Session::flash('error', $error);
        redirect($returnTo);
    }

    // ---------- Раздача файла ----------

    public function file(string $id): void
    {
        // Выключенные реакции закрывают картинки для всех, кроме администратора
        // раздела: ему нужно видеть иконки, чтобы решить, что включать обратно.
        // Сессия на этом пути жива — App закрывает её ПОСЛЕ вызова контроллера.
        if (!Settings::reactions()['enabled'] && !Gate::allows(Auth::user(), 'admin.content')) {
            $this->abort(404, 'Реакция не найдена.');
        }
        $r = Reaction::find((int)$id);
        if ($r === null) $this->abort(404, 'Реакция не найдена.');
        // Иконка видна всем (в т.ч. приватная): приватность ограничивает
        // использование (usableBy), а не показ картинки.

        $rel = Reaction::rel($r['id'], $r['ext'], $r['hash']);
        // Хэш байтов известен из строки: ETag, 304 и делегирование веб-серверу
        // обходятся без чтения файла. Пустой хэш (строка без колонки hash) —
        // считаем по содержимому, как раньше.
        $version = Reaction::version($r);
        $raw = null;
        if ($version === '') {
            $raw = Files::get($rel);
            if ($raw === null) $this->abort(404, 'Файл реакции отсутствует.');
            $version = substr(sha1($raw), 0, 16);
        }
        $etag = '"r-' . $r['id'] . '-' . $version . '"';
        // Долгий кэш — только для адреса с текущей версией: файл этой версии
        // неизменяем (в имени хэш байтов), подменить байты под ним нельзя.
        // Без версии или с устаревшей — коротко и с обязательной проверкой:
        // отдаём текущую картинку, а не ту, которую просит старый адрес.
        $cache = (string)($_GET['v'] ?? '') === $version
            ? 'private, max-age=31536000, immutable'
            : 'private, max-age=60, must-revalidate';
        $inm  = trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
        if ($inm !== '' && $inm === $etag) {
            http_response_code(304);
            if (!headers_sent()) {
                header('ETag: ' . $etag);
                header('Cache-Control: ' . $cache);
            }
            return;
        }

        // Делегирование раздачи веб-серверу (выключено по умолчанию, как у
        // вложений). ETag/304 выше уже посчитаны PHP по хэшу из строки; байты шлёт
        // сервер — FPM-воркер свободен на всё время отдачи. Content-Length не
        // задаём: его выставит сервер по реальному файлу. Путь — из Reaction::rel
        // (id + ext + хэш из БД), не из ввода клиента; существование проверено
        // ниже по is_file (404 до делегирования).
        $accel = defined('APP_XACCEL_PREFIX') ? rtrim((string)APP_XACCEL_PREFIX, '/') : '';
        $sendfile = defined('APP_XSENDFILE') && (bool)APP_XSENDFILE;
        if ($accel !== '' || $sendfile) {
            // Существование подтверждаем без чтения байтов: их шлёт сервер.
            $abs = Files::path($rel);
            clearstatcache(true, $abs);
            if (!is_file($abs)) $this->abort(404, 'Файл реакции отсутствует.');
            if (!headers_sent()) {
                header('Content-Type: ' . Reaction::mime($r));
                header('X-Content-Type-Options: nosniff');
                header('Content-Disposition: inline');
                header('ETag: ' . $etag);
                header('Cache-Control: ' . $cache);
                header($accel !== ''
                    ? 'X-Accel-Redirect: ' . $accel . '/' . ltrim($rel, '/')
                    : 'X-Sendfile: ' . STORAGE_PATH . '/' . $rel);
            }
            return;
        }

        // Байты нужны только здесь: 304 и делегирование обошлись без чтения.
        if ($raw === null) {
            $raw = Files::get($rel);
            if ($raw === null) $this->abort(404, 'Файл реакции отсутствует.');
        }
        if (!headers_sent()) {
            header('Content-Type: ' . Reaction::mime($r));
            header('X-Content-Type-Options: nosniff');
            header('Content-Disposition: inline');
            header('ETag: ' . $etag);
            header('Content-Length: ' . strlen($raw));
            header('Cache-Control: ' . $cache);
        }
        echo $raw;
    }

    // ---------- Личные реакции ----------

    private function requirePersonal(): array
    {
        $this->requirePermission('reaction.personal');
        $s = Settings::reactions();
        if (!$s['enabled']) {
            Session::flash('error', 'Реакции отключены администратором.');
            redirect('/');
        }
        return $s;
    }

    public function mine(): void
    {
        $s = $this->requirePersonal();
        $rows = Reaction::personalFor(Auth::id());
        // Счётчики только своих реакций — одним GROUP BY по списку id.
        $usage = Reaction::usageCounts(array_column($rows, 'id'));

        $this->view('reactions/index', [
            'title' => 'Мои реакции', 'reactions' => $rows, 'usage' => $usage,
            'limit' => $s['personal_limit'], 'settings' => $s,
        ]);
    }

    public function create(): void
    {
        $s = $this->requirePersonal();
        if (count(Reaction::personalFor(Auth::id())) >= $s['personal_limit']) {
            Session::flash('error', 'Достигнут лимит личных реакций: ' . $s['personal_limit'] . '.');
            redirect('/reactions');
        }
        $this->view('reactions/form', ['title' => 'Новая реакция', 'reaction' => null, 'settings' => $s]);
    }

    public function store(): void
    {
        $s = $this->requirePersonal();
        $this->throttle('reaction.create', 10, 300, '/reactions/new', (string)Auth::id());

        [$title, $errors] = $this->titleInput();
        $isPublic = Request::post('is_public') === '1';

        if (count(Reaction::personalFor(Auth::id())) >= $s['personal_limit']) {
            $errors[] = 'Достигнут лимит личных реакций: ' . $s['personal_limit'] . '.';
        }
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
            Session::flashOld(['form' => 'reaction', 'title' => $title, 'is_public' => $isPublic ? '1' : '0']);
            redirect('/reactions/new');
        }

        $result = Reaction::create($title, Auth::id(), $isPublic, 0, $upload);
        if (empty($result['ok'])) {
            Session::flash('error', (string)$result['error']);
            redirect('/reactions/new');
        }
        Session::flash('success', 'Реакция создана.');
        redirect('/reactions');
    }

    public function edit(string $id): void
    {
        $s = $this->requirePersonal();
        $r = $this->ownReaction((int)$id);
        $this->view('reactions/form', ['title' => 'Редактирование реакции', 'reaction' => $r, 'settings' => $s]);
    }

    public function update(string $id): void
    {
        $s = $this->requirePersonal();
        $r = $this->ownReaction((int)$id);
        // Замена файла не лимитировалась вовсе: создание ограничено, а правка
        // позволяла бесконечно перезаписывать байты (I/O и гонки с чтением).
        $this->throttle('reaction.update', 20, 300, '/reactions/' . $r['id'] . '/edit', (string)Auth::id());

        [$title, $errors] = $this->titleInput();
        $fields = ['title' => $title, 'is_public' => Request::post('is_public') === '1'];

        $upload = null;
        $file = $_FILES['file'] ?? null;
        if (is_array($file) && (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $upload = Reaction::validateUpload($file, $s);
            if (empty($upload['ok'])) $errors[] = (string)$upload['error'];
        }

        if ($errors) {
            foreach ($errors as $error) Session::flash('error', $error);
            Session::flashOld(['form' => 'reaction', 'title' => $title, 'is_public' => $fields['is_public'] ? '1' : '0']);
            redirect('/reactions/' . $r['id'] . '/edit');
        }

        $result = Reaction::update($r['id'], $fields, $upload);
        if (empty($result['ok'])) {
            Session::flash('error', (string)$result['error']);
            redirect('/reactions/' . $r['id'] . '/edit');
        }
        Session::flash('success', 'Реакция обновлена.');
        redirect('/reactions');
    }

    public function delete(string $id): void
    {
        $this->requirePersonal();
        $r = $this->ownReaction((int)$id);
        $result = Reaction::delete($r['id']);
        if (empty($result['ok'])) {
            Session::flash('error', 'Реакция не найдена — возможно, она уже удалена.');
            redirect('/reactions');
        }
        Session::flash('success', 'Реакция удалена' . ($result['removed'] > 0 ? ' (снято отметок: ' . $result['removed'] . ')' : '') . '.');
        redirect('/reactions');
    }

    private function ownReaction(int $id): array
    {
        $r = Reaction::find($id);
        if ($r === null || $r['owner_id'] <= 0) $this->abort(404, 'Реакция не найдена.');
        if ($r['owner_id'] !== Auth::id()) $this->abort(403, 'Это чужая личная реакция.');
        return $r;
    }

    /** @return array{0:string,1:string[]} */
    private function titleInput(): array
    {
        $title = trim(Request::postText('title'));
        $errors = [];
        if (Request::invalidText() !== []) $errors[] = self::ENCODING_ERROR;
        $titleError = Reaction::titleError($title);
        if ($titleError !== null) $errors[] = $titleError;
        return [$title, $errors];
    }
}