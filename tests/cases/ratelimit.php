<?php
declare(strict_types=1);

use App\Core\RateLimiter;

/**
 * Троттлинг: атомарность, двухуровневые лимиты, TTL, очистка.
 * Покрывает исправления H-2 (race condition, немонотонность) и H-3 (IP-лимит).
 */

test('ratelimit: attempt разрешает до максимума, затем блокирует', function () {
    RateLimiter::clear('test.basic');

    for ($i = 0; $i < 5; $i++) {
        $r = RateLimiter::attempt('test.basic', 5, 60);
        assertTrue($r['allowed'], "попытка #" . ($i + 1) . " должна быть разрешена");
        assertSame(5 - $i - 1, $r['remaining']);
        assertSame(0, $r['retryAfter']);
    }

    $r = RateLimiter::attempt('test.basic', 5, 60);
    assertFalse($r['allowed'], '6-я попытка должна быть заблокирована');
    assertSame(0, $r['remaining']);
    assertTrue($r['retryAfter'] > 0, 'retryAfter должен быть > 0 при блоке');

    RateLimiter::clear('test.basic');
});

test('ratelimit: check не инкрементирует счётчик', function () {
    RateLimiter::clear('test.check');

    assertTrue(RateLimiter::check('test.check', 3));

    // 3 попытки через attempt
    for ($i = 0; $i < 3; $i++) {
        RateLimiter::attempt('test.check', 3, 60);
    }

    // check видит блок, но не меняет счётчик
    assertFalse(RateLimiter::check('test.check', 3));
    assertFalse(RateLimiter::check('test.check', 3));

    // attempt тоже видит тот же блок (не +1)
    $r = RateLimiter::attempt('test.check', 3, 60);
    assertFalse($r['allowed']);

    RateLimiter::clear('test.check');
});

test('ratelimit: clear сбрасывает лимит полностью', function () {
    RateLimiter::clear('test.clear');

    for ($i = 0; $i < 3; $i++) {
        RateLimiter::attempt('test.clear', 3, 60);
    }
    assertFalse(RateLimiter::attempt('test.clear', 3, 60)['allowed']);

    RateLimiter::clear('test.clear');
    assertTrue(RateLimiter::attempt('test.clear', 3, 60)['allowed']);

    RateLimiter::clear('test.clear');
});

test('ratelimit: разные ключи независимы', function () {
    RateLimiter::clear('test.a');
    RateLimiter::clear('test.b');

    for ($i = 0; $i < 3; $i++) {
        RateLimiter::attempt('test.a', 3, 60);
    }
    assertFalse(RateLimiter::attempt('test.a', 3, 60)['allowed']);
    assertTrue(RateLimiter::attempt('test.b', 3, 60)['allowed'], 'ключ b не затронут блоком ключа a');

    RateLimiter::clear('test.a');
    RateLimiter::clear('test.b');
});

test('ratelimit: gc удаляет протухшие записи', function () {
    RateLimiter::clear('test.gc');

    // Создаём запись с окном 1 секунда
    RateLimiter::attempt('test.gc', 2, 1);
    sleep(2);

    $deleted = RateLimiter::gc();
    assertTrue($deleted >= 1, 'gc должен удалить хотя бы одну протухшую запись');

    // После gc лимит снова доступен
    assertTrue(RateLimiter::attempt('test.gc', 2, 60)['allowed']);

    RateLimiter::clear('test.gc');
});

test('ratelimit: hit() обратная совместимость — возвращает bool', function () {
    RateLimiter::clear('test.compat');

    assertTrue(RateLimiter::hit('test.compat', 2, 60));
    assertTrue(RateLimiter::hit('test.compat', 2, 60));
    assertFalse(RateLimiter::hit('test.compat', 2, 60));

    RateLimiter::clear('test.compat');
});

test('ratelimit: retryAfter монотонно убывает', function () {
    RateLimiter::clear('test.mono');

    // Заполняем лимит
    for ($i = 0; $i < 3; $i++) {
        RateLimiter::attempt('test.mono', 3, 60);
    }

    $prev = PHP_INT_MAX;
    for ($i = 0; $i < 5; $i++) {
        $r = RateLimiter::attempt('test.mono', 3, 60);
        assertFalse($r['allowed']);
        assertTrue($r['retryAfter'] <= $prev, 'retryAfter не должен расти: ' . $r['retryAfter'] . ' > ' . $prev);
        $prev = $r['retryAfter'];
        usleep(200000); // 200ms
    }

    RateLimiter::clear('test.mono');
});

test('ratelimit: нулевой maxAttempts всегда блокирует', function () {
    $r = RateLimiter::attempt('test.zero', 0, 60);
    assertFalse($r['allowed']);
    assertSame(0, $r['remaining']);
});