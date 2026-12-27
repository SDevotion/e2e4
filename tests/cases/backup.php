<?php
declare(strict_types=1);

use App\Core\Backup;
use App\Core\Files;
use App\Models\ContentRevision;
use App\Models\Post;
use App\Models\Settings;
use App\Models\Topic;
use App\Models\User;

/**
 * Резервное копирование из настроек админки: включение, период, копии, состав.
 * Этапы 0…5D: настройки, пользователи, структура, темы, сообщения, ревизии,
 * вложения (метаданные), корзина, лог модерации и жалобы живут в SQLite —
 * в копию добавляется консистентный снапшот БД (database.sqlite), если включена
 * хотя бы одна категория (после 5E-3c все категории «базовые»). Снапшот БД неделим.
 * runNow() возвращает путь созданного файла — тест читает именно его.
 */

function bkCategory(string $rel): ?string
{
    $m = new ReflectionMethod(Backup::class, 'categoryOf');
    $m->setAccessible(true);
    return $m->invoke(null, $rel);
}
function bkArchives(): array { return glob(BASE_PATH . '/backups/storage_*.tar.gz') ?: []; }
/** Имена записей готового архива (пути внутри storage). */
function bkNames(string $file): array
{
    $phar = new PharData($file);
    $iter = new RecursiveIteratorIterator($phar);
    $names = [];
    foreach ($iter as $f) $names[] = $iter->getSubPathname();
    return $names;
}
function bkHas(array $names, string $prefix): bool
{
    foreach ($names as $n) if (str_starts_with($n, $prefix)) return true;
    return false;
}

test('бэкап: настройки по умолчанию (включён, 7 копий, 24 ч)', function () {
    $s = Settings::backup();
    assertTrue($s['enabled']);
    assertSame(7, $s['keep']);
    assertSame(24, $s['period_hours']);
    assertTrue($s['include']['content']);
    assertTrue($s['include']['users']);
    assertTrue($s['include']['trash']);
    assertTrue($s['include']['reactions'], 'иконки реакций бэкапятся по умолчанию');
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
    assertSame('content', bkCategory('scheduled/3.json'));
    assertSame('users', bkCategory('users/1.json'));
    assertSame('users', bkCategory('roles/1.json'));
    assertSame('settings', bkCategory('settings/mail.json'));
    assertSame('revisions', bkCategory('revisions/post_1_1/x.md'));
    assertSame('trash', bkCategory('trash/post_1_1/body.md'));
    // Иконки реакций — своя категория, а не «Вложения».
    assertSame('reactions', bkCategory('reactions/1.png'));
    assertSame('reactions', bkCategory('reactions/42.webp'));
    assertSame('attachments', bkCategory('attachments/files/aa/probe.bin'));
    assertSame(null, bkCategory('reactions/1.png.lock'));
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
    // Legacy-структура (этап 3A перевёл её в БД) всё ещё распознаётся.
    assertSame('content', bkCategory('categories.json'));
    assertSame('content', bkCategory('sections.json'));
    // Живая БД и её служебные файлы не копируются в обход — только VACUUM-снапшот.
    assertSame(null, bkCategory('database.sqlite'));
    assertSame(null, bkCategory('database.sqlite-wal'));
    assertSame(null, bkCategory('database.sqlite-shm'));
    assertSame(null, bkCategory('database.backup-abc123.sqlite'));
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
        Files::put('trash/post_9_9/body.md', 'удалённое');
        Files::put('cache/test.ser', 'кэш');
        Settings::saveBackup([
            'enabled' => true, 'keep' => 7, 'period_hours' => 24,
            'include' => ['content' => true, 'users' => true, 'settings' => true, 'revisions' => true,
                          'trash' => false, 'moderation' => true, 'reports' => true, 'service' => false],
        ]);
        $r = Backup::runNow();
        assertTrue($r['ok'], 'runNow успешен: ' . ($r['error'] ?? ''));
        $phar = new PharData($r['file']);
        $names = [];
        $iter = new RecursiveIteratorIterator($phar);
        foreach ($iter as $f) $names[] = $iter->getSubPathname();
        $has = static function (string $prefix) use ($names): bool {
            foreach ($names as $n) if (str_starts_with($n, $prefix)) return true;
            return false;
        };
        // Темы, сообщения и ревизии (этапы 3C-1/3C-2/3C-3) живут в БД — контент
        // проверяем внутри консистентного снапшота, а не по файловым журналам.
        $tmp = STORAGE_PATH . '/bk-check.sqlite';
        file_put_contents($tmp, $phar['database.sqlite']->getContent());
        $snap = new PDO('sqlite:' . $tmp);
        assertSame(1, (int)$snap->query('SELECT COUNT(*) FROM topics')->fetchColumn(), 'тема в снапшоте БД');
        assertSame(1, (int)$snap->query('SELECT COUNT(*) FROM posts')->fetchColumn(), 'сообщение в снапшоте БД');
        assertSame(1, (int)$snap->query('SELECT COUNT(*) FROM post_revisions')->fetchColumn(), 'ревизия в снапшоте БД');
        $snap = null;
        @unlink($tmp);
        // Пользователи, настройки и структура форума — в БД, не в файлах.
        assertTrue(in_array('database.sqlite', $names, true), 'снапшот БД (пользователи, настройки, структура) в копии');
        assertFalse($has('trash/'), 'корзина исключена выбором');
        assertFalse($has('cache/'), 'кэш исключён всегда');
    } finally {
        if (!$existed) rrmdir(BASE_PATH . '/backups');
    }
});

