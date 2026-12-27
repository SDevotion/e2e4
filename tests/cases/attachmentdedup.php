<?php
declare(strict_types=1);

use App\Core\Blobs;
use App\Core\Cron;
use App\Core\Db;
use App\Core\Files;
use App\Models\Attachment;
use App\Models\Post;
use App\Models\Settings;
use App\Models\Topic;

/**
 * Контент-адресуемое хранилище вложений: один файл на содержимое, независимые
 * ссылки, корзина/восстановление, пробник по хэшу, уборка и сверка с диском.
 */

/** Загрузка без $_FILES: приватный ingest() принимает путь к временному файлу. */
function dedupUpload(int $userId, string $name, string $data): array
{
    $tmp = STORAGE_PATH . '/dedup_' . bin2hex(random_bytes(6)) . '.upload';
    file_put_contents($tmp, $data);
    $m = new ReflectionMethod(Attachment::class, 'ingest');
    $m->setAccessible(true);
    $res = $m->invoke(null, $tmp, $name, $userId);
    @unlink($tmp);
    return $res;
}

function dedupTopic(int $authorId): array
{
    seedForum();
    $topic = Topic::create(1, $authorId, 'Тема');
    Post::create((int)$topic['id'], $authorId, 'первое');
    Topic::onNewPost((int)$topic['id'], $authorId, 1);
    $reply = Post::create((int)$topic['id'], $authorId, 'ответ');
    Topic::onNewPost((int)$topic['id'], $authorId, (int)$reply['id']);
    return [$topic, $reply];
}

function dedupSecondPost(int $topicId, int $authorId): int
{
    $post = Post::create($topicId, $authorId, 'второй ответ');
    Topic::onNewPost($topicId, $authorId, (int)$post['id']);
    return (int)$post['id'];
}

test('дедуп: повторная загрузка ссылается на существующий файл, второй копии нет', function () {
    $a = dedupUpload(10, 'one.txt', 'hello world');
    $b = dedupUpload(10, 'two.txt', 'hello world');
    assertTrue(!empty($a['ok']) && !empty($b['ok']));

    $ra = Attachment::find((int)$a['attachment']['id']);
    $rb = Attachment::find((int)$b['attachment']['id']);
    assertSame(hash('sha256', 'hello world'), $ra['hash']);
    assertSame($ra['hash'], $rb['hash']);
    assertTrue($ra['id'] !== $rb['id'], 'ссылки независимы');
    assertSame('two.txt', $rb['name'], 'имя файла своё');
    assertSame(1, (int)Db::scalar('SELECT COUNT(*) FROM attachment_blobs'));

    $path = Attachment::filePath($rb);
    assertSame(Blobs::rel($ra['hash']), $path);
    assertTrue(Files::get($path) === 'hello world');

    $stats = Attachment::dedupStats();
    assertSame(1, $stats['hits']);
    assertSame(1, $stats['misses']);
    assertSame(strlen('hello world'), $stats['reused_bytes']);

    $c = dedupUpload(10, 'three.txt', 'другое содержимое');
    assertTrue(Attachment::find((int)$c['attachment']['id'])['hash'] !== $ra['hash']);
    assertSame(2, (int)Db::scalar('SELECT COUNT(*) FROM attachment_blobs'));
});

test('дедуп: удаление одной ссылки не удаляет общий файл, последней — удаляет', function () {
    $a = dedupUpload(10, 'a.txt', 'shared payload');
    $b = dedupUpload(20, 'b.txt', 'shared payload');
    $ia = (int)$a['attachment']['id'];
    $ib = (int)$b['attachment']['id'];
    $path = Attachment::filePath(Attachment::find($ia));

    Attachment::remove($ia);
    assertTrue(Files::get($path) !== null, 'файл жив, пока есть ссылка');
    assertTrue(Attachment::find($ib) !== null);

    Attachment::remove($ib);
    assertTrue(Files::get($path) === null, 'последняя ссылка ушла — файл удалён');
    assertSame(0, (int)Db::scalar('SELECT COUNT(*) FROM attachment_blobs'));
});

