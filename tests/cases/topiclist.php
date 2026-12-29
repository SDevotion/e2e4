<?php
declare(strict_types=1);

use App\Core\Db;
use App\Core\Paginator;
use App\Models\Post;
use App\Models\Settings;
use App\Models\Topic;

/**
 * Характеризационные тесты списочной стороны тем (этап E.7).
 * Закрепляют ТЕКУЩЕЕ поведение ПЕРЕД выносом pageSlice/forSection/findMany
 * в TopicList: ярусный порядок «закреплённые → горячие → свежие», склейку
 * страниц на стыке ярусов, clamp номера страницы, выключенную горячесть
 * (яруса нет вовсе), фильтр requirePosts, разрешение равных отметок времени
 * по id DESC и контракт findMany (порядок входа, дедуп, пропуск отсутствующих).
 *
 * Время и hot_until правятся прямо в строке topics — как в tests/cases/hot.php,
 * детерминированно и без sleep(). Продакшн-код на момент добавления не меняется.
 */

/** Тема с одним сообщением; $age — «возраст» последнего сообщения в секундах. */
function tlTopic(string $title, int $age, int $sectionId = 1): int
{
    $topic = Topic::create($sectionId, 10, $title);
    $id    = (int)$topic['id'];
    $post  = Post::create($id, 10, 'текст: ' . $title);
    Topic::onNewPost($id, 10, (int)$post['id']);
    Db::run('UPDATE topics SET last_post_at = ? WHERE id = ?', [time() - $age, $id]);
    return $id;
}

/** Пометить тему горячей (срок в будущем) — правило «тишины» соблюдено возрастом. */
function tlMakeHot(int $id): void
{
    Db::run('UPDATE topics SET hot_until = ? WHERE id = ?', [time() + 3600, $id]);
}

/** Ожидаемый порядок: закреплённые → горячие → обычные, внутри — свежесть, затем id DESC. */
function tlExpected(array $ids): array
{
    $rows = [];
    foreach ($ids as $id) {
        $t = Topic::find($id);
        $rows[] = [
            'id'   => $id,
            'tier' => !empty($t['is_pinned']) ? 0 : ((int)$t['hot_until'] > time() ? 1 : 2),
            'at'   => (int)$t['last_post_at'],
        ];
    }
    usort($rows, static function (array $a, array $b): int {
        return [$a['tier'], -$a['at'], -$a['id']] <=> [$b['tier'], -$b['at'], -$b['id']];
    });
    return array_column($rows, 'id');
}

test('списки: пустой раздел и clamp номера страницы', function () {
    seedForum();
    $empty = Topic::pageSlice(2, 1, false);
    assertSame([], $empty['ids']);
    assertSame(0, $empty['total']);
    assertSame(1, $empty['pages'], 'пустой список — одна страница');
    assertSame(1, $empty['page']);

    tlTopic('Одна', 60);
    $zero = Topic::pageSlice(1, 0, false);
    assertSame(1, $zero['page'], 'нулевая страница поднимается до первой');
    $over = Topic::pageSlice(1, 99, false);
    assertSame(1, $over['page'], 'страница за пределами зажимается в последнюю');
    assertSame(1, count($over['ids']));

    $neg = Topic::pageSlice(1, -5, false);
    assertSame(1, $neg['page']);
});

test('списки: страница на стыке ярусов склеивается без дублей и пропусков', function () {
    seedForum();
    $per    = Paginator::PER_PAGE;
    $pinned = [];
    for ($i = 0; $i < $per; $i++) {
        $id = tlTopic('Закреплённая ' . $i, 1000 + $i);
        Topic::toggleFlag($id, 'is_pinned');
        $pinned[] = $id;
    }
    $hot = [];
    for ($i = 0; $i < 3; $i++) {
        $id = tlTopic('Горячая ' . $i, 2000 + $i);
        tlMakeHot($id);
        $hot[] = $id;
    }
    $normal = [];
    for ($i = 0; $i < 5; $i++) {
        $normal[] = tlTopic('Обычная ' . $i, 3000 + $i);
    }

    $all = array_merge($pinned, $hot, $normal);
    $expected = tlExpected($all);

    $p1 = Topic::pageSlice(1, 1, false);
    assertSame(count($all), $p1['total']);
    assertSame(2, $p1['pages']);
    assertSame(array_slice($expected, 0, $per), $p1['ids'], 'первая страница — целиком ярус закреплённых');

    $p2 = Topic::pageSlice(1, 2, false);
    assertSame(array_slice($expected, $per), $p2['ids'], 'вторая страница начинается с горячих и добивает обычными');
    assertSame(8, count($p2['ids']));

    $merged = array_merge($p1['ids'], $p2['ids']);
    assertSame($expected, $merged);
    assertSame(count($all), count(array_unique($merged)), 'темы не дублируются между страницами');
});

