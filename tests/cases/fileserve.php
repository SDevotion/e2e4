<?php
declare(strict_types=1);

use App\Core\Auth;
use App\Core\Blobs;
use App\Core\Db;
use App\Core\Files;
use App\Core\Gate;
use App\Core\Session;
use App\Controllers\AttachmentController;
use App\Controllers\ReactionController;
use App\Models\Attachment;
use App\Models\Post;
use App\Models\Reaction;
use App\Models\Role;
use App\Models\Settings;
use App\Models\Topic;
use App\Models\User;

/**
 * Характеризационные тесты раздачи файлов (этап 2 рефакторинга).
 *
 * Закрепляют ТЕКУЩЕЕ поведение AttachmentController::serve() и
 * ReactionController::file() перед выносом общего FileResponse: ETag/304,
 * Cache-Control, Range/206/416, делегирование веб-серверу и контуры доступа.
 * Продакшн-код не меняется — тесты описывают то, что уже есть, включая
 * неочевидное (If-Modified-Since игнорируется, если пришёл If-None-Match).
 *
 * Заголовки в CLI снять штатно нечем (headers_list() пуст), поэтому подключён
 * рекордер tests/header-shim.php — перехватчик App\Controllers\header(),
 * который делегирует глобальному header(). Ответы с exit (403/404) и режимы
 * делегирования (константы define необратимы в процессе) гоняются в дочернем
 * процессе job=filerequest.
 */

require_once __DIR__ . '/../header-shim.php';

function fsHeaders(): array
{
    return $GLOBALS['__fs_headers'] ?? [];
}

/** Последнее значение заголовка (как при replace=true) или null. */
function fsHeader(string $name): ?string
{
    $out = null;
    foreach (fsHeaders() as $h) {
        if (stripos($h, $name . ':') === 0) $out = trim(substr($h, strlen($name) + 1));
    }
    return $out;
}

/** Вызов контроллера как «запрос»: свои заголовки/GET, снятие тела и статуса. */
function fsRun(callable $fn, array $server = [], array $get = []): array
{
    $savedS = [];
    foreach ($server as $k => $v) { $savedS[$k] = $_SERVER[$k] ?? null; $_SERVER[$k] = $v; }
    $savedG = $_GET;
    foreach ($get as $k => $v) $_GET[$k] = $v;
    $GLOBALS['__fs_headers'] = [];
    http_response_code(200);
    ob_start();
    try {
        $fn();
    } finally {
        $body = (string)ob_get_clean();
        foreach ($savedS as $k => $v) { if ($v === null) unset($_SERVER[$k]); else $_SERVER[$k] = $v; }
        $_GET = $savedG;
    }
    return ['status' => http_response_code(), 'body' => $body, 'headers' => fsHeaders()];
}

function fsSetup(array $perms = ['attachment.view' => true, 'reaction.use' => true]): array
{
    seedForum();
    Role::create('viewer', 'Наблюдатель', 1, $perms);
    Gate::flush();
    $u = User::create('viewer', 'v@example.com', 'secret123');
    User::setRole((int)$u['id'], 'viewer');
    setStatic(Auth::class, 'cached', null);
    setStatic(Auth::class, 'cachedId', 0);
    setStatic(Auth::class, 'resolved', false);
    Session::start();
    $_SESSION['user_id']    = (int)$u['id'];
    $_SESSION['auth_stamp'] = (int)$u['password_changed_at'];
    $t = Topic::create(1, (int)$u['id'], 'Тема');
    $p = Post::create((int)$t['id'], (int)$u['id'], 'текст');
    Topic::onNewPost((int)$t['id'], (int)$u['id'], (int)$p['id']);
    return [(int)$u['id'], (int)$t['id'], (int)$p['id']];
}

/** Строка вложения + блоб, без $_FILES. post_id = 0 — черновик. */
function fsAttach(int $uid, int $tid, int $pid, string $name, string $data, bool $isImage = false): array
{
    $ext  = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $hash = hash('sha256', $data);
    Blobs::acquire($hash, $data);
    Db::run(
        'INSERT INTO attachments(user_id, topic_id, post_id, scheduled_id, name, ext, size,
                is_image, width, height, thumb, created_at, hash, thumb_hash, src_key)
         VALUES(?, ?, ?, 0, ?, ?, ?, ?, 0, 0, 0, ?, ?, ?, ?)',
        [$uid, $tid, $pid, $name, $ext, strlen($data), $isImage ? 1 : 0, time() - 1000, $hash, '', '']
    );
    return Attachment::find((int)Db::pdo()->lastInsertId());
}

