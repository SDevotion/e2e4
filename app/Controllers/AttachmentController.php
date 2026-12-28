<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\Db;
use App\Core\Gate;
use App\Core\Request;
use App\Core\Session;
use App\Models\Attachment;
use App\Models\ModerationLog;
use App\Models\Settings;

/**
 * Вложения: загрузка черновика из модалки (JSON), удаление (JSON из модалки,
 * flash+редирект из формы под сообщением), раздача файлов и миниатюр с
 * проверкой права attachment.view. Файлы лежат в закрытом storage и отдаются
 * только здесь; не-изображения — всегда как скачивание (octet-stream).
 *
 * Preflight живёт на ТОМ ЖЕ адресе /attachment/upload: если в POST есть поле
 * sha256 и нет файла — это пробник по хэшу. Маршрут, CSRF, право и троттлинг
 * общие с обычной загрузкой, отдельная точка входа не нужна. Ответ пробника:
 * {ok:true, reused:true, attachment:{…}} — байты не передавались;
 * {ok:false, miss:true} — клиент отправляет файл обычным путём.
 *
 * Раздача проверяет ДВА контура: право attachment.view и видимость объекта-
 * владельца. Путь берётся из Attachment::filePath() — блоб по хэшу либо
 * legacy-файл.
 *
 * v6.5 (perf): раздача может делегироваться веб-серверу — APP_XACCEL_PREFIX
 * (nginx X-Accel-Redirect) или APP_XSENDFILE (Apache mod_xsendfile); оба
 * выключены по умолчанию (public/index.php). Контроллер по-прежнему проверяет
 * право/видимость и сам отвечает на 304 (без файлового I/O), но байты шлёт
 * сервер: FPM-воркер свободен на всё время скачивания, Range/докачку (включая
 * мультидиапазоны) обрабатывает сервер. Без делегирования тело отдаётся
 * потоком (fread), поддержан одиночный Range (206) — прежний путь.
 */
final class AttachmentController extends Controller
{
    public function upload(): void
    {
        $this->requirePermission('attachment.upload');
        if (!Settings::attachments()['enabled']) {
            $this->formFail(['Вложения отключены администратором.']);
        }
        $this->throttle('attachment.upload', 60, 300, '/', (string)Auth::id());

        if (random_int(1, 20) === 1) Attachment::gcDrafts(Auth::id());

        // Пробник по хэшу: файла в запросе нет, пришёл только отпечаток.
        $sha256 = trim((string)($_POST['sha256'] ?? ''));
        if ($sha256 !== '') {
            $result = Attachment::probe(
                $sha256,
                (string)($_POST['name'] ?? ''),
                (int)($_POST['size'] ?? 0),
                Auth::id()
            );
            if (!empty($result['ok'])) {
                $this->json(['ok' => true, 'reused' => true, 'attachment' => $result['attachment']]);
            }
            if (!empty($result['error'])) {
                $this->formFail([(string)$result['error']]);
            }
            $this->json(['ok' => false, 'miss' => true]);
        }

        $file = $_FILES['file'] ?? null;
        if (!is_array($file) || is_array($file['name'] ?? null)) {
            $this->formFail(['Выберите файл для загрузки.']);
        }

        $result = Attachment::create($file, Auth::id());
        if (empty($result['ok'])) {
            $this->formFail([(string)($result['error'] ?? 'Не удалось загрузить файл.')]);
        }
        $this->json(['ok' => true, 'attachment' => $result['attachment']]);
    }

