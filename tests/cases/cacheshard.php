<?php
declare(strict_types=1);

use App\Core\Cache;

/**
 * Файловый кэш хранится в фиксированном наборе шард-файлов (cache/b/*), а не
 * по файлу на ключ: версионные ключи не плодят файлы. TTL, forget, forgetGroup.
 */

function csBucketFiles(): array
{
    return array_merge(glob(STORAGE_PATH . '/cache/b/*.ser') ?: [], glob(STORAGE_PATH . '/cache/b/*.php') ?: []);
}

test('кэш: set/get round-trip и per-request мемо', function () {
    Cache::set('forum:x:one', ['a' => 1]);
    assertSame(['a' => 1], Cache::get('forum:x:one'));
    assertSame(null, Cache::get('forum:x:missing'));
});

test('кэш: много ключей/версий — файлов не больше FILE_SHARDS', function () {
    if (Cache::driver() === 'apcu') { echo "    (пропуск: APCu)\n"; return; }
    for ($i = 0; $i < 300; $i++) {
        Cache::set('forum:hash:slice:posts/topic_1:post:15:1:v' . $i, ['i' => $i]);
    }
    assertTrue(count(csBucketFiles()) <= 16, 'шард-файлов ≤ 16, получили ' . count(csBucketFiles()));
    assertSame(['i' => 299], Cache::get('forum:hash:slice:posts/topic_1:post:15:1:v299'));
});

test('кэш: forget удаляет запись', function () {
    Cache::set('forum:x:del', ['v' => 1]);
    Cache::forget('forum:x:del');
    assertSame(null, Cache::get('forum:x:del'));
});

test('кэш: forgetGroup выметает группу, чужое остаётся', function () {
    if (Cache::driver() === 'apcu') { echo "    (пропуск: APCu)\n"; return; }
    $p = Cache::prefix() . ':';
    Cache::set($p . 'slice:posts/topic_9:post:15:1:v1', ['g' => 1]);
    Cache::set($p . 'slice:posts/topic_9:post:15:2:v2', ['g' => 2]);
    Cache::set($p . 'slice:posts/topic_8:post:15:1:v1', ['other' => 1]);
    Cache::forgetGroup('log:posts/topic_9');
    assertSame(null, Cache::get($p . 'slice:posts/topic_9:post:15:1:v1'));
    assertSame(null, Cache::get($p . 'slice:posts/topic_9:post:15:2:v2'));
    assertSame(['other' => 1], Cache::get($p . 'slice:posts/topic_8:post:15:1:v1'));
});