test('дедуп: лимиты черновиков соблюдаются и при переиспользовании', function () {
    $s = Settings::attachments();
    $s['max_files'] = 1;
    Settings::saveAttachments($s);

    $a = dedupUpload(10, 'a.txt', 'limit');
    $b = dedupUpload(10, 'b.txt', 'limit');
    assertTrue(!empty($a['ok']));
    assertFalse(!empty($b['ok']), 'второй файл не принимается даже без записи на диск');
});

test('дедуп: корзина общего файла не ломает живую ссылку, восстановление возвращает', function () {
    [$topic, $reply] = dedupTopic(10);
    $tid = (int)$topic['id'];
    $second = dedupSecondPost($tid, 10);

    $a = dedupUpload(10, 'a.txt', 'shared');
    $b = dedupUpload(10, 'b.txt', 'shared');
    $ia = (int)$a['attachment']['id'];
    $ib = (int)$b['attachment']['id'];
    Attachment::bind([$ia], 10, $tid, (int)$reply['id']);
    Attachment::bind([$ib], 10, $tid, $second);
    $path = Attachment::filePath(Attachment::find($ia));

    Post::delete($tid, (int)$reply['id']);
    resetLocalSnapshots();

    assertTrue(Files::get($path) !== null, 'живая ссылка второго сообщения цела');
    assertSame([], Attachment::forPost($tid, (int)$reply['id']), 'вложения удалённого сообщения не в живых');
    assertTrue((int)Attachment::find($ia)['deleted_at'] > 0, 'строка помечена, а не удалена');
    assertFalse(is_dir(STORAGE_PATH . '/trash/post_' . $tid . '_' . (int)$reply['id']), 'каталога корзины нет');

    Post::restore($tid, (int)$reply['id']);
    resetLocalSnapshots();
    assertTrue(Attachment::find($ia) !== null);
    assertSame(0, (int)Attachment::find($ia)['deleted_at']);
    assertSame($path, Attachment::filePath(Attachment::find($ia)));
    assertSame(1, (int)Db::scalar('SELECT COUNT(*) FROM attachment_blobs'), 'дубликат блоба не создан');
});

test('дедуп: последней ссылки файл остаётся до уборки, восстановление возвращает тот же блоб', function () {
    [$topic, $reply] = dedupTopic(10);
    $tid = (int)$topic['id'];
    $a = dedupUpload(10, 'a.txt', 'payload');
    $ia = (int)$a['attachment']['id'];
    Attachment::bind([$ia], 10, $tid, (int)$reply['id']);
    $path = Attachment::filePath(Attachment::find($ia));

    Post::delete($tid, (int)$reply['id']);
    resetLocalSnapshots();
    assertTrue(Files::get($path) !== null, 'блоб жив: корзинная ссылка держит его');
    assertSame(1, (int)Db::scalar('SELECT COUNT(*) FROM attachment_blobs'));

    $c = dedupUpload(10, 'c.txt', 'payload');
    assertTrue(Files::get($path) !== null, 'повторная загрузка ссылается на тот же блоб');
    assertSame(1, (int)Db::scalar('SELECT COUNT(*) FROM attachment_blobs'), 'второй копии нет');

    Post::restore($tid, (int)$reply['id']);
    resetLocalSnapshots();
    $restored = Attachment::find($ia);
    assertTrue($restored !== null);
    assertSame($path, Attachment::filePath($restored), 'ссылка на уже живущий блоб');
    assertSame($path, Attachment::filePath(Attachment::find((int)$c['attachment']['id'])));
    assertSame(1, (int)Db::scalar('SELECT COUNT(*) FROM attachment_blobs'), 'второй копии нет');
});

