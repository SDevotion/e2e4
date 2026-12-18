<?php
declare(strict_types=1);

use App\Core\Db;
use App\Core\Legacy;
use App\Core\Installer;
use App\Models\Report;

/**
 * Этап 5A: жалобы в SQLite (таблица reports).
 * Проверяем то, что решает судьбу данных и поведение панели модерации:
 * отсутствие файлов reports*, атомарность решения по жалобе, состав каскадов
 * forgetFor* (id уходят в лог модерации), фильтр/пагинацию страницы жалоб
 * и разовый импорт legacy-журнала (last-wins, tombstone, счётчик id).
 *
 * Легаси-фикстуры создаются legacy-слоем (Legacy), тем же форматом, что и старый код.
 */

/** Вызов приватного статического импортёра установщика. */
function repInvoke(string $method): void
{
    $m = new ReflectionMethod(Installer::class, $method);
    $m->setAccessible(true);
    $m->invoke(null);
}

/** Поля жалобы: по умолчанию — жалоба на тему #5 от пользователя #7. */
function repFields(array $over = []): array
{
    return array_merge([
        'type'         => 'topic',
        'target_id'    => 5,
        'topic_id'     => 0,
        'target_title' => 'Тема',
        'author_id'    => 7,
        'author_name'  => 'Автор',
        'reason'       => 'спам',
    ], $over);
}

/** Строка legacy-журнала reports.jsonl. */
function repLegacy(int $id, array $over = []): array
{
    return array_merge(repFields(), [
        'id'            => $id,
        'created_at'    => 1700000000 + $id,
        'status'        => 'open',
        'resolved_by'   => 0,
        'resolved_name' => '',
        'resolved_at'   => 0,
    ], $over);
}

test('жалобы: запись и чтение из SQLite, файлов reports больше нет', function () {
    $a = Report::create(repFields());
    $b = Report::create(repFields(['type' => 'post', 'target_id' => 2, 'topic_id' => 5]));

    assertSame(1, $a['id']);
    assertSame(2, $b['id']);
    assertSame('open', $a['status']);
    assertSame([2, 1], array_column(Report::all(), 'id'), 'свежие сверху');
    assertSame($b, Report::find(2), 'строка жалобы читается целиком');
    assertSame(null, Report::find(99));
    assertSame(['open' => 2, 'accepted' => 0, 'rejected' => 0, 'all' => 2], Report::counts());
    assertSame(2, (int)Db::scalar('SELECT COUNT(*) FROM reports'));

    assertFalse(is_file(STORAGE_PATH . '/reports.jsonl'), 'журнал не создаётся');
    assertFalse(is_file(STORAGE_PATH . '/reports/meta.json'), 'счётчик не создаётся');
    assertFalse(is_dir(STORAGE_PATH . '/reports'), 'каталог домена не создаётся');
});

test('жалобы: hasOpen отсекает повтор, решение по жалобе атомарно', function () {
    $r = Report::create(repFields());

    assertTrue(Report::hasOpen(7, 'topic', 5));
    assertFalse(Report::hasOpen(7, 'topic', 6));
    assertFalse(Report::hasOpen(8, 'topic', 5));
    assertFalse(Report::hasOpen(7, 'post', 5));

    assertSame(null, Report::resolve($r['id'], 'open', 3, 'Модер'), 'статус «открыта» — не решение');
    assertSame(null, Report::resolve($r['id'], 'nope', 3, 'Модер'), 'неизвестный статус');
    assertSame(null, Report::resolve(404, 'accepted', 3, 'Модер'), 'несуществующая жалоба');

    $done = Report::resolve($r['id'], 'accepted', 3, 'Модер');
    assertSame('accepted', $done['status']);
    assertSame(3, $done['resolved_by']);
    assertSame('Модер', $done['resolved_name']);
    assertTrue($done['resolved_at'] > 0, 'отметка решения проставлена');

    assertSame(null, Report::resolve($r['id'], 'rejected', 4, 'Другой'), 'повторное решение невозможно');
    assertSame('accepted', Report::find($r['id'])['status']);
    assertSame(3, Report::find($r['id'])['resolved_by']);
    assertFalse(Report::hasOpen(7, 'topic', 5), 'решённая жалоба не блокирует новую');
    assertSame(['open' => 0, 'accepted' => 1, 'rejected' => 0, 'all' => 1], Report::counts());
});

test('жалобы: страница фильтрует по статусу и сохраняет пагинацию', function () {
    for ($i = 1; $i <= 17; $i++) {
        Report::create(repFields(['target_id' => $i]));
    }
    Report::resolve(1, 'rejected', 3, 'Модер');

    $open = Report::page(1);
    assertSame(16, $open['total']);
    assertSame(15, count($open['items']));
    assertSame(2, $open['pages']);
    assertSame(17, $open['items'][0]['id']);
    assertSame([2], array_column(Report::page(2)['items'], 'id'), 'вторая страница открытого фильтра');

    assertSame(17, Report::page(1, 'all')['total']);
    assertSame([1], array_column(Report::page(1, 'rejected')['items'], 'id'));
    assertSame(17, Report::page(1, 'nope')['total'], 'неизвестный фильтр = все');
});

