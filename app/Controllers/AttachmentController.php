<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\FileDB;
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
        // Черновик в модалке автор убирает всегда (часть сценария загрузки);
        // опубликованное вложение — по праву attachment.delete (нет/свои/все).
        $allowed = $isDraft
            ? ((int)$a['user_id'] === Auth::id() && can('attachment.upload'))
            : Gate::allowsFor(Auth::user(), 'attachment.delete', (int)$a['user_id']);
        if (!$allowed) {
            if (Request::wantsJson()) $this->json(['ok' => false, 'errors' => ['Недостаточно прав для удаления вложения.']], 403);
            $this->abort(403, 'Недостаточно прав для удаления вложения.');
        }

        Attachment::remove((int)$id);

        if (!$isDraft) {
            ModerationLog::record(
                'attachment.delete',
                'Вложение «' . $a['name'] . '» удалено из сообщения',
                (int)$a['topic_id'],
                ['attachment_id' => (int)$id, 'post_id' => (int)$a['post_id'], 'owner_id' => (int)$a['user_id']]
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

        $ext = (string)$a['ext'];
        $useThumb = $thumb && !empty($a['thumb']);
        $raw = FileDB::get(Attachment::fileRel($id, $ext, $useThumb));
        if ($raw === null && $useThumb) $raw = FileDB::get(Attachment::fileRel($id, $ext));
        if ($raw === null) $this->abort(404, 'Файл вложения отсутствует.');

        $isImage = !empty($a['is_image']);
        $len = strlen($raw);
        if (!headers_sent()) {
            header('Content-Type: ' . ($isImage ? Attachment::mime($a) : 'application/octet-stream'));
            header('X-Content-Type-Options: nosniff');
            header('Accept-Ranges: bytes');
            header('Content-Length: ' . $len);
            // filename* (RFC 5987, UTF-8) + ASCII-fallback для старых клиентов.
            $asciiName = preg_replace('/[^A-Za-z0-9._-]/', '_', (string)$a['name']) ?: 'file';
            header('Content-Disposition: ' . ($isImage ? 'inline' : 'attachment')
                . '; filename="' . $asciiName . '"'
                . "; filename*=UTF-8''" . rawurlencode((string)$a['name']));
            header('Cache-Control: private, max-age=86400');
        }
        echo $raw;
    }
}