test('дедуп: изображения и миниатюры дедуплицируются', function () {
    if (!function_exists('imagecreatetruecolor')) {
        assertTrue(true, 'GD недоступен — проверка изображений пропущена');
        return;
    }
    $im = imagecreatetruecolor(8, 8);
    imagefill($im, 0, 0, imagecolorallocate($im, 10, 20, 30));
    ob_start();
    imagepng($im);
    $png = (string)ob_get_clean();
    imagedestroy($im);

    $a = dedupUpload(10, 'a.png', $png);
    $b = dedupUpload(10, 'b.png', $png);
    assertTrue(!empty($a['ok']) && !empty($b['ok']));
    $ra = Attachment::find((int)$a['attachment']['id']);
    $rb = Attachment::find((int)$b['attachment']['id']);

    assertSame($ra['hash'], $rb['hash']);
    assertTrue(!empty($ra['thumb']), 'миниатюра построена');
    assertTrue($ra['thumb_hash'] !== '');
    assertSame($ra['thumb_hash'], $rb['thumb_hash']);
    assertSame(2, (int)Db::scalar('SELECT COUNT(*) FROM attachment_blobs'), 'файл + миниатюра, не четыре');

    Attachment::remove((int)$ra['id']);
    assertTrue(Files::get(Attachment::filePath($rb)) !== null);
    assertTrue(Files::get(Attachment::filePath($rb, true)) !== null);
});

test('пробник: своё содержимое находится без передачи байтов', function () {
    $data = 'preflight payload';
    $a = dedupUpload(10, 'a.txt', $data);

    $res = Attachment::probe(hash('sha256', $data), 'copy.txt', strlen($data), 10);
    assertTrue(!empty($res['ok']) && !empty($res['reused']));
    $id = (int)$res['attachment']['id'];
    assertTrue($id !== (int)$a['attachment']['id'], 'ссылка своя, id новый');
    assertSame('copy.txt', $res['attachment']['name']);
    assertSame(1, (int)Db::scalar('SELECT COUNT(*) FROM attachment_blobs'), 'файл не дублирован');
    assertSame(1, Attachment::dedupStats()['probe_hits']);
    assertSame(strlen($data), Attachment::dedupStats()['saved_upload_bytes']);
});

test('пробник: чужой неопубликованный черновик не выдаётся, опубликованный — выдаётся', function () {
    $data = 'private draft';
    $hash = hash('sha256', $data);
    $a = dedupUpload(10, 'a.txt', $data);

    $foreign = Attachment::probe($hash, 'x.txt', strlen($data), 20);
    assertFalse(!empty($foreign['ok']), 'чужой черновик по хэшу не отдаём');
    assertTrue(!empty($foreign['miss']));

    [$topic, $reply] = dedupTopic(10);
    Attachment::bind([(int)$a['attachment']['id']], 10, (int)$topic['id'], (int)$reply['id']);
    resetLocalSnapshots();

    $published = Attachment::probe($hash, 'y.txt', strlen($data), 20);
    assertTrue(!empty($published['ok']), 'опубликованное содержимое доступно');
    assertSame(20, (int)Attachment::find((int)$published['attachment']['id'])['user_id']);
});

test('пробник: промах, битый хэш, запрещённый формат и лимиты', function () {
    $miss = Attachment::probe(hash('sha256', 'нет такого'), 'x.txt', 9, 10);
    assertFalse(!empty($miss['ok']));
    assertTrue(!empty($miss['miss']));

    $bad = Attachment::probe('zzz', 'x.txt', 9, 10);
    assertTrue(!empty($bad['miss']), 'битый хэш — промах, не ошибка');

    $data = 'limit probe';
    dedupUpload(10, 'a.txt', $data);
    $ext = Attachment::probe(hash('sha256', $data), 'x.php', strlen($data), 10);
    assertFalse(!empty($ext['ok']));
    assertTrue(!empty($ext['error']), 'запрещённое расширение — ошибка, а не промах');

    $s = Settings::attachments();
    $s['max_files'] = 1;
    Settings::saveAttachments($s);
    $limited = Attachment::probe(hash('sha256', $data), 'b.txt', strlen($data), 10);
    assertFalse(!empty($limited['ok']));
    assertTrue(!empty($limited['error']));
});