test('списки: выключенная горячесть — яруса нет, все незакреплённые по свежести', function () {
    seedForum();
    $hot   = tlTopic('Горячая', 600);
    tlMakeHot($hot);
    $fresh = tlTopic('Свежая', 60);
    $pinned = tlTopic('Закреплённая', 900);
    Topic::toggleFlag($pinned, 'is_pinned');

    assertSame([$pinned, $hot, $fresh], Topic::pageSlice(1, 1, false)['ids'], 'включено: горячая выше свежей');

    Settings::saveContent(['hot_enabled' => false, 'hot_window' => 60, 'hot_posts' => 10, 'hot_duration' => 60]);
    resetLocalSnapshots();

    assertSame([$pinned, $fresh, $hot], Topic::pageSlice(1, 1, false)['ids'], 'выключено: подъёма нет');
    assertSame([$pinned, $fresh, $hot], array_column(Topic::forSection(1, 1)['items'], 'id'), 'раздел тот же порядок');
});

test('списки: requirePosts отсекает темы без сообщений, раздел их показывает', function () {
    seedForum();
    $empty = (int)Topic::create(1, 10, 'Пустая')['id'];
    // Пустая тема создаётся «сейчас» — сдвигаем её назад, чтобы порядок был явным.
    Db::run('UPDATE topics SET last_post_at = ? WHERE id = ?', [time() - 300, $empty]);
    $withPost = tlTopic('С сообщением', 60);

    $feed = Topic::pageSlice(null, 1, true);
    assertSame([$withPost], $feed['ids'], 'лента не показывает пустые темы');
    assertSame(1, $feed['total']);

    $all = Topic::pageSlice(1, 1, false);
    assertSame(2, $all['total'], 'без фильтра пустая тема учитывается');
    assertSame([$withPost, $empty], $all['ids'], 'свежая с сообщением выше пустой');

    $section = Topic::forSection(1, 1);
    assertSame(2, $section['total']);
    assertSame([$withPost, $empty], array_column($section['items'], 'id'), 'forSection включает пустые');
});

test('списки: равные отметки времени разрешаются по id DESC, обход страниц полный', function () {
    seedForum();
    $per = Paginator::PER_PAGE;
    $ids = [];
    for ($i = 0; $i < $per + 4; $i++) {
        $ids[] = tlTopic('Ровно ' . $i, 500); // одинаковый возраст у всех
    }
    // Выровнять отметки в одну секунду начисто (создание шло в разные секунды).
    $at = time() - 500;
    foreach ($ids as $id) {
        Db::run('UPDATE topics SET last_post_at = ? WHERE id = ?', [$at, $id]);
    }

    $expected = array_reverse($ids); // при равном времени — свежие id выше
    $seen = [];
    $pages = Topic::pageSlice(1, 1, false)['pages'];
    assertSame(2, $pages);
    for ($p = 1; $p <= $pages; $p++) {
        foreach (Topic::pageSlice(1, $p, false)['ids'] as $id) $seen[] = $id;
    }
    assertSame($expected, $seen, 'порядок по id DESC при равном времени, страницы без пропусков');
    assertSame(count($ids), count(array_unique($seen)));
});

test('списки: findMany — порядок входа, дедуп, пропуск отсутствующих и неположительных id', function () {
    seedForum();
    $a = tlTopic('A', 300);
    $b = tlTopic('B', 200);
    $c = tlTopic('C', 100);

    $rows = Topic::findMany([$c, $a, $c, 99999, 0, -5, $b]);
    assertSame([$c, $a, $b], array_column($rows, 'id'), 'порядок как во входном списке, без повторов');
    assertSame('C', $rows[0]['title']);
    assertTrue(array_key_exists('recent_posts', $rows[0]), 'запись гидратирована полностью');
    assertSame([], Topic::findMany([]));
    assertSame([], Topic::findMany([0, -1, 99999]));

    // Строка меняется в обход модели — findMany не кэширует между вызовами.
    Db::run('UPDATE topics SET title = ? WHERE id = ?', ['C изменена', $c]);
    assertSame('C изменена', Topic::findMany([$c])[0]['title'], 'повторный вызов читает свежие данные');
});