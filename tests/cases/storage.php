<?php
declare(strict_types=1);

use App\Core\Db;
use App\Core\Files;
use App\Core\HttpCache;
use App\Core\Lock;
use App\Core\StorageGC;
use App\Models\Post;
use App\Models\Topic;

/**
 * Инвариант «чистого хранилища». В storage допустимы ровно шесть категорий:
 *  1) файл БД и его WAL-сайдкары;
 *  2) блобы вложений (attachments/files/); каталог trash/ — только legacy-хвост
 *     старых установок (новая корзина вложений живёт в БД и бинарников не создаёт);
 *  3) замки фиксированного набора (locks/) и остаточные сайдкары мьютексов
 *     сущностей (topics|scheduled/{id}.json.lock);
 *  4) транзиентные *.tmp;
 *  5) .htaccess защиты каталога;
 *  6) картинки реакций (reactions/{id}-{hash16}.{ext}) — массовые leaf, замки из пула,
 *     сайдкаров .lock рядом с ними нет.
 * Всё прочее — дефект: либо сирота (убирает GC), либо незамеченный источник
 * истины. Тест ловит и возврат файлового курсора, и «файл на каждую страницу».
 *
 * Замки в тесте берутся ПОСЛЕДОВАТЕЛЬНО: удерживать воркер и под ним брать
 * http-замок — искусственная инверсия рангов, которую создавал бы сам тест.
 */

/** Классификатор: допустима ли такая относительная позиция в storage. */
function storageAllowed(string $rel): bool
{
    if ($rel === '.htaccess' || $rel === 'database.sqlite') return true;
    if (str_starts_with($rel, 'database.sqlite-')) return true;
    if (str_ends_with($rel, '.tmp')) return true;
    if (str_starts_with($rel, 'attachments/files/')) return true;
    if (preg_match('#^reactions/\d+(-[0-9a-f]{16})?\.(png|jpg|jpeg|webp|gif)$#', $rel) === 1) return true;
    if (str_starts_with($rel, 'trash/')) return true;
    if (preg_match('#^locks/[a-z0-9_]+\.lock$#', $rel) === 1) return true;
    if (preg_match('#^(topics|scheduled)/\d+\.json\.lock$#', $rel) === 1) return true;
    return false;
}

test('storage: после типовых операций в каталоге только разрешённые категории', function () {
    Files::put('attachments/files/aa/probe.bin', 'blob');
    Files::put('reactions/1.png', 'reaction-icon');
    Files::put('trash/post_1_2/attachments/1.txt', 'trash-copy');
    Files::withLock('topics/1.json', static fn (): int => 1);
    Files::withLock('scheduled/1.json', static fn (): int => 1);

    $job = Lock::guard(Lock::jobFile('worker'), 0.0);
    assertTrue(is_callable($job));
    $job();

    $http = Lock::guard(STORAGE_PATH . '/locks/http_' . substr(sha1('/topic/1|p=1'), 0, 2) . '.lock', 0.0);
    assertTrue(is_callable($http));
    $http();

    Files::gcTmp(true);
    StorageGC::run(true);

    $root = realpath(STORAGE_PATH);
    assertTrue($root !== false);
    $bad = [];
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($it as $f) {
        if (!$f->isFile()) continue;
        $rel = substr($f->getPathname(), strlen($root) + 1);
        if (!storageAllowed($rel)) $bad[] = $rel;
    }
    sort($bad);
    assertSame([], $bad, 'недопустимые файлы в storage: ' . implode(', ', $bad));
    assertSame([], glob(STORAGE_PATH . '/reactions/*.lock') ?: [], 'замки реакций из пула — сайдкаров нет');
    assertTrue(is_file(STORAGE_PATH . '/reactions/1.png'), 'картинка реакции на месте (StorageGC её не трогает)');
    assertSame([], Lock::violations(), 'последовательные захваты не нарушают порядок');
});