test('жалобы: каскады снятия возвращают id и чистят таблицу', function () {
    $t   = Report::create(repFields());
    $p1  = Report::create(repFields(['type' => 'post', 'target_id' => 1, 'topic_id' => 5]));
    $p2  = Report::create(repFields(['type' => 'post', 'target_id' => 2, 'topic_id' => 5]));
    $p3  = Report::create(repFields(['type' => 'post', 'target_id' => 1, 'topic_id' => 6]));
    $u   = Report::create(repFields(['type' => 'user', 'target_id' => 7, 'author_id' => 9]));
    $own = Report::create(repFields(['author_id' => 9, 'target_id' => 8]));

    assertSame([$p1['id'], $p2['id']], Report::forgetForPostBatch(5, [1, 2, 1]), 'батч по сообщениям темы');
    assertSame([], Report::forgetForPostBatch(5, []), 'пустой батч');
    assertSame([], Report::forgetForPostBatch(6, [3]), 'чужие сообщения не задеты');
    assertSame([$p3['id']], Report::forgetForPost(6, 1));
    assertSame([$t['id']], Report::forgetForTopic(5));
    assertSame([$u['id']], Report::forgetForUser(7), 'жалоба на профиль снята');
    assertSame([$own['id']], Report::forgetForUser(9), 'жалобы автора сняты');
    assertSame([], Report::forgetForUser(9), 'повторный каскад пуст');
    assertSame([], Report::all());
    assertSame(0, (int)Db::scalar('SELECT COUNT(*) FROM reports'));
});

test('импорт: журнал жалоб переносится со статусами и уходит в .bak', function () {
    seedForum();
    Legacy::logAppend('reports', repLegacy(1));
    Legacy::logAppend('reports', repLegacy(2, ['type' => 'post', 'target_id' => 3, 'topic_id' => 5, 'reason' => 'офтоп']));
    // Решение по жалобе #2 — вторая строка журнала (last-wins).
    Legacy::logAppend('reports', repLegacy(2, [
        'type' => 'post', 'target_id' => 3, 'topic_id' => 5, 'reason' => 'офтоп',
        'status' => 'accepted', 'resolved_by' => 3, 'resolved_name' => 'Модер', 'resolved_at' => 1700000200,
    ]));
    Legacy::logAppend('reports', repLegacy(3));
    Legacy::logAppend('reports', ['id' => 3, 'deleted' => true]);
    Legacy::mutate('reports/meta', static function (array &$m): void { $m['next_id'] = 9; });
    assertTrue(is_file(STORAGE_PATH . '/reports.jsonl'), 'legacy-журнал на месте');

    repInvoke('importLegacyReports');

    $all = Report::all();
    assertSame([2, 1], array_column($all, 'id'));
    assertSame('accepted', $all[0]['status'], 'решение сохранено');
    assertSame(3, $all[0]['resolved_by']);
    assertSame('Модер', $all[0]['resolved_name']);
    assertSame(1700000200, $all[0]['resolved_at']);
    assertSame('офтоп', $all[0]['reason']);
    assertSame(5, $all[0]['topic_id']);
    assertSame('open', $all[1]['status']);
    assertSame(null, Report::find(3), 'снятая жалоба не воскресает');

    assertFalse(is_file(STORAGE_PATH . '/reports.jsonl'), 'журнал сохранён как .bak');
    assertFalse(is_file(STORAGE_PATH . '/reports/meta.json'), 'счётчик сохранён как .bak');
    assertTrue(glob(STORAGE_PATH . '/reports.jsonl.*.bak') !== [], 'бэкап журнала есть');
    assertTrue(Db::metaGet('reports_imported') !== null, 'маркер выставлен');

    $new = Report::create(repFields());
    assertSame(10, $new['id'], 'id продолжается от legacy next_id, а не от max(id)');
});

test('импорт: повторный вызов идемпотентен, id не переиспользуются', function () {
    seedForum();
    Legacy::logAppend('reports', repLegacy(1));
    Legacy::logAppend('reports', repLegacy(2));
    Legacy::mutate('reports/meta', static function (array &$m): void { $m['next_id'] = 2; });

    repInvoke('importLegacyReports');
    assertSame(3, Report::create(repFields())['id']);

    repInvoke('importLegacyReports');
    assertSame(3, (int)Db::scalar('SELECT COUNT(*) FROM reports'), 'дублей нет: 2 импортированы + 1 создана');
    assertSame(4, Report::create(repFields())['id'], 'счётчик не откатился');
});

test('жалобы: полный прогон установщика переносит журнал и не создаёт файлов', function () {
    seedForum();
    Legacy::logAppend('reports', repLegacy(1));
    Legacy::mutate('reports/meta', static function (array &$m): void { $m['next_id'] = 1; });

    Installer::run();

    assertTrue(Db::metaGet('reports_imported') !== null, 'импортёр вызван из migrateStorage');
    assertSame(1, (int)Db::scalar('SELECT COUNT(*) FROM reports'));
    assertSame(1, Report::all()[0]['id']);
    assertFalse(is_file(STORAGE_PATH . '/reports.jsonl'));

    assertSame(2, Report::create(repFields())['id']);
    assertFalse(is_file(STORAGE_PATH . '/reports.jsonl'), 'запись жалобы не возрождает файл');
    assertFalse(is_file(STORAGE_PATH . '/reports/meta.json'));
});