test('пробник: тумблер выключает сетевую оптимизацию, хранилище остаётся общим', function () {
    $s = Settings::attachments();
    assertTrue(array_key_exists('dedup_probe', $s) && $s['dedup_probe'], 'по умолчанию включён');
    $s['dedup_probe'] = false;
    Settings::saveAttachments($s);
    resetLocalSnapshots();

    assertFalse(Attachment::probeEnabled());
    assertFalse(Attachment::jsLimits()['dedup_probe']);

    $data = 'серверный дедуп работает';
    dedupUpload(10, 'a.txt', $data);
    $probe = Attachment::probe(hash('sha256', $data), 'p.txt', strlen($data), 10);
    assertTrue(!empty($probe['miss']), 'пробник отвечает промахом — клиент шлёт байты');

    $b = dedupUpload(10, 'b.txt', $data);
    assertTrue(!empty($b['ok']));
    assertSame(1, (int)Db::scalar('SELECT COUNT(*) FROM attachment_blobs'), 'файл по-прежнему один');
});

test('дедуп: уборка убирает осиротевшие блобы и файлы, живые не трогает', function () {
    $live = dedupUpload(10, 'live.txt', 'live body');
    $livePath = Attachment::filePath(Attachment::find((int)$live['attachment']['id']));

    // Запись реестра без ссылок + файл: типичный след сбоя между записью и вставкой.
    $hash = hash('sha256', 'orphan body');
    Files::put(Blobs::rel($hash), 'orphan body');
    Db::run('INSERT INTO attachment_blobs(hash, size, created_at) VALUES(?, ?, ?)', [$hash, 11, time() - 7200]);

    // Файл без записи реестра.
    $lost = hash('sha256', 'lost body');
    Files::put(Blobs::rel($lost), 'lost body');
    touch(STORAGE_PATH . '/' . Blobs::rel($lost), time() - 7200);
    clearstatcache();

    Blobs::sweep(2.0);

    assertTrue(Files::get(Blobs::rel($hash)) === null, 'сирота реестра удалён');
    assertTrue(Files::get(Blobs::rel($lost)) === null, 'файл без записи удалён');
    assertTrue(Files::get($livePath) !== null, 'живой блоб цел');
    assertSame(1, (int)Db::scalar('SELECT COUNT(*) FROM attachment_blobs'));
});

test('дедуп: сверка реестра с диском находит пропавший файл', function () {
    $a = dedupUpload(10, 'a.txt', 'audit body');
    $path = Attachment::filePath(Attachment::find((int)$a['attachment']['id']));
    $ok = Attachment::dedupAudit(200);
    assertSame(0, $ok['missing']);
    assertTrue($ok['done']);

    @unlink(STORAGE_PATH . '/' . $path);
    clearstatcache();
    $bad = Attachment::dedupAudit(200);
    assertSame(1, $bad['missing'], 'расхождение реестра с диском видно');
    assertSame(1, Attachment::dedupStats()['audit']['missing']);
});

test('дедуп: блобы покрыты пулом замков и категорией бэкапа attachments', function () {
    $rel = Blobs::rel(hash('sha256', 'x'));
    assertTrue(Files::isPooledLock(Files::path($rel)), 'замок из пула, а не сайдкар');

    $m = new ReflectionMethod(\App\Core\Backup::class, 'categoryOf');
    $m->setAccessible(true);
    assertSame('attachments', $m->invoke(null, $rel), 'блоб попадает в бэкап вложений');

    $limits = Attachment::jsLimits();
    assertTrue($limits['probe_hash_max_bytes'] > 0);
});

test('дедуп: группа планировщика dedup зарегистрирована и отрабатывает', function () {
    assertTrue(array_key_exists('dedup', Cron::JOBS), 'группа есть в реестре задач');

    $before = Cron::status();
    assertTrue(isset($before['dedup']));
    assertSame('Дедупликация вложений и реакции', $before['dedup']['label'], 'группа чистит и блобы, и файлы реакций');
    assertFalse($before['dedup']['busy']);

    $run = Cron::forceRun('dedup');
    assertTrue(!empty($run['ok']), 'ручной запуск группы успешен');
    assertTrue(array_key_exists('purged', $run['result']));

    $after = Cron::status();
    assertTrue($after['dedup']['runs'] >= 1);
    assertFalse($after['dedup']['busy'], 'замок группы снят');
    assertSame('', $after['dedup']['last_error']);
});