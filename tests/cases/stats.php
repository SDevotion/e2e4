<?php
declare(strict_types=1);

use App\Core\Db;
use App\Core\Files;
use App\Core\Installer;
use App\Models\Authors;
use App\Models\Post;
use App\Models\Stats;
use App\Models\Topic;
use App\Models\User;

/**
 * Этап 5C: агрегаты в SQLite (stats_sections, stats_recent, authors).
 * Проверяем то, что решает судьбу данных главной и админки: инкременты
 * счётчиков, потолок ленты «последних тем», пересчёт при удалении/переносе,
 * топ авторов с инвалидацией кэша и уход legacy-файлов в .bak.
 */

/** Вызов приватного статического импортёра установщика. */
function stInvoke(string $method): void
{
    $m = new ReflectionMethod(Installer::class, $method);
    $m->setAccessible(true);
    $m->invoke(null);
}

/** Тема с первым сообщением — обычный путь главной. */
function stTopic(int $sectionId, int $authorId, string $title): array
{
    $topic = Topic::create($sectionId, $authorId, $title);
    $post  = Post::create((int)$topic['id'], $authorId, 'текст');
    Topic::onNewPost((int)$topic['id'], $authorId, (int)$post['id']);
    return $topic;
}

test('агрегаты: счётчики и лента в SQLite, файлов stats больше нет', function () {
    seedForum();
    $topic = stTopic(1, 10, 'Первая');

    assertSame(['topics' => 1, 'posts' => 1], Stats::totals());
    assertSame(1, Stats::sectionStats()[1]['topics']);
    assertSame(1, Stats::sectionStats()[1]['posts']);
    assertSame((int)$topic['id'], Stats::sectionStats()[1]['last']['id']);
    assertSame((int)$topic['id'], Stats::recent(5)[0]['id']);
    assertSame('Первая', Stats::recent(5)[0]['title']);

    assertFalse(is_file(STORAGE_PATH . '/stats.json'), 'агрегат не файлом');
    assertFalse(is_file(STORAGE_PATH . '/stats/authors.json'), 'топ авторов не файлом');
    assertFalse(is_dir(STORAGE_PATH . '/stats'), 'каталог агрегатов не создаётся');
});

test('агрегаты: удаление и перенос темы пересчитывают оба раздела', function () {
    seedForum();
    $a = stTopic(1, 10, 'A');
    $b = stTopic(1, 10, 'B');
    assertSame(['topics' => 2, 'posts' => 2], Stats::totals());

    Topic::moveTo((int)$b['id'], 2);
    assertSame(1, Stats::sectionStats()[1]['topics']);
    assertSame(1, Stats::sectionStats()[2]['topics']);
    assertSame(['topics' => 2, 'posts' => 2], Stats::totals());

    Topic::delete((int)$a['id']);
    assertSame(0, Stats::sectionStats()[1]['topics']);
    assertSame(['topics' => 1, 'posts' => 1], Stats::totals());
    assertSame([(int)$b['id']], array_column(Stats::recent(10), 'id'), 'удалённая тема ушла из ленты');
});

test('агрегаты: лента держит не более 10 тем', function () {
    seedForum();
    $ids = [];
    for ($i = 1; $i <= 12; $i++) {
        $ids[$i] = (int)stTopic(1, 10, 'Тема ' . $i)['id'];
    }

    $recent = Stats::recent(10);
    assertSame(10, count($recent), 'потолок ленты прежний');
    assertSame(10, (int)Db::scalar('SELECT COUNT(*) FROM stats_recent'));
    assertSame(5, count(Stats::recent(5)));
    assertSame([], Stats::recent(0));
    // Порядок при равных отметках — порядок касания, как у прежнего usort.
    assertSame(array_slice($ids, 0, 10), array_column($recent, 'id'));
});

test('топ авторов: агрегат в таблице, кэш инвалидируется ревизией', function () {
    seedForum();
    $user = User::create('writer', 'w@example.com', 'secret123');
    $id = (int)$user['id'];
    stTopic(1, $id, 'Тема автора');

    $top = Authors::top(5);
    assertSame($id, $top[0]['id']);
    assertSame('writer', $top[0]['username']);
    assertSame(1, $top[0]['topics_count']);
    assertSame(1, (int)Db::scalar('SELECT topics_count FROM authors WHERE user_id = ?', [$id]));

    Authors::sync($id, 0);
    assertSame([], Authors::top(5), 'нулевой счётчик убирает автора и кэш');
    Authors::sync($id, 3);
    assertSame(3, Authors::top(5)[0]['topics_count']);

    Db::run('DELETE FROM authors');
    assertSame([$id => 1], Authors::rebuild(), 'rebuild восстанавливает агрегат по счётчикам users');
    assertSame(1, Authors::top(5)[0]['topics_count'], 'источник истины — users.topics_count');
});

test('импорт: legacy stats.json и stats/authors.json уходят в .bak', function () {
    seedForum();
    $topic = stTopic(1, 10, 'Живая тема');
    Files::put('stats.json', json_encode(['sections' => [], 'totals' => ['topics' => 99, 'posts' => 99], 'recent' => []]));
    Files::put('stats/authors.json', '{"10":99}');

    stInvoke('importLegacyStats');

    assertTrue(Db::metaGet('stats_imported') !== null, 'маркер выставлен');
    assertFalse(is_file(STORAGE_PATH . '/stats.json'));
    assertFalse(is_file(STORAGE_PATH . '/stats/authors.json'));
    assertTrue(glob(STORAGE_PATH . '/stats.json.*.bak') !== [], 'бэкап агрегата есть');
    assertSame(['topics' => 1, 'posts' => 1], Stats::totals(), 'агрегат пересчитан по таблицам, а не по legacy');
    assertSame((int)$topic['id'], Stats::recent(5)[0]['id']);

    stInvoke('importLegacyStats');
    assertSame(['topics' => 1, 'posts' => 1], Stats::totals(), 'повторный вызов идемпотентен');
});