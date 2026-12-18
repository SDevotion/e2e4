<?php
declare(strict_types=1);

use App\Core\Cache;
use App\Core\Db;

/**
 * Кэш живёт в таблице cache (этап 5D): одна строка на ключ, файлов кэша нет.
 * Версионные ключи не плодят ни файлов, ни строк без предела — TTL и gc().
 */

/** Файлы файлового кэша прежних версий (шарды и blob-каталоги). */
function csCacheFiles(): array
{
    $files = [];
    foreach (['b', 'lb', 'ls', 'http', 'agg'] as $dir) {
        foreach (glob(STORAGE_PATH . '/cache/' . $dir . '/*') ?: [] as $file) $files[] = $file;
    }
    return array_merge($files, glob(STORAGE_PATH . '/cache/*.ser') ?: []);
}

test('кэш: set/get round-trip и per-request мемо', function () {
    Cache::set('forum:x:one', ['a' => 1]);
    assertSame(['a' => 1], Cache::get('forum:x:one'));
    assertSame(null, Cache::get('forum:x:missing'));
});

test('кэш: много ключей/версий — строки в таблице, файлов кэша нет', function () {
    if (Cache::driver() === 'apcu') { echo "    (пропуск: APCu)\n"; return; }
    for ($i = 0; $i < 300; $i++) {
        Cache::set('forum:hash:slice:posts/topic_1:post:15:1:v' . $i, ['i' => $i]);
    }
    assertSame([], csCacheFiles(), 'файлов кэша не создаётся');
    assertSame(300, (int)Db::scalar('SELECT COUNT(*) FROM cache'), 'по строке на ключ');
    assertSame(['i' => 299], Cache::get('forum:hash:slice:posts/topic_1:post:15:1:v299'));

    // Повторная запись идентичного значения не меняет срок — дедупликация.
    $exp = (int)Db::scalar('SELECT expires_at FROM cache WHERE key = ?', ['forum:hash:slice:posts/topic_1:post:15:1:v299']);
    Cache::set('forum:hash:slice:posts/topic_1:post:15:1:v299', ['i' => 299]);
    assertSame($exp, (int)Db::scalar('SELECT expires_at FROM cache WHERE key = ?', ['forum:hash:slice:posts/topic_1:post:15:1:v299']));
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

test('кэш: протухшее не читается, gc снимает его и держит потолок', function () {
    if (Cache::driver() === 'apcu') { echo "    (пропуск: APCu)\n"; return; }
    Cache::set('forum:x:live', ['v' => 1]);
    Db::run(
        'INSERT INTO cache(key, grp, value, expires_at) VALUES(?, ?, ?, ?)',
        ['forum:x:old', '', serialize(['v' => 0]), time() - 1]
    );
    assertSame(null, Cache::get('forum:x:old'), 'протухшая запись — промах');

    Cache::gc(true);
    assertSame(1, (int)Db::scalar('SELECT COUNT(*) FROM cache'), 'осталась только живая запись');
    assertSame(['v' => 1], Cache::get('forum:x:live'));
});