<?php
declare(strict_types=1);

use App\Core\Db;
use App\Core\Files;
use App\Core\Legacy;
use App\Core\Installer;
use App\Core\ViewCounter;
use App\Models\Post;
use App\Models\Topic;

/**
 * Этап 3C-1: темы живут в таблице topics; файлы topics/{id}.json,
 * topics/section_{id}.jsonl и topics/meta.json больше не создаются.
 */

test('темы: запись в таблице, файлов темы и индекса раздела нет', function () {
    seedForum();
    $t  = Topic::create(1, 10, 'Тема в БД');
    $id = (int)$t['id'];

    assertSame(1, (int)Db::scalar('SELECT COUNT(*) FROM topics WHERE id = ?', [$id]));
    assertSame('Тема в БД', (string)Db::scalar('SELECT title FROM topics WHERE id = ?', [$id]));
    assertFalse(is_file(STORAGE_PATH . '/topics/' . $id . '.json'), 'файл темы не создаётся');
    assertFalse(is_file(STORAGE_PATH . '/topics/section_1.jsonl'), 'журнал индекса раздела не создаётся');
    assertFalse(is_file(STORAGE_PATH . '/topics/meta.json'), 'файл next_id не создаётся');
    assertSame([], glob(STORAGE_PATH . '/topics/*.json') ?: [], 'json-данных в каталоге тем нет');
    assertSame([], glob(STORAGE_PATH . '/topics/*.jsonl') ?: [], 'журналов в каталоге тем нет');
});

test('темы: id выдаёт AUTOINCREMENT и не переиспользуется после удаления', function () {
    seedForum();
    $a = Topic::create(1, 10, 'A');
    $b = Topic::create(1, 10, 'B');
    Topic::delete((int)$b['id']);
    $c = Topic::create(1, 10, 'C');

    assertTrue((int)$c['id'] > (int)$b['id'], 'id удалённой темы не переиспользуется');
    assertTrue((int)$b['id'] > (int)$a['id']);
    assertSame(null, Topic::find((int)$b['id']));
});

test('темы: список раздела и liveIndex строятся из таблицы', function () {
    seedForum();
    $t = Topic::create(1, 10, 'Тема');
    $p = Post::create((int)$t['id'], 10, 'тело');
    Topic::onNewPost((int)$t['id'], 10, (int)$p['id']);

    $row = Topic::liveIndex()[(int)$t['id']];
    assertSame((int)$p['id'], $row['last_post_id']);
    assertSame(1, $row['section_id']);
    assertSame(1, (int)Db::scalar('SELECT posts_count FROM topics WHERE id = ?', [(int)$t['id']]));

    $page = Topic::forSection(1, 1);
    assertSame(1, $page['total']);
    assertSame(1, $page['pages']);
    assertSame((int)$t['id'], (int)$page['items'][0]['id']);
    assertSame(1, Topic::countBySection(1));
    assertSame(0, Topic::countBySection(2));
});

test('темы: перенос и переименование меняют строку и бампают ревизии', function () {
    seedForum();
    $t  = Topic::create(1, 10, 'Старый заголовок');
    $id = (int)$t['id'];

    $before = Db::version('section:2');
    Topic::moveTo($id, 2);
    assertSame(2, (int)Db::scalar('SELECT section_id FROM topics WHERE id = ?', [$id]));
    assertTrue(Db::version('section:2') > $before, 'ревизия раздела-приёмника растёт');
    assertSame(0, Topic::countBySection(1));
    assertSame(1, Topic::countBySection(2));

    $v = Db::version('topic:' . $id);
    Topic::rename($id, 'Новый заголовок');
    assertSame('Новый заголовок', Topic::find($id)['title']);
    assertTrue(Db::version('topic:' . $id) > $v, 'ревизия темы растёт');
});

test('темы: удаление убирает строку темы и счётчик просмотров', function () {
    seedForum();
    $t  = Topic::create(1, 10, 'Удаляемая');
    $id = (int)$t['id'];
    Db::run('INSERT INTO views(topic_id, views) VALUES(?, 5)', [$id]);

    Topic::delete($id);

    assertSame(null, Topic::find($id));
    assertSame(0, (int)Db::scalar('SELECT COUNT(*) FROM views WHERE topic_id = ?', [$id]));
    assertFalse(isset(Topic::liveIndex()[$id]));
});

test('темы: legacy-файлы импортируются в таблицу ровно один раз', function () {
    seedForum();
    Legacy::recordPut('topics', 7, [
        'id' => 7, 'section_id' => 1, 'author_id' => 10, 'title' => 'Legacy',
        'created_at' => time() - 100, 'last_post_at' => time() - 50,
        'last_post_user_id' => 10, 'posts_count' => 2, 'last_post_id' => 2,
        'is_pinned' => true, 'is_closed' => false, 'recent_posts' => [],
    ]);
    Legacy::logAppend('topics/section_1', [
        'id' => 7, 'last_post_at' => time() - 50, 'is_pinned' => true,
        'posts_count' => 2, 'last_post_id' => 2,
    ]);
    Files::put('views/topic_7.json', json_encode(['views' => 9]));

    $m = new ReflectionMethod(Installer::class, 'importLegacyTopics');
    $m->setAccessible(true);
    $m->invoke(null);

    $t = Topic::find(7);
    assertTrue($t !== null, 'тема импортирована');
    assertSame('Legacy', $t['title']);
    assertSame(true, $t['is_pinned']);
    assertSame(2, $t['last_post_id']);
    assertSame(9, ViewCounter::get(7));
    assertFalse(is_file(STORAGE_PATH . '/topics/7.json'), 'legacy-запись сохранена как .bak');
    assertFalse(is_file(STORAGE_PATH . '/topics/section_1.jsonl'), 'legacy-индекс сохранён как .bak');

    $m->invoke(null); // маркер: повторный импорт — no-op
    assertSame(1, (int)Db::scalar('SELECT COUNT(*) FROM topics WHERE id = ?', [7]));
});