    public function delete(string $id): void
    {
        $this->requireAuth();
        $a = Attachment::find((int)$id);
        if ($a === null) {
            if (Request::wantsJson()) $this->json(['ok' => false, 'errors' => ['Вложение не найдено.']], 404);
            $this->abort(404, 'Вложение не найдено.');
        }

        $isDraft = (int)$a['post_id'] === 0;
        // Черновик в модалке автор убирает ВСЕГДА (часть сценария загрузки).
        // Опубликованное вложение — по праву attachment.delete (нет/свои/все).
        $allowed = $isDraft
            ? ((int)$a['user_id'] === Auth::id())
            : Gate::allowsFor(Auth::user(), 'attachment.delete', (int)$a['user_id']);
        if (!$allowed) {
            if (Request::wantsJson()) $this->json(['ok' => false, 'errors' => ['Недостаточно прав для удаления.']], 403);
            $this->abort(403, 'Недостаточно прав для удаления.');
        }

        Attachment::remove((int)$a['id']);

        if (!$isDraft) {
            ModerationLog::record(
                'attachment.delete',
                'Вложение «' . $a['name'] . '» удалено из сообщения',
                (int)$a['topic_id'],
                ['attachment_id' => (int)$a['id'], 'post_id' => (int)$a['post_id'], 'owner_id' => (int)$a['user_id']]
            );
        }

        if (Request::wantsJson()) $this->json(['ok' => true]);

        $return = Request::input('return_to', '/');
        if (preg_match('~^/topic/\d+(\?page=\d+)?(#post-\d+)?$~', $return) !== 1) $return = '/';
        Session::flash('success', 'Вложение удалено.');
        redirect($return);
    }

    public function file(string $id): void
    {
        $this->serve((int)$id, false);
    }

    public function thumb(string $id): void
    {
        $this->serve((int)$id, true);
    }

    private function serve(int $id, bool $thumb): void
    {
        if (!can('attachment.view')) $this->abort(403, 'Недостаточно прав для просмотра вложений.');

        $a = Attachment::find($id);
        if ($a === null) $this->abort(404, 'Вложение не найдено.');
        if (!$this->attachmentVisible($a)) $this->abort(404, 'Вложение не найдено.');

        $useThumb = $thumb && !empty($a['thumb']);
        // Путь с учётом дедупликации: блоб по хэшу или legacy-файл на id.
        $rel = Attachment::filePath($a, $useThumb);
        if ($rel === null && $useThumb) $rel = Attachment::filePath($a, false);
        if ($rel === null) $this->abort(404, 'Файл вложения отсутствует.');

        $path = STORAGE_PATH . '/' . $rel;
        clearstatcache(true, $path);
        if (!is_file($path)) $this->abort(404, 'Файл вложения отсутствует.');

        $isImage = !empty($a['is_image']);
        $len = (int)@filesize($path);
        $etag = '"att-' . $id . '-' . $len . '-' . ($useThumb ? 't' : 'f') . '"';
        $lastModified = (int)($a['created_at'] ?? 0);

        $inm = trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
        $ims = (int)strtotime((string)($_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? ''));
        $notModified = ($inm !== '' && $inm === $etag)
            || ($inm === '' && $lastModified > 0 && $ims > 0 && $ims >= $lastModified);
        if ($notModified) {
            http_response_code(304);
            if (!headers_sent()) {
                header('ETag: ' . $etag);
                header('Cache-Control: private, max-age=86400');
            }
            return;
        }

        // Делегирование раздачи веб-серверу (выключено по умолчанию). 304 выше
        // уже обработан PHP; Range/416 берёт на себя сервер. Content-Length и
        // Accept-Ranges не задаём — их выставит сервер по реальному файлу.
        // Путь — из filePath() (хэш-валидированный блоб), не из ввода клиента.
        $accel = defined('APP_XACCEL_PREFIX') ? rtrim((string)APP_XACCEL_PREFIX, '/') : '';
        $sendfile = defined('APP_XSENDFILE') && (bool)APP_XSENDFILE;
        if ($accel !== '' || $sendfile) {
            if (!headers_sent()) {
                $this->fileHeaders($a, $isImage, $etag, $lastModified);
                header($accel !== ''
                    ? 'X-Accel-Redirect: ' . $accel . '/' . ltrim($rel, '/')
                    : 'X-Sendfile: ' . $path);
            }
            return;
        }

        // Одиночный Range (докачка). Мультидиапазоны не поддерживаем — отдаём 200.
        $start = 0;
        $end = $len - 1;
        $isRange = false;
        $rangeHeader = trim((string)($_SERVER['HTTP_RANGE'] ?? ''));
        if ($rangeHeader !== '' && preg_match('/^bytes=(\d*)-(\d*)$/', $rangeHeader, $rm) === 1) {
            $s = $rm[1];
            $e = $rm[2];
            if ($s === '' && $e !== '') {
                $suffix = (int)$e;
                if ($suffix > 0) { $start = max(0, $len - $suffix); $isRange = true; }
            } elseif ($s !== '') {
                $start = (int)$s;
                $end = ($e === '') ? $len - 1 : (int)$e;
                $isRange = true;
            }
            if ($isRange && ($start > $end || $start >= $len)) {
                http_response_code(416);
                if (!headers_sent()) header('Content-Range: bytes */' . $len);
                return;
            }
            if ($isRange) $end = min($end, $len - 1);
        }

        $fh = @fopen($path, 'rb');
        if ($fh === false) $this->abort(404, 'Файл вложения отсутствует.');

        http_response_code($isRange ? 206 : 200);
        if (!headers_sent()) {
            $this->fileHeaders($a, $isImage, $etag, $lastModified);
            header('Accept-Ranges: bytes');
            header('Content-Length: ' . ($end - $start + 1));
            if ($isRange) header('Content-Range: bytes ' . $start . '-' . $end . '/' . $len);
        }

        // Потоковая отдача: файл не держим в памяти.
        if ($start > 0) fseek($fh, $start);
        $remaining = $end - $start + 1;
        while ($remaining > 0 && !feof($fh)) {
            $chunk = fread($fh, min(262144, $remaining));
            if ($chunk === false || $chunk === '') break;
            echo $chunk;
            $remaining -= strlen($chunk);
        }
        fclose($fh);
    }

