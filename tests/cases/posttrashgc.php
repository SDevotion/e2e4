<?php
declare(strict_types=1);

use App\Core\Db;
use App\Core\Files;
use App\Models\Attachment;
use App\Models\ModerationLog;
use App\Models\Post;
use App\Models\Topic;
use App\Models\User;

/**
 * Характеризационные тесты корзинной механики сообщений (этап E.2).
 * Закрепляют ТЕКУЩЕЕ поведение ПЕРЕД выносом корзины в PostTrash:
 * курсор и бюджет инкрементальной уборки, реконсиляция записей без живой
 * темы, собственная ветка restore для просроченной записи, поля снапшота
 * (att_count, превью 200 символов, актор) и сохранение отметки правки.
 *
 * Переиспользует ptSetup()/ptRow() из posttrash.php и attMake() из
 * attachments.php (грузятся раньше по алфавиту). Продакшн-код на момент
 * добавления этих тестов не меняется.
 */

test('корзина gc: нулевой бюджет сохраняет курсор, полный проход убирает и снимает курсор', function () {
    [$uid, $tid] = ptSetup();
    $a = Post::create($tid, $uid, 'a');
    $b = Post::create($tid, $uid, 'b');
    Post::delete($tid, (int)$a['id']);
    Post::delete($tid, (int)$b['id']);

    assertSame(0, Post::gcTrash(), 'свежие записи не убираются');
    assertTrue(Db::metaGet('gc_trash_posts_cursor') === null, 'завершённый проход курсор не оставляет');

    Db::run('UPDATE trash_posts SET deleted_at = ?', [time() - 8 * 86400]);
    assertSame(0, Post::gcTrash(0.0), 'нулевой бюджет не успевает ничего');
    assertSame('0:0', Db::metaGet('gc_trash_posts_cursor'), 'прерванный проход сохраняет курсор');
    assertSame(2, (int)Db::scalar('SELECT COUNT(*) FROM trash_posts'), 'записи ещё на месте');

    assertSame(2, Post::gcTrash(), 'полный проход убирает обе просроченные записи');
    assertTrue(Db::metaGet('gc_trash_posts_cursor') === null, 'курсор снят по завершении');
    assertSame(0, (int)Db::scalar('SELECT COUNT(*) FROM trash_posts'));
});

test('корзина gc: реконсиляция убирает свежую запись без живой темы', function () {
    [$uid, $tid] = ptSetup();
    $p = Post::create($tid, $uid, 'x');
    Post::delete($tid, (int)$p['id']);
    Topic::delete($tid);

    $t = ptRow($tid, (int)$p['id']);
    assertTrue($t !== null && time() - (int)$t['deleted_at'] < 60, 'запись свежая — TTL тут ни при чём');
    assertSame(1, Post::gcTrash(), 'запись без живой темы убрана реконсиляцией');
    assertTrue(ptRow($tid, (int)$p['id']) === null);
});

test('корзина gc: курсор продолжает проход с места остановки', function () {
    [$uid, $tid1] = ptSetup();
    $tid2 = (int)Topic::create(1, $uid, 'Вторая')['id'];
    $p1 = Post::create($tid1, $uid, 'первая');
    $p2 = Post::create($tid2, $uid, 'вторая');
    Post::delete($tid1, (int)$p1['id']);
    Post::delete($tid2, (int)$p2['id']);
    Topic::delete($tid1);
    Topic::delete($tid2);

    // Курсор остановился ПОСЛЕ первой записи: этот проход видит только вторую.
    Db::metaSet('gc_trash_posts_cursor', $tid1 . ':' . (int)$p1['id']);
    assertSame(1, Post::gcTrash());
    assertTrue(ptRow($tid1, (int)$p1['id']) !== null, 'запись до курсора пропущена этим проходом');
    assertTrue(ptRow($tid2, (int)$p2['id']) === null, 'запись после курсора убрана');
    assertTrue(Db::metaGet('gc_trash_posts_cursor') === null, 'проход дошёл до конца — курсор снят');

    assertSame(1, Post::gcTrash(), 'следующий проход с начала добирает остаток');
    assertTrue(ptRow($tid1, (int)$p1['id']) === null);
});

test('корзина: restore просроченной записи сам снимает строку и вложения', function () {
    [$uid, $tid] = ptSetup();
    $p = Post::create($tid, $uid, 'тело');
    $pid = (int)$p['id'];
    $a = attMake($uid, 'pic.png');
    Attachment::bind([$a['id']], $uid, $tid, $pid);
    $rel = Attachment::filePath(Attachment::find((int)$a['id']));
    Post::delete($tid, $pid);
    Db::run('UPDATE trash_posts SET deleted_at = ? WHERE topic_id = ? AND post_id = ?',
        [time() - 8 * 86400, $tid, $pid]);

    // Листинг/gc НЕ вызывались: просрочку обнаруживает сам restore.
    assertTrue(Post::restore($tid, $pid) === null);
    assertTrue(ptRow($tid, $pid) === null, 'строка корзины снята самим restore');
    assertTrue(Attachment::find((int)$a['id']) === null, 'помеченные вложения удалены жёстко');
    assertTrue(Files::get($rel) === null, 'блоб отпущен');
});

test('корзина: снапшот хранит att_count, превью 200 символов и актора', function () {
    [$uid, $tid] = ptSetup();
    $p = Post::create($tid, $uid, str_repeat('я', 300));
    $pid = (int)$p['id'];
    $a = attMake($uid, 'one.txt');
    $b = attMake($uid, 'two.txt');
    Attachment::bind([$a['id'], $b['id']], $uid, $tid, $pid);
    Post::delete($tid, $pid);

    $t = ptRow($tid, $pid);
    assertSame(2, (int)$t['att_count'], 'число вложений на момент удаления');
    assertSame(str_repeat('я', 200), (string)$t['excerpt'], 'превью обрезано до 200 символов');
    assertSame(ModerationLog::SYSTEM_ID, (int)$t['actor_id'], 'актор из ModerationLog::actor');
    assertSame(ModerationLog::SYSTEM_NAME, (string)$t['actor_name']);
});

test('корзина: правка переживает удаление — updated_* возвращаются, post_seq не откатывается', function () {
    [$uid, $tid] = ptSetup();
    $editor = User::create('editor', 'editor@example.com', 'secret123');
    $p = Post::create($tid, $uid, 'версия 1');
    $pid = (int)$p['id'];
    Post::updateBody($tid, $pid, (int)$editor['id'], 'версия 2');
    Post::delete($tid, $pid);

    $row = Post::restore($tid, $pid);
    assertTrue($row !== null);
    assertTrue((int)$row['updated_at'] > 0, 'отметка правки в возвращённом снапшоте');
    assertSame((int)$editor['id'], (int)$row['updated_by']);

    $found = Post::find($tid, $pid);
    assertSame('версия 2', $found['body']);
    assertTrue((int)$found['updated_at'] > 0 && (int)$found['updated_by'] === (int)$editor['id'],
        'отметка правки восстановлена в живой строке');

    $next = Post::create($tid, $uid, 'следующее');
    assertSame($pid + 1, (int)$next['id'], 'счётчик id не откатился восстановлением');
});