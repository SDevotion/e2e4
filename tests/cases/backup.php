<?php
declare(strict_types=1);

use App\Core\Backup;
use App\Core\FileDB;
use App\Models\ContentRevision;
use App\Models\Post;
use App\Models\Settings;
use App\Models\Topic;
use App\Models\User;

/**
 * Резервное копирование из настроек админки: включение, период, копии, состав.
 */

function bkCategory(string $rel): ?string
{
    $m = new ReflectionMethod(Backup::class, 'categoryOf');
    $m->setAccessible(true);
    return $m->invoke(null, $rel);
}
function bkArchives(): array { return glob(BASE_PATH . '/backups/storage_*.tar.gz') ?: []; }

test('бэкап: настройки по умолчанию (включён, 7 копий, 24 ч)', function () {
    $s = Settings::backup();
    assertTrue($s['enabled']);
    assertSame(7, $s['keep']);
    assertSame(24, $s['period_hours']);
    assertTrue($s['include']['content']);
    assertTrue($s['include']['users']);
    assertTrue($s['include']['trash']);
    assertFalse($s['include']['service']);
});

test('бэкап: saveBackup + clamp', function () {
    Settings::saveBackup(['enabled' => false, 'keep' => 999, 'period_hours' => 1, 'include' => ['content' => true, 'trash' => false]]);
    $s = Settings::backup();
    assertFalse($s['enabled']);
    assertSame(Settings::BACKUP_KEEP_MAX, $s['keep']);
    assertSame(1, $s['period_hours']);
    assertTrue($s['include']['content']);
    assertFalse($s['include']['trash']);
    assertFalse($s['include']['service']);
});

test('бэкап: categoryOf относит данные к категориям и отсекает операционные', function () {
    assertSame('content', bkCategory('posts/topic_1/1.md'));
    assertSame('content', bkCategory('posts/bodies_1.jsonl'));
    assertSame('content', bkCategory('posts/bodies_1_0.jsonl'));
    assertSame('revisions', bkCategory('revisions/post_1_1.jsonl'));
    assertSame('content', bkCategory('posts/topic_1.jsonl'));
    assertSame('content', bkCategory('topics/1.json'));
    assertSame('content', bkCategory('polls/topic_1.json'));
    assertSame('users', bkCategory('users/1.json'));
    assertSame('users', bkCategory('roles/1.json'));
    assertSame('settings', bkCategory('settings/mail.json'));
    assertSame('revisions', bkCategory('revisions/post_1_1/x.md'));
    assertSame('trash', bkCategory('trash/post_1_1/body.md'));
    assertSame('moderation', bkCategory('moderation.jsonl'));
    assertSame('reports', bkCategory('reports.jsonl'));
    assertSame('service', bkCategory('reads/user_1.json'));
    assertSame('service', bkCategory('stats.json'));
    assertSame(null, bkCategory('cache/x.ser'));
    assertSame(null, bkCategory('queue.jsonl'));
    assertSame(null, bkCategory('cron/queue.lock'));
    assertSame(null, bkCategory('ratelimit/x.json'));
    assertSame(null, bkCategory('initial-admin.txt'));
    assertSame(null, bkCategory('installed.lock'));
    assertSame(null, bkCategory('posts/topic_1/1.md.lock'));
});

test('бэкап: выключено — плановый запуск не создаёт копию', function () {
    $before = count(bkArchives());
    Settings::saveBackup(['enabled' => false, 'keep' => 7, 'period_hours' => 24, 'include' => ['content' => true]]);
    Backup::maybeRun(true);
    assertSame($before, count(bkArchives()));
});

test('бэкап: runNow создаёт копию только из выбранных категорий', function () {
    if (!class_exists('PharData')) { echo "    (пропуск: PharData недоступен)\n"; return; }
    $existed = is_dir(BASE_PATH . '/backups');
    try {
        seedForum();
        $u = User::create('author', 'author@example.com', 'secret123');
        $t = Topic::create(1, (int)$u['id'], 'Тема');
        Post::create((int)$t['id'], (int)$u['id'], 'тело');
        ContentRevision::savePostBody((int)$t['id'], 1, 'старое тело', (int)$u['id']);
        FileDB::put('trash/post_9_9/body.md', 'удалённое');
        FileDB::put('cache/test.ser', 'кэш');
        Settings::saveBackup([
            'enabled' => true, 'keep' => 7, 'period_hours' => 24,
            'include' => ['content' => true, 'users' => true, 'settings' => true, 'revisions' => true,
                          'trash' => false, 'moderation' => true, 'reports' => true, 'service' => false],
        ]);
        $r = Backup::runNow();
        assertTrue($r['ok'], 'runNow успешен: ' . ($r['error'] ?? ''));
        $archives = bkArchives();
        assertTrue(count($archives) >= 1);
        $phar = new PharData($archives[0]);
        $names = [];
        $iter = new RecursiveIteratorIterator($phar);
        foreach ($iter as $f) $names[] = $iter->getSubPathname();
        $has = static function (string $prefix) use ($names): bool {
            foreach ($names as $n) if (str_starts_with($n, $prefix)) return true;
            return false;
        };
        assertTrue($has('posts/'), 'контент в копии');
        assertTrue($has('users/'), 'пользователи в копии');
        assertTrue($has('revisions/'), 'ревизии в копии');
        assertFalse($has('trash/'), 'корзина исключена выбором');
        assertFalse($has('cache/'), 'кэш исключён всегда');
    } finally {
        if (!$existed) rrmdir(BASE_PATH . '/backups');
    }
});