test('бэкап: все базовые категории выключены — снапшот БД не включается', function () {
    if (!class_exists('PharData')) { echo "    (пропуск: PharData недоступен)\n"; return; }
    $existed = is_dir(BASE_PATH . '/backups');
    try {
        seedForum();
        // Снапшот БД неделим: после 5E-3c ВСЕ категории базовые (метаданные
        // вложений, корзина, лог и жалобы тоже в БД) — чтобы исключить снапшот,
        // надо выключить их все.
        Settings::saveBackup([
            'enabled' => true, 'keep' => 7, 'period_hours' => 24,
            'include' => ['content' => false, 'settings' => false, 'users' => false, 'revisions' => false,
                          'attachments' => false, 'reactions' => false, 'trash' => false, 'moderation' => false,
                          'reports' => false, 'service' => false],
        ]);
        $r = Backup::runNow();
        assertTrue($r['ok'], 'runNow успешен: ' . ($r['error'] ?? ''));
        $phar = new PharData($r['file']);
        $names = [];
        $iter = new RecursiveIteratorIterator($phar);
        foreach ($iter as $f) $names[] = $iter->getSubPathname();
        assertFalse(in_array('database.sqlite', $names, true), 'БД исключена вместе с базовыми категориями');
    } finally {
        if (!$existed) rrmdir(BASE_PATH . '/backups');
    }
});

test('бэкап: users включён, settings выключен — снапшот БД всё равно нужен', function () {
    if (!class_exists('PharData')) { echo "    (пропуск: PharData недоступен)\n"; return; }
    $existed = is_dir(BASE_PATH . '/backups');
    try {
        seedForum();
        Settings::saveBackup([
            'enabled' => true, 'keep' => 7, 'period_hours' => 24,
            'include' => ['content' => true, 'settings' => false, 'users' => true],
        ]);
        $r = Backup::runNow();
        assertTrue($r['ok'], 'runNow успешен: ' . ($r['error'] ?? ''));
        $phar = new PharData($r['file']);
        $names = [];
        foreach (new RecursiveIteratorIterator($phar) as $f) $names[] = $phar->getSubPathname();
        assertTrue(in_array('database.sqlite', $names, true), 'пользователи в БД — снапшот обязателен');
    } finally {
        if (!$existed) rrmdir(BASE_PATH . '/backups');
    }
});

test('бэкап: вложения включены одни — снапшот БД нужен (метаданные в БД)', function () {
    if (!class_exists('PharData')) { echo "    (пропуск: PharData недоступен)\n"; return; }
    $existed = is_dir(BASE_PATH . '/backups');
    try {
        seedForum();
        Settings::saveBackup([
            'enabled' => true, 'keep' => 7, 'period_hours' => 24,
            'include' => ['attachments' => true, 'reactions' => false, 'content' => false, 'settings' => false,
                          'users' => false, 'revisions' => false, 'trash' => false, 'moderation' => false,
                          'reports' => false, 'service' => false],
        ]);
        $r = Backup::runNow();
        assertTrue($r['ok'], 'runNow успешен: ' . ($r['error'] ?? ''));
        $phar = new PharData($r['file']);
        $names = [];
        foreach (new RecursiveIteratorIterator($phar) as $f) $names[] = $phar->getSubPathname();
        assertTrue(in_array('database.sqlite', $names, true), 'метаданные вложений в БД — снапшот обязателен');
    } finally {
        if (!$existed) rrmdir(BASE_PATH . '/backups');
    }
});

test('бэкап: иконки реакций включаются и исключаются своей категорией', function () {
    if (!class_exists('PharData')) { echo "    (пропуск: PharData недоступен)\n"; return; }
    $existed = is_dir(BASE_PATH . '/backups');
    try {
        seedForum();
        Files::put('reactions/1.png', 'icon');
        Files::put('attachments/files/aa/probe.bin', 'blob');

        // Включены только реакции: иконки в копии, вложений нет.
        Settings::saveBackup([
            'enabled' => true, 'keep' => 7, 'period_hours' => 24,
            'include' => ['reactions' => true, 'attachments' => false, 'content' => false, 'settings' => false,
                          'users' => false, 'revisions' => false, 'trash' => false, 'moderation' => false,
                          'reports' => false, 'service' => false],
        ]);
        $r = Backup::runNow();
        assertTrue($r['ok'], 'runNow успешен: ' . ($r['error'] ?? ''));
        $names = bkNames($r['file']);
        assertTrue(in_array('reactions/1.png', $names, true), 'иконка реакции в копии');
        assertFalse(bkHas($names, 'attachments/'), 'вложения исключены своей категорией');
        assertTrue(in_array('database.sqlite', $names, true), 'таблицы реакций в БД — снапшот обязателен');

        // Наоборот: вложения включены, реакции выключены.
        Settings::saveBackup([
            'enabled' => true, 'keep' => 7, 'period_hours' => 24,
            'include' => ['reactions' => false, 'attachments' => true, 'content' => false, 'settings' => false,
                          'users' => false, 'revisions' => false, 'trash' => false, 'moderation' => false,
                          'reports' => false, 'service' => false],
        ]);
        $r2 = Backup::runNow();
        assertTrue($r2['ok'], 'runNow успешен: ' . ($r2['error'] ?? ''));
        $names2 = bkNames($r2['file']);
        assertFalse(bkHas($names2, 'reactions/'), 'иконки исключены своей категорией');
        assertTrue(bkHas($names2, 'attachments/'), 'вложения на месте');
    } finally {
        if (!$existed) rrmdir(BASE_PATH . '/backups');
    }
});