function fsReaction(): array
{
    $up = ['ext' => 'png', 'size' => 3, 'width' => 1, 'height' => 1, 'raw' => 'abc'];
    $id = (int)Reaction::create('Иконка', 0, true, 1, $up)['id'];
    return Reaction::find($id);
}

/**
 * Ответ раздачи из дочернего процесса: статус, тело, заголовки.
 * Нюанс CLI: код, который контроллер не выставил явно (успешная раздача
 * иконки, ветка делегирования), снимается как false — буферы уже сброшены.
 * Явно выставленные 200/206/304/403/404 читаются нормально.
 */
function fsChild(array $spec): array
{
    Files::put('test/filereq.json', json_encode($spec, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $runs = runChildren('filerequest', 1, 1);
    if ($runs === []) return [];
    assertChildrenOk($runs);
    return childResult($runs[0]);
}

// ---------- Вложения: 200 и заголовки ----------

test('раздача: вложение 200 — ETag, приватный кэш, octet-stream и скачивание', function () {
    [$uid, $tid, $pid] = fsSetup();
    $a = fsAttach($uid, $tid, $pid, 'отчёт.txt', '0123456789');
    $r = fsRun(static fn () => (new AttachmentController())->file((string)$a['id']));

    assertSame(200, $r['status']);
    assertSame('0123456789', $r['body']);
    assertSame('"att-' . $a['id'] . '-10-f"', fsHeader('ETag'));
    assertSame('private, max-age=86400', fsHeader('Cache-Control'));
    assertSame('application/octet-stream', fsHeader('Content-Type'));
    assertSame('nosniff', fsHeader('X-Content-Type-Options'));
    assertSame('bytes', fsHeader('Accept-Ranges'));
    assertSame('10', fsHeader('Content-Length'));
    // ASCII-fallback чистит ПО БАЙТАМ: «отчёт» — 5 символов и 10 байт, отсюда 10 '_'.
    assertSame('attachment; filename="__________.txt"; filename*=UTF-8\'\'%D0%BE%D1%82%D1%87%D1%91%D1%82.txt', fsHeader('Content-Disposition'));
    assertSame(gmdate('D, d M Y H:i:s', (int)$a['created_at']) . ' GMT', fsHeader('Last-Modified'));
});

test('раздача: картинка отдаётся inline со своим MIME', function () {
    [$uid, $tid, $pid] = fsSetup();
    $im = imagecreatetruecolor(4, 4);
    ob_start(); imagepng($im); $png = (string)ob_get_clean(); imagedestroy($im);
    $a = fsAttach($uid, $tid, $pid, 'pic.png', $png, true);
    $r = fsRun(static fn () => (new AttachmentController())->file((string)$a['id']));

    assertSame(200, $r['status']);
    assertSame('image/png', fsHeader('Content-Type'));
    assertTrue(str_starts_with((string)fsHeader('Content-Disposition'), 'inline;'), 'картинка inline');
    assertSame($png, $r['body']);
});

test('раздача: миниатюра помечается в ETag, без миниатюры — откат к оригиналу', function () {
    [$uid, $tid, $pid] = fsSetup();
    $a = fsAttach($uid, $tid, $pid, 'pic.png', 'original', true);
    $thumb = hash('sha256', 'thumbbytes');
    Blobs::acquire($thumb, 'thumbbytes');
    Db::run('UPDATE attachments SET thumb = 1, thumb_hash = ? WHERE id = ?', [$thumb, (int)$a['id']]);

    $r = fsRun(static fn () => (new AttachmentController())->thumb((string)$a['id']));
    assertSame('thumbbytes', $r['body']);
    assertSame('"att-' . $a['id'] . '-10-t"', fsHeader('ETag'));

    Db::run('UPDATE attachments SET thumb = 0, thumb_hash = ? WHERE id = ?', ['', (int)$a['id']]);
    $r2 = fsRun(static fn () => (new AttachmentController())->thumb((string)$a['id']));
    assertSame('original', $r2['body'], 'без миниатюры отдаётся оригинал');
    assertSame('"att-' . $a['id'] . '-8-f"', fsHeader('ETag'));
});

// ---------- Вложения: 304 ----------

test('раздача: If-None-Match совпал — 304 без тела и без Content-Type', function () {
    [$uid, $tid, $pid] = fsSetup();
    $a = fsAttach($uid, $tid, $pid, 'f.txt', '0123456789');
    $etag = '"att-' . $a['id'] . '-10-f"';
    $r = fsRun(static fn () => (new AttachmentController())->file((string)$a['id']),
        ['HTTP_IF_NONE_MATCH' => $etag]);

    assertSame(304, $r['status']);
    assertSame('', $r['body']);
    assertSame($etag, fsHeader('ETag'));
    assertSame('private, max-age=86400', fsHeader('Cache-Control'));
    assertSame(null, fsHeader('Content-Type'), '304 не описывает тело');
    assertSame(null, fsHeader('Content-Length'));
});

test('раздача: If-Modified-Since без If-None-Match — 304, более ранний — 200', function () {
    [$uid, $tid, $pid] = fsSetup();
    $a = fsAttach($uid, $tid, $pid, 'f.txt', '0123456789');
    $created = (int)$a['created_at'];

    $r = fsRun(static fn () => (new AttachmentController())->file((string)$a['id']),
        ['HTTP_IF_MODIFIED_SINCE' => gmdate('D, d M Y H:i:s', $created) . ' GMT']);
    assertSame(304, $r['status'], 'ровно дата создания — уже не менялся');

    $r2 = fsRun(static fn () => (new AttachmentController())->file((string)$a['id']),
        ['HTTP_IF_MODIFIED_SINCE' => gmdate('D, d M Y H:i:s', $created - 10) . ' GMT']);
    assertSame(200, $r2['status']);
    assertSame('0123456789', $r2['body']);
});

test('раздача: несовпавший If-None-Match отключает проверку If-Modified-Since', function () {
    [$uid, $tid, $pid] = fsSetup();
    $a = fsAttach($uid, $tid, $pid, 'f.txt', '0123456789');
    $r = fsRun(static fn () => (new AttachmentController())->file((string)$a['id']), [
        'HTTP_IF_NONE_MATCH'     => '"att-999-1-f"',
        'HTTP_IF_MODIFIED_SINCE' => gmdate('D, d M Y H:i:s', (int)$a['created_at'] + 100) . ' GMT',
    ]);
    assertSame(200, $r['status'], 'приоритет у ETag: дата не рассматривается');
    assertSame('0123456789', $r['body']);
});

// ---------- Вложения: Range ----------

test('раздача: одиночный Range — 206, Content-Range и точные байты', function () {
    [$uid, $tid, $pid] = fsSetup();
    $a = fsAttach($uid, $tid, $pid, 'f.txt', '0123456789');
    $r = fsRun(static fn () => (new AttachmentController())->file((string)$a['id']),
        ['HTTP_RANGE' => 'bytes=2-5']);

    assertSame(206, $r['status']);
    assertSame('2345', $r['body']);
    assertSame('bytes 2-5/10', fsHeader('Content-Range'));
    assertSame('4', fsHeader('Content-Length'));
    assertSame('bytes', fsHeader('Accept-Ranges'));
});

test('раздача: суффиксный и открытый Range', function () {
    [$uid, $tid, $pid] = fsSetup();
    $a = fsAttach($uid, $tid, $pid, 'f.txt', '0123456789');

    $r = fsRun(static fn () => (new AttachmentController())->file((string)$a['id']),
        ['HTTP_RANGE' => 'bytes=-4']);
    assertSame(206, $r['status']);
    assertSame('6789', $r['body']);
    assertSame('bytes 6-9/10', fsHeader('Content-Range'));

    $r2 = fsRun(static fn () => (new AttachmentController())->file((string)$a['id']),
        ['HTTP_RANGE' => 'bytes=7-']);
    assertSame(206, $r2['status']);
    assertSame('789', $r2['body']);
    assertSame('bytes 7-9/10', fsHeader('Content-Range'));
});

test('раздача: недосягаемый Range — 416 с Content-Range */длина, тела нет', function () {
    [$uid, $tid, $pid] = fsSetup();
    $a = fsAttach($uid, $tid, $pid, 'f.txt', '0123456789');
    $r = fsRun(static fn () => (new AttachmentController())->file((string)$a['id']),
        ['HTTP_RANGE' => 'bytes=999-']);

    assertSame(416, $r['status']);
    assertSame('', $r['body']);
    assertSame('bytes */10', fsHeader('Content-Range'));
    assertSame(null, fsHeader('Content-Type'));
});

test('раздача: мультидиапазон не поддержан — обычный 200 целиком', function () {
    [$uid, $tid, $pid] = fsSetup();
    $a = fsAttach($uid, $tid, $pid, 'f.txt', '0123456789');
    $r = fsRun(static fn () => (new AttachmentController())->file((string)$a['id']),
        ['HTTP_RANGE' => 'bytes=0-1,4-5']);

    assertSame(200, $r['status']);
    assertSame('0123456789', $r['body']);
    assertSame(null, fsHeader('Content-Range'));
    assertSame('10', fsHeader('Content-Length'));
});

// ---------- Реакции ----------

test('раздача: иконка с текущей версией — immutable, ETag по хэшу байтов', function () {
    fsSetup();
    $r = fsReaction();
    $v = Reaction::version($r);
    $res = fsRun(static fn () => (new ReactionController())->file((string)$r['id']), [], ['v' => $v]);

    assertSame(200, $res['status']);
    assertSame('abc', $res['body']);
    assertSame('"r-' . $r['id'] . '-' . $v . '"', fsHeader('ETag'));
    assertSame('private, max-age=31536000, immutable', fsHeader('Cache-Control'));
    assertSame('image/png', fsHeader('Content-Type'));
    assertSame('inline', fsHeader('Content-Disposition'));
    assertSame('nosniff', fsHeader('X-Content-Type-Options'));
    assertSame('3', fsHeader('Content-Length'));
});

test('раздача: иконка без версии и с устаревшей — короткий кэш, текущие байты', function () {
    fsSetup();
    $r = fsReaction();

    $res = fsRun(static fn () => (new ReactionController())->file((string)$r['id']));
    assertSame(200, $res['status']);
    assertSame('private, max-age=60, must-revalidate', fsHeader('Cache-Control'));
    assertSame('abc', $res['body']);

    $res2 = fsRun(static fn () => (new ReactionController())->file((string)$r['id']), [], ['v' => '0123456789abcdef']);
    assertSame('private, max-age=60, must-revalidate', fsHeader('Cache-Control'));
    assertSame('abc', $res2['body'], 'старый адрес отдаёт текущую картинку');
});

test('раздача: иконка — 304 по If-None-Match, политика кэша сохраняется', function () {
    fsSetup();
    $r = fsReaction();
    $v = Reaction::version($r);
    $etag = '"r-' . $r['id'] . '-' . $v . '"';

    $res = fsRun(static fn () => (new ReactionController())->file((string)$r['id']),
        ['HTTP_IF_NONE_MATCH' => $etag], ['v' => $v]);
    assertSame(304, $res['status']);
    assertSame('', $res['body']);
    assertSame('private, max-age=31536000, immutable', fsHeader('Cache-Control'));

    $res2 = fsRun(static fn () => (new ReactionController())->file((string)$r['id']),
        ['HTTP_IF_NONE_MATCH' => $etag]);
    assertSame(304, $res2['status']);
    assertSame('private, max-age=60, must-revalidate', fsHeader('Cache-Control'));
    assertSame(null, fsHeader('Content-Length'));
});

// ---------- Делегирование веб-серверу (дочерний процесс) ----------

test('раздача: X-Accel — путь серверу, тела и Content-Length нет', function () {
    [$uid, $tid, $pid] = fsSetup();
    $a = fsAttach($uid, $tid, $pid, 'f.txt', '0123456789');
    $r = fsChild([
        'controller' => 'attachment', 'action' => 'file', 'method' => 'GET', 'args' => [(string)$a['id']],
        'session' => ['user_id' => $uid, 'auth_stamp' => 0], 'xaccel' => '/protected-storage',
    ]);
    if ($r === []) return;

    // Ветка делегирования не вызывает http_response_code(): код остаётся
    // дефолтным 200, а в CLI после сброса буферов снятый код — false.
    assertTrue(in_array($r['status'], [200, false], true), 'код не выставлен явно');
    assertSame('', $r['body'], 'байты шлёт сервер');
    $h = $r['headers'];
    assertTrue(in_array('X-Accel-Redirect: /protected-storage/' . Attachment::filePath($a), $h, true), 'внутренний путь блоба');
    assertTrue(in_array('ETag: "att-' . $a['id'] . '-10-f"', $h, true));
    foreach ($h as $line) {
        assertFalse(stripos($line, 'Content-Length:') === 0, 'длину выставит сервер');
        assertFalse(stripos($line, 'Accept-Ranges:') === 0);
    }
});

test('раздача: X-Sendfile — абсолютный путь, тела нет', function () {
    [$uid, $tid, $pid] = fsSetup();
    $a = fsAttach($uid, $tid, $pid, 'f.txt', '0123456789');
    $r = fsChild([
        'controller' => 'attachment', 'action' => 'file', 'method' => 'GET', 'args' => [(string)$a['id']],
        'session' => ['user_id' => $uid, 'auth_stamp' => 0], 'xsendfile' => true,
    ]);
    if ($r === []) return;

    assertSame('', $r['body']);
    assertTrue(in_array('X-Sendfile: ' . STORAGE_PATH . '/' . Attachment::filePath($a), $r['headers'], true));
});

test('раздача: иконка через X-Accel — заголовки есть, тела и длины нет', function () {
    [$uid] = fsSetup();
    $rx = fsReaction();
    $v = Reaction::version($rx);
    $r = fsChild([
        'controller' => 'reaction', 'action' => 'file', 'method' => 'GET', 'args' => [(string)$rx['id']],
        'get' => ['v' => $v], 'xaccel' => '/protected-storage',
    ]);
    if ($r === []) return;

    assertSame('', $r['body']);
    assertTrue(in_array('X-Accel-Redirect: /protected-storage/' . Reaction::rel($rx['id'], $rx['ext'], $rx['hash']), $r['headers'], true));
    assertTrue(in_array('Cache-Control: private, max-age=31536000, immutable', $r['headers'], true));
    foreach ($r['headers'] as $line) assertFalse(stripos($line, 'Content-Length:') === 0);
});

// ---------- Контуры доступа (дочерний процесс: abort завершает запрос) ----------

test('раздача: без права attachment.view — 403', function () {
    [$uid, $tid, $pid] = fsSetup();
    $a = fsAttach($uid, $tid, $pid, 'f.txt', '0123456789');
    $r = fsChild(['controller' => 'attachment', 'action' => 'file', 'method' => 'GET', 'args' => [(string)$a['id']]]);
    if ($r === []) return;
    assertSame(403, $r['status'], 'гость вложения не видит');
});

test('раздача: чужой черновик закрыт, свой — открыт', function () {
    [$uid, $tid, $pid] = fsSetup();
    $draft = fsAttach($uid, 0, 0, 'd.txt', 'draft');
    $other = User::create('other', 'o@example.com', 'secret123');
    User::setRole((int)$other['id'], 'viewer');

    $foreign = fsChild(['controller' => 'attachment', 'action' => 'file', 'method' => 'GET',
        'args' => [(string)$draft['id']], 'session' => ['user_id' => (int)$other['id'], 'auth_stamp' => 0]]);
    if ($foreign === []) return;
    assertSame(404, $foreign['status']);

    $own = fsChild(['controller' => 'attachment', 'action' => 'file', 'method' => 'GET',
        'args' => [(string)$draft['id']], 'session' => ['user_id' => $uid, 'auth_stamp' => 0]]);
    assertSame(200, $own['status']);
    assertSame('draft', $own['body']);
});

test('раздача: сообщение удалено — вложение закрыто 404', function () {
    [$uid, $tid, $pid] = fsSetup();
    $a = fsAttach($uid, $tid, $pid, 'f.txt', '0123456789');
    Post::delete($tid, $pid);
    resetLocalSnapshots();

    $r = fsChild(['controller' => 'attachment', 'action' => 'file', 'method' => 'GET',
        'args' => [(string)$a['id']], 'session' => ['user_id' => $uid, 'auth_stamp' => 0]]);
    if ($r === []) return;
    assertSame(404, $r['status']);
});

test('раздача: выключенные реакции — 404 всем, кроме администратора раздела', function () {
    [$uid] = fsSetup();
    $rx = fsReaction();
    Settings::saveReactions(['enabled' => false]);
    Role::create('contentadmin', 'Админ контента', 2, ['admin.content' => true]);
    $admin = User::create('boss', 'b@example.com', 'secret123');
    User::setRole((int)$admin['id'], 'contentadmin');

    $closed = fsChild(['controller' => 'reaction', 'action' => 'file', 'method' => 'GET',
        'args' => [(string)$rx['id']], 'session' => ['user_id' => $uid, 'auth_stamp' => 0]]);
    if ($closed === []) return;
    assertSame(404, $closed['status']);

    $seen = fsChild(['controller' => 'reaction', 'action' => 'file', 'method' => 'GET',
        'args' => [(string)$rx['id']], 'session' => ['user_id' => (int)$admin['id'], 'auth_stamp' => 0]]);
    // Успешная раздача иконки не выставляет код явно (см. fsChild): важен не
    // код, а то, что это не 404 и байты отданы.
    assertFalse($seen['status'] === 404, 'админу иконки видны — чтобы решить, что включать');
    assertSame('abc', $seen['body']);
});

test('раздача: файл реакции пропал — 404', function () {
    [$uid] = fsSetup();
    $rx = fsReaction();
    Files::deleteFile(Reaction::rel($rx['id'], $rx['ext'], $rx['hash']));

    $r = fsChild(['controller' => 'reaction', 'action' => 'file', 'method' => 'GET',
        'args' => [(string)$rx['id']], 'session' => ['user_id' => $uid, 'auth_stamp' => 0]]);
    if ($r === []) return;
    assertSame(404, $r['status']);
});