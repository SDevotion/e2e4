<?php
declare(strict_types=1);

use App\Core\Files;
use App\Core\Gate;
use App\Models\ModerationLog;
use App\Models\Reaction;
use App\Models\Role;
use App\Models\Settings;
use App\Models\User;

/**
 * Формы реакции: четыре экшена (создание/правка у пользователя и в админке).
 *
 * Характеризационные тесты этапа B.2b: закрепляют порядок ошибок, содержимое
 * flashOld, адреса возврата, записи лога модерации и РАЗЛИЧИЯ площадок —
 * у пользователя есть троттлинг и лимит личных реакций, у админки их нет.
 * До этого ветки проверялись только косвенно (модель отдельно, настройки
 * отдельно), а сами потоки форм не были покрыты вовсе.
 *
 * Контроллеры завершают запрос через redirect()/abort() (exit), поэтому
 * гоняются в дочернем процессе job=authrequest; адрес возврата снимает
 * рекордер tests/redirect-shim.php (Location в CLI не наблюдаем).
 *
 * Успешная загрузка в CLI недостижима: is_uploaded_file() всегда false.
 * Спецификация может положить байты файла (files) и включить подмену
 * (fake_uploads → tests/upload-shim.php) — она срабатывает только для
 * тестовых путей и только в ребёнке; продакшн-код не меняется.
 */

/** PNG заданного размера; $noise — несжимаемая картинка (для проверки квоты). */
function rfPng(int $side = 8, bool $noise = false): string
{
    $im = imagecreatetruecolor($side, $side);
    if ($noise) {
        for ($x = 0; $x < $side; $x++) {
            for ($y = 0; $y < $side; $y++) {
                imagesetpixel($im, $x, $y, imagecolorallocate($im, random_int(0, 255), random_int(0, 255), random_int(0, 255)));
            }
        }
    } else {
        imagefill($im, 0, 0, imagecolorallocate($im, 10, 20, 30));
    }
    ob_start();
    imagepng($im);
    $data = (string)ob_get_clean();
    imagedestroy($im);
    return $data;
}

/** Пользователь с ролью под нужные права; возвращает пару для сессии. */
function rfLogin(array $permissions): array
{
    seedForum();
    Role::create('rfrole', 'Роль формы', 1, $permissions);
    Gate::flush();
    $u = User::create('rfuser', 'rf@example.com', 'secret123');
    User::setRole((int)$u['id'], 'rfrole');
    return ['user_id' => (int)$u['id'], 'auth_stamp' => (int)$u['password_changed_at']];
}

function rfMember(): array
{
    return rfLogin(['reaction.personal' => true]);
}

function rfAdmin(): array
{
    return rfLogin(['admin.access' => true, 'admin.content' => true]);
}

