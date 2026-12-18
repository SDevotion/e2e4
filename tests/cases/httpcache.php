<?php
declare(strict_types=1);

use App\Core\ContentVersion;
use App\Core\HttpCache;
use App\Models\Post;
use App\Models\Topic;

test('HttpCache: eligible только для гостевых публичных GET', function () {
    $_SERVER['REQUEST_METHOD'] = 'GET';

    $_SERVER['REQUEST_URI'] = '/';
    assertTrue(HttpCache::eligible());

    $_SERVER['REQUEST_URI'] = '/topic/5';
    assertTrue(HttpCache::eligible());

    $_SERVER['REQUEST_URI'] = '/section/2';
    assertTrue(HttpCache::eligible());

    $_SERVER['REQUEST_URI'] = '/admin';
    assertFalse(HttpCache::eligible());

    $_SERVER['REQUEST_URI'] = '/topic/5/view';
    assertFalse(HttpCache::eligible());

    $_SERVER['REQUEST_URI'] = '/';
    $_COOKIE[session_name()] = 'stale';
    assertFalse(HttpCache::eligible(), 'запросы с session-cookie мимо общего кэша');
    unset($_COOKIE[session_name()]);

    $_SERVER['REQUEST_METHOD'] = 'POST';
    assertFalse(HttpCache::eligible());
});

test('HttpCache: micro-cache попадание и мгновенная инвалидация по ContentVersion', function () {
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/';

    ob_start();
    HttpCache::finalize('<html>v1</html>', true);
    $out = ob_get_clean();
    assertSame('<html>v1</html>', $out);

    resetLocalSnapshots();
    ob_start();
    $hit = HttpCache::serveHit();
    $body = ob_get_clean();
    assertTrue($hit, 'ожидали попадание в micro-cache');
    assertSame('<html>v1</html>', $body);

    ContentVersion::bump();
    resetLocalSnapshots();
    ob_start();
    $hit2 = HttpCache::serveHit();
    ob_end_clean();
    assertFalse($hit2, 'после публикации контента кэш должен промахнуться');
});

test('HttpCache: ETag → 304 без тела', function () {
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/';

    ob_start();
    HttpCache::finalize('body', true);
    ob_end_clean();

    $_SERVER['HTTP_IF_NONE_MATCH'] = '"' . sha1('body') . '"';
    resetLocalSnapshots();

    ob_start();
    $hit = HttpCache::serveHit();
    $body = ob_get_clean();
    assertTrue($hit);
    assertSame('', $body);
    assertSame(304, http_response_code());
});

test('HttpCache: не кэширует ответы со статусом не 200', function () {
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/';
    http_response_code(404);

    ob_start();
    HttpCache::finalize('not found', true);
    $out = ob_get_clean();
    assertSame('not found', $out);

    resetLocalSnapshots();
    http_response_code(200);
    ob_start();
    $hit = HttpCache::serveHit();
    ob_end_clean();
    assertFalse($hit);
});

test('HttpCache: страница темы инвалидируется новым сообщением (ревизия БД)', function () {
    seedForum();
    $t = Topic::create(1, 10, 'Тема');
    $p = Post::create((int)$t['id'], 10, 'первый');
    Topic::onNewPost((int)$t['id'], 10, (int)$p['id']);

    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/topic/' . (int)$t['id'];

    ob_start();
    HttpCache::finalize('<html>t1</html>', true);
    ob_end_clean();

    resetLocalSnapshots();
    ob_start();
    $hit = HttpCache::serveHit();
    ob_end_clean();
    assertTrue($hit, 'ожидали попадание в кэш страницы темы');

    $next = Post::create((int)$t['id'], 10, 'второй');
    Topic::onNewPost((int)$t['id'], 10, (int)$next['id']);
    resetLocalSnapshots();

    ob_start();
    $hit2 = HttpCache::serveHit();
    ob_end_clean();
    assertFalse($hit2, 'новое сообщение обязано сбросить кэш своей темы');
});

test('HttpCache: страница раздела инвалидируется новой темой, чужая — нет', function () {
    seedForum();
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/section/1';
    ob_start();
    HttpCache::finalize('<html>s1</html>', true);
    ob_end_clean();

    $_SERVER['REQUEST_URI'] = '/section/2';
    ob_start();
    HttpCache::finalize('<html>s2</html>', true);
    ob_end_clean();

    Topic::create(1, 10, 'Новая тема в первом разделе');
    resetLocalSnapshots();

    $_SERVER['REQUEST_URI'] = '/section/1';
    ob_start();
    $hit1 = HttpCache::serveHit();
    ob_end_clean();
    assertFalse($hit1, 'свой раздел обязан промахнуться');

    $_SERVER['REQUEST_URI'] = '/section/2';
    ob_start();
    $hit2 = HttpCache::serveHit();
    ob_end_clean();
    assertTrue($hit2, 'чужой раздел не должен инвалидироваться');
});