    /**
     * Общие заголовки раздачи (одинаковы для PHP-потока и делегирования
     * серверу): тип, nosniff, ETag/Last-Modified, имя файла, приватный кэш.
     * Content-Length/Accept-Ranges/Content-Range — только у PHP-пути: при
     * делегировании их выставляет веб-сервер.
     */
    private function fileHeaders(array $a, bool $isImage, string $etag, int $lastModified): void
    {
        header('Content-Type: ' . ($isImage ? Attachment::mime($a) : 'application/octet-stream'));
        header('X-Content-Type-Options: nosniff');
        header('ETag: ' . $etag);
        if ($lastModified > 0) header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $lastModified) . ' GMT');
        // filename* (RFC 5987, UTF-8) + ASCII-fallback для старых клиентов.
        $asciiName = preg_replace('/[^A-Za-z0-9._-]/', '_', (string)$a['name']) ?: 'file';
        header('Content-Disposition: ' . ($isImage ? 'inline' : 'attachment')
            . '; filename="' . $asciiName . '"'
            . "; filename*=UTF-8''" . rawurlencode((string)$a['name']));
        header('Cache-Control: private, max-age=86400');
    }

    /**
     * Видимость объекта-владельца (право attachment.view проверено выше).
     * Опубликованный файл — только если сообщение живо; черновик/закреплённый —
     * владелец, а для закреплённых ещё и тот, кто вправе править publication.
     */
    private function attachmentVisible(array $a): bool
    {
        $postId = (int)$a['post_id'];
        if ($postId > 0) {
            // Existence без тела: раздача не должна читать до 1 МБ на каждый файл.
            return Db::scalar(
                'SELECT 1 FROM posts WHERE topic_id = ? AND id = ?',
                [(int)$a['topic_id'], $postId]
            ) !== null;
        }
        $owner = (int)$a['user_id'];
        if (Auth::id() === $owner) return true;
        if ((int)$a['scheduled_id'] > 0) {
            return Gate::allowsFor(Auth::user(), 'scheduled.edit', $owner);
        }
        return false;
    }
}