/** POST формы в дочернем процессе; [] — proc_open недоступен. */
function rfCall(string $controller, string $action, array $session, array $post, array $spec = []): array
{
    $spec += [
        'controller' => $controller, 'action' => $action, 'method' => 'POST',
        'session' => $session, 'post' => $post,
    ];
    Files::put('test/authreq.json', json_encode($spec, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $runs = runChildren('authrequest', 1, 1);
    if ($runs === []) return [];
    assertChildrenOk($runs);
    $result = childResult($runs[0]);
    // Ребёнок писал в БД: per-request снапшоты родителя устарели.
    resetLocalSnapshots();
    return $result;
}

/** Адрес возврата (или null, если редиректа не было) — из рекордера redirect(). */
function rfLocation(array $result): ?string
{
    return $result['redirect'] ?? null;
}

/** Спецификация с файлом-картинкой и включённой подменой is_uploaded_file. */
function rfWithFile(string $png, string $name = 'icon.png'): array
{
    return [
        'fake_uploads' => true,
        'files' => ['file' => ['name' => $name, 'data_b64' => base64_encode($png)]],
    ];
}

function rfUp(int $size = 3, string $raw = 'abc'): array
{
    return ['ext' => 'png', 'size' => $size, 'width' => 1, 'height' => 1, 'raw' => $raw];
}

// ---------- Пользователь: создание ----------

test('форма реакции: создание — успех, сообщение и возврат к списку', function () {
    $s = rfMember();
    $r = rfCall('reaction', 'store', $s, ['title' => 'Лайк', 'is_public' => '1'], rfWithFile(rfPng()));
    if ($r === []) return;

    assertSame(['Реакция создана.'], $r['flash']['success'] ?? []);
    assertSame([], $r['flash']['error'] ?? []);
    assertSame([], $r['old'], 'успех не оставляет старых значений');
    assertSame('/reactions', rfLocation($r));

    $rows = Reaction::personalFor($s['user_id']);
    assertSame(1, count($rows));
    assertSame('Лайк', $rows[0]['title']);
    assertTrue($rows[0]['is_public'], 'флаг публичности из формы');
    assertSame(0, $rows[0]['position'], 'личная реакция создаётся с нулевой позицией');
    assertSame(null, ModerationLog::last('reaction.create'), 'личное создание в лог модерации не пишется');
});

test('форма реакции: создание без файла — ошибка выбора и возврат введённого', function () {
    $s = rfMember();
    $r = rfCall('reaction', 'store', $s, ['title' => 'Лайк', 'is_public' => '1']);
    if ($r === []) return;

    assertSame(['Выберите изображение реакции.'], $r['flash']['error'] ?? []);
    assertSame('/reactions/new', rfLocation($r));
    assertSame('reaction', $r['old']['form'] ?? '');
    assertSame('Лайк', $r['old']['title'] ?? '');
    assertSame('1', $r['old']['is_public'] ?? '');
    assertSame([], Reaction::personalFor($s['user_id']), 'ничего не создано');
});

test('форма реакции: порядок ошибок — название, затем лимит, затем файл', function () {
    $settings = Settings::reactions();
    $settings['personal_limit'] = 0;
    Settings::saveReactions($settings);
    $s = rfMember();

    $r = rfCall('reaction', 'store', $s, ['title' => 'А']);
    if ($r === []) return;
    assertSame([
        'Название: от ' . Reaction::TITLE_MIN . ' до ' . Reaction::TITLE_MAX . ' символов.',
        'Достигнут лимит личных реакций: 0.',
        'Выберите изображение реакции.',
    ], $r['flash']['error'] ?? [], 'порядок ошибок зафиксирован');
    assertSame('0', $r['old']['is_public'] ?? '', 'снятый чекбокс возвращается как 0');
});

test('форма реакции: недопустимая кодировка названия идёт раньше ошибки длины', function () {
    $s = rfMember();
    $r = rfCall('reaction', 'store', $s, ['title' => "Лай\x01к"]);
    if ($r === []) return;

    $errors = $r['flash']['error'] ?? [];
    assertSame('Текст содержит недопустимые символы: ожидается корректный UTF-8 без управляющих символов.', $errors[0] ?? '');
    assertSame('Название: от ' . Reaction::TITLE_MIN . ' до ' . Reaction::TITLE_MAX . ' символов.', $errors[1] ?? '',
        'отклонённое поле становится пустым — следом ошибка длины');
    assertSame('', $r['old']['title'] ?? '', 'отклонённый текст в форму не возвращается');
});

test('форма реакции: достигнутый лимит личных отклоняет создание', function () {
    $settings = Settings::reactions();
    $settings['personal_limit'] = 1;
    Settings::saveReactions($settings);
    $s = rfMember();
    Reaction::create('Первая', $s['user_id'], true, 0, rfUp());

    $r = rfCall('reaction', 'store', $s, ['title' => 'Вторая'], rfWithFile(rfPng()));
    if ($r === []) return;
    assertSame(['Достигнут лимит личных реакций: 1.'], $r['flash']['error'] ?? []);
    assertSame('/reactions/new', rfLocation($r));
    assertSame(1, count(Reaction::personalFor($s['user_id'])));
});

test('форма реакции: троттлинг создания — JSON 429 для запроса из модалки', function () {
    $s = rfMember();
    $r = rfCall('reaction', 'store', $s, ['title' => 'Лайк'], [
        'ajax' => true,
        'throttle' => [['action' => 'reaction.create', 'limit' => 10, 'window' => 300, 'id' => (string)$s['user_id'], 'n' => 10]],
    ] + rfWithFile(rfPng()));
    if ($r === []) return;
    assertSame(429, $r['status']);
    assertSame([], Reaction::personalFor($s['user_id']), 'до создания дело не дошло');
});

test('форма реакции: выключенные реакции — сообщение и возврат на главную', function () {
    $settings = Settings::reactions();
    $settings['enabled'] = false;
    Settings::saveReactions($settings);
    $s = rfMember();

    $r = rfCall('reaction', 'store', $s, ['title' => 'Лайк'], rfWithFile(rfPng()));
    if ($r === []) return;
    assertSame(['Реакции отключены администратором.'], $r['flash']['error'] ?? []);
    assertSame('/', rfLocation($r));
});

test('форма реакции: отказ сохранения — только ошибка, без возврата значений', function () {
    $settings = Settings::reactions();
    $settings['personal_quota_kb'] = 1; // 1024 байта
    Settings::saveReactions($settings);
    $s = rfMember();

    // Картинка проходит валидацию (64px < 128, вес < 256 КБ), но не влезает в квоту.
    $r = rfCall('reaction', 'store', $s, ['title' => 'Тяжёлая'], rfWithFile(rfPng(64, true)));
    if ($r === []) return;
    $errors = $r['flash']['error'] ?? [];
    assertSame(1, count($errors));
    assertTrue(str_contains($errors[0], 'квота'), 'сообщение модели о квоте');
    assertSame([], $r['old'], 'отказ СОХРАНЕНИЯ не возвращает значения в форму (отличие от отказа валидации)');
    assertSame('/reactions/new', rfLocation($r));
    assertSame([], Reaction::personalFor($s['user_id']));
});

// ---------- Пользователь: правка ----------

test('форма реакции: правка без файла — успех и возврат к списку', function () {
    $s = rfMember();
    $id = (int)Reaction::create('Старое', $s['user_id'], true, 0, rfUp())['id'];

    // id приходит аргументом маршрута, а не полем формы.
    $r = rfCall('reaction', 'update', $s, ['title' => 'Новое'], ['args' => [(string)$id]]);
    if ($r === []) return;
    assertSame(['Реакция обновлена.'], $r['flash']['success'] ?? []);
    assertSame('/reactions', rfLocation($r));
    assertSame([], $r['old']);
    $after = Reaction::find($id);
    assertSame('Новое', $after['title']);
    assertFalse($after['is_public'], 'снятый чекбокс выключает публичность');
});

test('форма реакции: правка с ошибкой названия возвращает форму правки', function () {
    $s = rfMember();
    $id = (int)Reaction::create('Старое', $s['user_id'], true, 0, rfUp())['id'];

    $r = rfCall('reaction', 'update', $s, ['title' => 'А', 'is_public' => '1'], ['args' => [(string)$id]]);
    if ($r === []) return;
    assertSame(['Название: от ' . Reaction::TITLE_MIN . ' до ' . Reaction::TITLE_MAX . ' символов.'], $r['flash']['error'] ?? []);
    assertSame('/reactions/' . $id . '/edit', rfLocation($r));
    assertSame('reaction', $r['old']['form'] ?? '');
    assertSame('А', $r['old']['title'] ?? '');
    assertSame('1', $r['old']['is_public'] ?? '');
    assertSame('Старое', Reaction::find($id)['title'], 'записи не было');
});

test('форма реакции: чужая личная — 403, глобальная и несуществующая — 404', function () {
    $s = rfMember();
    $other = User::create('other', 'other@example.com', 'secret123');
    $foreign = (int)Reaction::create('Чужая', (int)$other['id'], true, 0, rfUp())['id'];
    $global  = (int)Reaction::create('Каталог', 0, true, 1, rfUp())['id'];

    $a = rfCall('reaction', 'update', $s, ['title' => 'Новое'], ['args' => [(string)$foreign]]);
    if ($a === []) return;
    assertSame(403, $a['status']);

    $b = rfCall('reaction', 'update', $s, ['title' => 'Новое'], ['args' => [(string)$global]]);
    assertSame(404, $b['status'], 'глобальная реакция не правится личной формой');

    $c = rfCall('reaction', 'update', $s, ['title' => 'Новое'], ['args' => ['999999']]);
    assertSame(404, $c['status']);
});

test('форма реакции: без права reaction.personal — 403', function () {
    $s = rfLogin(['reaction.use' => true]);
    $r = rfCall('reaction', 'store', $s, ['title' => 'Лайк'], rfWithFile(rfPng()));
    if ($r === []) return;
    assertSame(403, $r['status']);
});

// ---------- Админка: каталог ----------

test('админ-форма: создание в каталог — лог модерации и возврат в раздел', function () {
    $s = rfAdmin();
    $r = rfCall('adminreactions', 'store', $s, ['title' => 'Иконка', 'position' => '7'], rfWithFile(rfPng()));
    if ($r === []) return;

    assertSame(['Реакция добавлена.'], $r['flash']['success'] ?? []);
    assertSame('/admin/reactions', rfLocation($r));
    assertSame([], $r['old']);

    $catalog = Reaction::catalog();
    assertSame(1, count($catalog));
    assertSame('Иконка', $catalog[0]['title']);
    assertSame(7, $catalog[0]['position']);
    assertSame(0, $catalog[0]['owner_id'], 'каталог глобальный');
    assertTrue($catalog[0]['is_public'], 'каталог всегда публичный');

    $log = ModerationLog::last('reaction.create');
    assertTrue($log !== null);
    assertSame('Реакция «Иконка» добавлена в каталог', $log['details']);
    assertSame($catalog[0]['id'], $log['context']['reaction_id'] ?? 0);
    assertSame('png', $log['context']['ext'] ?? '');
    assertTrue(($log['context']['size'] ?? 0) > 0);
});

test('админ-форма: позиция зажимается в 0…1000 и в записи, и в возврате формы', function () {
    $s = rfAdmin();
    $ok = rfCall('adminreactions', 'store', $s, ['title' => 'Много', 'position' => '5000'], rfWithFile(rfPng()));
    if ($ok === []) return;
    assertSame(1000, Reaction::catalog()[0]['position'], 'верхняя граница');

    $bad = rfCall('adminreactions', 'store', $s, ['title' => 'Без файла', 'position' => '9999']);
    assertSame(1000, $bad['old']['position'] ?? null, 'в форму возвращается уже зажатая позиция');
    assertSame('reaction_new', $bad['old']['form'] ?? '');
    assertSame(['Выберите изображение реакции.'], $bad['flash']['error'] ?? []);
    assertSame('/admin/reactions', rfLocation($bad));

    $neg = rfCall('adminreactions', 'store', $s, ['title' => 'Минус', 'position' => '-3'], rfWithFile(rfPng()));
    // Каталог отсортирован по позиции, поэтому ищем строку по названию, а не по порядку.
    $byTitle = array_column(Reaction::catalog(), 'position', 'title');
    assertSame(0, $byTitle['Минус'] ?? null, 'нижняя граница');
});

test('админ-форма: нет троттлинга и лимита личных — отличие от площадки пользователя', function () {
    $settings = Settings::reactions();
    $settings['personal_limit'] = 0;
    Settings::saveReactions($settings);
    $s = rfAdmin();

    $r = rfCall('adminreactions', 'store', $s, ['title' => 'Каталог'], [
        'throttle' => [['action' => 'reaction.create', 'limit' => 10, 'window' => 300, 'id' => (string)$s['user_id'], 'n' => 50]],
    ] + rfWithFile(rfPng()));
    if ($r === []) return;
    assertSame(['Реакция добавлена.'], $r['flash']['success'] ?? [], 'админку лимиты личных и троттлинг не касаются');
    assertSame(1, count(Reaction::catalog()));
});

test('админ-форма: правка без файла — лог без пометки о замене и возврат в каталог', function () {
    $s = rfAdmin();
    $id = (int)Reaction::create('Старое', 0, true, 4, rfUp())['id'];

    $r = rfCall('adminreactions', 'updateRow', $s, ['title' => 'Новое'], ['args' => [(string)$id]]);
    if ($r === []) return;
    assertSame(['Реакция обновлена.'], $r['flash']['success'] ?? []);
    assertSame('/admin/reactions', rfLocation($r));

    $after = Reaction::find($id);
    assertSame('Новое', $after['title']);
    assertSame(4, $after['position'], 'без поля позиции остаётся прежняя');
    assertFalse($after['is_visible'], 'снятый чекбокс скрывает реакцию');

    $log = ModerationLog::last('reaction.update');
    assertSame('Реакция «Новое» изменена', $log['details']);
    assertSame($id, $log['context']['reaction_id'] ?? 0);
    assertSame(0, $log['context']['owner_id'] ?? -1);
});

test('админ-форма: замена файла помечается в логе модерации', function () {
    $s = rfAdmin();
    $id = (int)Reaction::create('Старое', 0, true, 1, rfUp())['id'];

    $r = rfCall('adminreactions', 'updateRow', $s,
        ['title' => 'Новое', 'is_visible' => '1', 'position' => '2'],
        ['args' => [(string)$id]] + rfWithFile(rfPng(16)));
    if ($r === []) return;
    assertSame('Реакция «Новое» изменена (заменён файл)', ModerationLog::last('reaction.update')['details']);
    $after = Reaction::find($id);
    assertTrue($after['is_visible']);
    assertSame(2, $after['position']);
    assertSame(16, $after['width'], 'файл действительно заменён');
});

test('админ-форма: правка личной реакции возвращает на вкладку личных', function () {
    $s = rfAdmin();
    $owner = User::create('owner', 'owner@example.com', 'secret123');
    $personal = (int)Reaction::create('Личная', (int)$owner['id'], true, 0, rfUp())['id'];
    $global   = (int)Reaction::create('Каталог', 0, true, 1, rfUp())['id'];

    $a = rfCall('adminreactions', 'updateRow', $s, ['title' => 'Личная 2', 'is_visible' => '1'], ['args' => [(string)$personal]]);
    if ($a === []) return;
    assertSame('/admin/reactions/personal', rfLocation($a), 'владельцев правят с вкладки личных');
    assertSame((int)$owner['id'], ModerationLog::last('reaction.update')['context']['owner_id'] ?? 0);

    // Явный return=personal уводит на вкладку и для глобальной реакции.
    $b = rfCall('adminreactions', 'updateRow', $s,
        ['title' => 'Каталог 2', 'is_visible' => '1', 'return' => 'personal'], ['args' => [(string)$global]]);
    assertSame('/admin/reactions/personal', rfLocation($b));
});

test('админ-форма: ошибка правки возвращает форму reaction_edit со всеми полями', function () {
    $s = rfAdmin();
    $id = (int)Reaction::create('Старое', 0, true, 4, rfUp())['id'];

    $r = rfCall('adminreactions', 'updateRow', $s,
        ['title' => 'А', 'position' => '9', 'is_visible' => '1'], ['args' => [(string)$id]]);
    if ($r === []) return;
    assertSame(['Название: от ' . Reaction::TITLE_MIN . ' до ' . Reaction::TITLE_MAX . ' символов.'], $r['flash']['error'] ?? []);
    assertSame('/admin/reactions/' . $id . '/edit', rfLocation($r));
    assertSame([
        'form' => 'reaction_edit', 'title' => 'А', 'position' => 9, 'is_visible' => '1',
    ], $r['old'], 'состав и типы возвращаемых полей зафиксированы');
    assertSame('Старое', Reaction::find($id)['title']);
    assertSame(null, ModerationLog::last('reaction.update'), 'отказ в лог не пишется');
});

test('админ-форма: без права admin.content — 403', function () {
    $s = rfLogin(['admin.access' => true]);
    $before = Reaction::catalog();
    $r = rfCall('adminreactions', 'store', $s, ['title' => 'Иконка'], rfWithFile(rfPng()));
    if ($r === []) return;
    assertSame(403, $r['status']);
    assertSame($before, Reaction::catalog());
});