test('storage: курсоры уборки живут в meta, каталога cron нет', function () {
    Files::put('attachments/files/aa/probe.bin', 'x');
    Files::put('attachments/files/stale.tmp', 'garbage');
    touch(STORAGE_PATH . '/attachments/files/stale.tmp', time() - 2 * 86400);

    for ($i = 0; $i < 10 && is_file(STORAGE_PATH . '/attachments/files/stale.tmp'); $i++) {
        Files::gcTmp(true);
    }
    assertFalse(is_file(STORAGE_PATH . '/attachments/files/stale.tmp'), 'протухший .tmp убран');
    assertFalse(is_dir(STORAGE_PATH . '/cron'), 'файловых курсоров уборки больше нет');

    // Нулевой бюджет: обойти ничего не успеваем — курсор сохраняется строкой.
    assertFalse(Files::walkIncremental('probe_cursor', static function (string $p): void {}, 0.0));
    assertTrue(Db::metaGet('probe_cursor') !== null, 'незавершённый курсор — строка meta');
    assertFalse(is_file(STORAGE_PATH . '/probe_cursor'), 'и не файл');

    // Достаточный бюджет: обход завершается, курсор снимается.
    for ($i = 0; $i < 50 && Db::metaGet('probe_cursor') !== null; $i++) {
        Files::walkIncremental('probe_cursor', static function (string $p): void {}, 1.0);
    }
    assertSame(null, Db::metaGet('probe_cursor'), 'по завершении курсор снят');
    assertFalse(is_dir(STORAGE_PATH . '/cron'));
});

test('storage: замки рендера — фиксированный пул, а не файл на страницу', function () {
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_COOKIE = [];

    foreach (['/topic/1', '/topic/2', '/topic/3', '/section/1', '/'] as $uri) {
        $_SERVER['REQUEST_URI'] = $uri;
        $release = HttpCache::guard();
        assertTrue(is_callable($release), 'guard для ' . $uri);
        $release();
    }

    $files = glob(STORAGE_PATH . '/locks/http_*.lock') ?: [];
    assertTrue(count($files) > 0, 'пул создан');
    assertTrue(count($files) <= 256, 'слотов не больше 256');
    foreach ($files as $f) {
        assertTrue(preg_match('#/http_[0-9a-f]{2}\.lock$#', $f) === 1, 'имя слота пула: ' . basename($f));
    }
});

test('storage: чистые БД-операции не плодят сайдкары замков', function () {
    seedForum();
    $topic = Topic::create(1, 10, 'Без замка');
    $post  = Post::create((int)$topic['id'], 10, 'тело');
    Topic::onNewPost((int)$topic['id'], 10, (int)$post['id']);
    Topic::toggleFlag((int)$topic['id'], 'is_pinned');
    Topic::rename((int)$topic['id'], 'Переименована');
    Topic::moveTo((int)$topic['id'], 2);
    Post::updateBody((int)$topic['id'], (int)$post['id'], 10, 'правлено');
    Topic::refreshAfterDelete((int)$topic['id']);

    assertSame([], glob(STORAGE_PATH . '/topics/*.lock') ?: [], 'сайдкар темы не создаётся');
    assertSame([], Lock::violations(), 'и порядок захвата не нарушается');

    // Удаление теперь чистая БД-операция (корзина вложений в БД): мьютекс не берётся.
    Post::delete((int)$topic['id'], (int)$post['id']);
    assertSame([], glob(STORAGE_PATH . '/topics/*.lock') ?: [], 'удаление не создаёт сайдкар темы');
});

test('storage: классификатор реакций узкий — только картинки, без сайдкаров и мусора', function () {
    assertTrue(storageAllowed('reactions/1.png'));
    assertTrue(storageAllowed('reactions/42.webp'));
    assertTrue(storageAllowed('reactions/42-0123456789abcdef.webp'), 'версионное имя картинки');
    assertFalse(storageAllowed('reactions/42-zz.webp'), 'версия — только hex');
    assertFalse(storageAllowed('reactions/1.png.lock'), 'сайдкар замка рядом с картинкой — дефект (замки из пула)');
    assertFalse(storageAllowed('reactions/evil.txt'), 'посторонний файл в reactions/ — дефект');
    assertFalse(storageAllowed('reactions/sub/1.png'), 'вложенный каталог — дефект');

    Files::put('reactions/7.jpg', 'icon');
    assertTrue(Files::isPooledLock(STORAGE_PATH . '/reactions/7.jpg'), 'замок реакции — из пула');
    assertSame([], glob(STORAGE_PATH . '/reactions/*.lock') ?: [], 'put не создаёт сайдкар');
    assertTrue(is_file(STORAGE_PATH . '/reactions/7.jpg'), 'картинка записана');
    assertSame([], Lock::violations(), 'порядок захвата не нарушен');
});