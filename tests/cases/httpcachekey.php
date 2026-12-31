<?php
declare(strict_types=1);

use App\Core\Cache;
use App\Core\ContentVersion;
use App\Core\Db;
use App\Core\HttpCache;
use App\Models\Post;
use App\Models\Topic;

/**
 * v6.12 (perf): адресный ключ micro-cache, ревизия контента — в значении.
 *
 * Контракты: инвалидация мгновенная (ревизия не совпала — промах), изоляция
 * адресов и страниц прежняя, правило F7 (ревизия фиксируется на промахе)
 * сохранено, мусор версионных строк не создаётся, срок строки = TTL micro-cache.
 * Хелперы с префиксом hcs*, чтобы не пересекаться с httpcache.php/cacheshard.php.
 */

/** Число строк page-кэша в таблице (все адреса). */
function hcsRows(): int
{
    return (int)Db::scalar('SELECT COUNT(*) FROM cache WHERE key LIKE ?', ['%:http:%']);
}

/** GET-адрес для micro-cache. */
function hcsGet(string $uri, int $page = 1): void
{
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = $uri;
    $_GET = $page > 1 ? ['page' => $page] : [];
    http_response_code(200);
}

/** Промах + рендер + запись (как App::run при промахе). */
function hcsRender(string $body): void
{
    ob_start();
    HttpCache::serveHit();
    ob_end_clean();
    ob_start();
    HttpCache::finalize($body, true);
    ob_end_clean();
}

test('micro-cache: повторная инвалидация не плодит строки кэша', function () {
    hcsGet('/');
    for ($i = 1; $i <= 12; $i++) {
        hcsRender('<html>v' . $i . '</html>');
        assertSame(1, hcsRows(), 'на адрес ровно одна строка, прежняя перезаписана');
        ContentVersion::bump();
        setStatic(ContentVersion::class, 'bumped', false);
        resetLocalSnapshots();
    }
    hcsRender('<html>final</html>');
    assertSame(1, hcsRows());

    resetLocalSnapshots();
    ob_start();
    $hit = HttpCache::serveHit();
    $body = ob_get_clean();
    assertTrue($hit);
    assertSame('<html>final</html>', $body, 'отдаётся последняя версия');
});

test('micro-cache: старое тело не выдаётся под новой ревизией', function () {
    hcsGet('/');
    hcsRender('<html>до публикации</html>');
    resetLocalSnapshots();

    ContentVersion::bump();
    setStatic(ContentVersion::class, 'bumped', false);
    resetLocalSnapshots();

    ob_start();
    $hit = HttpCache::serveHit();
    $body = ob_get_clean();
    assertFalse($hit, 'ревизия сменилась — промах, хотя ключ тот же');
    assertSame('', $body);
});

test('micro-cache: F7 — публикация во время рендера не делает тело видимым', function () {
    hcsGet('/');
    // Промах фиксирует ревизию ДО чтения данных контроллером.
    ob_start();
    assertFalse(HttpCache::serveHit());
    ob_end_clean();

    // Пока шёл рендер, вышла публикация.
    ContentVersion::bump();
    setStatic(ContentVersion::class, 'bumped', false);

    ob_start();
    HttpCache::finalize('<html>устаревшее тело</html>', true);
    ob_end_clean();
    resetLocalSnapshots();

    ob_start();
    $hit = HttpCache::serveHit();
    $body = ob_get_clean();
    assertFalse($hit, 'тело сохранено под старой ревизией и не должно выдаваться');
    assertSame('', $body);
});

test('micro-cache: срок строки равен TTL micro-cache, а не TTL таблицы', function () {
    hcsGet('/');
    hcsRender('<html>ttl</html>');
    $left = (int)Db::scalar('SELECT MAX(expires_at) - ? FROM cache WHERE key LIKE ?', [time(), '%:http:%']);
    assertTrue($left > 0 && $left <= 60, 'строка живёт до 60 с, получено ' . $left);
});

test('micro-cache: адреса и страницы изолированы, по строке на каждый', function () {
    seedForum();
    $t = Topic::create(1, 10, 'Тема');
    $tid = (int)$t['id'];
    $p = Post::create($tid, 10, 'тело');
    Topic::onNewPost($tid, 10, (int)$p['id']);

    hcsGet('/');                       hcsRender('home-1');
    hcsGet('/', 2);                    hcsRender('home-2');
    hcsGet('/section/1');              hcsRender('section-1');
    hcsGet('/topic/' . $tid);          hcsRender('topic');
    assertSame(4, hcsRows(), 'четыре адреса — четыре строки');

    foreach ([['/', 1, 'home-1'], ['/', 2, 'home-2'], ['/section/1', 1, 'section-1'], ['/topic/' . $tid, 1, 'topic']] as [$uri, $page, $expect]) {
        hcsGet($uri, $page);
        resetLocalSnapshots();
        ob_start();
        $hit = HttpCache::serveHit();
        $body = ob_get_clean();
        assertTrue($hit, 'попадание для ' . $uri . ' p' . $page);
        assertSame($expect, $body);
    }
});

test('micro-cache: новая тема сбрасывает свой раздел, чужой остаётся', function () {
    seedForum();
    hcsGet('/section/1'); hcsRender('s1');
    hcsGet('/section/2'); hcsRender('s2');

    Topic::create(1, 10, 'Новая в первом');
    resetLocalSnapshots();

    hcsGet('/section/1');
    ob_start(); $hit1 = HttpCache::serveHit(); ob_end_clean();
    assertFalse($hit1);

    hcsGet('/section/2');
    resetLocalSnapshots();
    ob_start(); $hit2 = HttpCache::serveHit(); $body2 = ob_get_clean();
    assertTrue($hit2);
    assertSame('s2', $body2);
    assertSame(2, hcsRows(), 'перезапись не добавляет строк');
});

test('micro-cache: ETag/304 работает при адресном ключе', function () {
    hcsGet('/');
    hcsRender('etag-body');
    $_SERVER['HTTP_IF_NONE_MATCH'] = '"' . sha1('etag-body') . '"';
    resetLocalSnapshots();

    ob_start();
    $hit = HttpCache::serveHit();
    $body = ob_get_clean();
    assertTrue($hit);
    assertSame('', $body);
    assertSame(304, http_response_code());
    unset($_SERVER['HTTP_IF_NONE_MATCH']);
});

test('micro-cache: группа http выметает page-кэш одним вызовом', function () {
    hcsGet('/');              hcsRender('home');
    hcsGet('/section/1');     hcsRender('sec');
    assertSame(2, hcsRows());

    Cache::forgetGroup('http');
    assertSame(0, hcsRows());

    hcsGet('/');
    resetLocalSnapshots();
    ob_start(); $hit = HttpCache::serveHit(); ob_end_clean();
    assertFalse($hit, 'после уборки группы кэш пуст');
});

test('Cache::set: свой TTL не меняет срок чужих записей', function () {
    Cache::set(Cache::prefix() . ':ttl:short', ['v' => 1], 30);
    Cache::set(Cache::prefix() . ':ttl:default', ['v' => 2]);
    $short = (int)Db::scalar('SELECT expires_at - ? FROM cache WHERE key = ?', [time(), Cache::prefix() . ':ttl:short']);
    $long  = (int)Db::scalar('SELECT expires_at - ? FROM cache WHERE key = ?', [time(), Cache::prefix() . ':ttl:default']);
    assertTrue($short > 0 && $short <= 30, 'короткий срок: ' . $short);
    assertTrue($long > 300, 'обычный срок сохранён: ' . $long);
});