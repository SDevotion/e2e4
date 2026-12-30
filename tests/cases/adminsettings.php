<?php
declare(strict_types=1);

use App\Core\Auth;
use App\Core\Files;
use App\Core\Gate;
use App\Core\Session;
use App\Models\ModerationLog;
use App\Models\Role;
use App\Models\Settings;
use App\Models\User;

/**
 * Границы админ-форм «Реакции» и «Вложения» (этап 2 рефакторинга).
 *
 * Закрепляют ТЕКУЩЕЕ поведение Admin\ReactionController::update() и
 * Admin\AttachmentController::update() перед выносом общего хелпера
 * настроек: диапазоны каждого поля, межполевое правило, отказ без записи,
 * flashOld и содержимое лога модерации.
 *
 * ВАЖНО: два контроллера похожи, но НЕ одинаковы, и это зафиксировано ниже:
 *  - оба контроллера читают только POST (query в мутации не участвует);
 *  - реакции берут дефолт отсутствующего поля из ТЕКУЩИХ настроек,
 *    вложения — из КОНСТАНТ Settings::ATT_DEFAULT_*;
 *  - у вложений есть межполевое правило и вкладка (tab) в flashOld.
 * Общий хелпер обязан сохранить эти различия параметрами, а не «усреднить».
 *
 * Контроллеры завершают запрос через redirect()/abort() (exit), поэтому
 * гоняются в дочернем процессе job=authrequest; результат — flash/old/статус.
 */

function asAdmin(?array $permissions = null): array
{
    seedForum();
    Role::create('settingsadmin', 'Админ настроек', 1, $permissions ?? Gate::fullPermissions());
    Gate::flush();
    $u = User::create('settingsadmin', 'sa@example.com', 'secret123');
    User::setRole((int)$u['id'], 'settingsadmin');
    setStatic(Auth::class, 'cached', null);
    setStatic(Auth::class, 'cachedId', 0);
    setStatic(Auth::class, 'resolved', false);
    Session::start();
    $_SESSION['user_id']    = (int)$u['id'];
    $_SESSION['auth_stamp'] = (int)$u['password_changed_at'];
    return [(int)$u['id'], (int)$u['password_changed_at']];
}

/** POST админ-формы в дочернем процессе; [] — proc_open недоступен. */
function asPost(string $controller, array $post, array $spec = []): array
{
    $spec += [
        'controller' => $controller, 'action' => 'update', 'method' => 'POST',
        'session' => ['user_id' => (int)$_SESSION['user_id'], 'auth_stamp' => (int)$_SESSION['auth_stamp']],
        'post'    => $post,
    ];
    Files::put('test/authreq.json', json_encode($spec, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $runs = runChildren('authrequest', 1, 1);
    if ($runs === []) return [];
    assertChildrenOk($runs);
    $result = childResult($runs[0]);
    // Ребёнок писал в БД: per-request снапшот Settings родителя устарел.
    // Без сброса чтение вернёт прежние значения, и проверка «ничего не
    // сохранилось» станет ложно-зелёной (сравнение кэша с самим собой).
    resetLocalSnapshots();
    return $result;
}

/** Полный валидный набор полей формы реакций (значения — строки, как в HTTP). */
function asReactionForm(array $override = []): array
{
    $s = Settings::reactions();
    return array_merge([
        'enabled'           => $s['enabled'] ? '1' : '0',
        'allow_self'        => $s['allow_self'] ? '1' : '0',
        'max_file_kb'       => (string)$s['max_file_kb'],
        'max_width'         => (string)$s['max_width'],
        'max_height'        => (string)$s['max_height'],
        'formats'           => $s['formats'],
        'personal_limit'    => (string)$s['personal_limit'],
        'max_per_post'      => (string)$s['max_per_post'],
        'personal_quota_kb' => (string)$s['personal_quota_kb'],
    ], $override);
}

/** Полный валидный набор полей формы вложений. */
function asAttachmentForm(array $override = []): array
{
    $s = Settings::attachments();
    return array_merge([
        'enabled'          => $s['enabled'] ? '1' : '0',
        'max_file_mb'      => (string)$s['max_file_mb'],
        'max_total_mb'     => (string)$s['max_total_mb'],
        'max_files'        => (string)$s['max_files'],
        'extensions'       => implode(', ', $s['extensions']),
        'thumbs'           => $s['thumbs'] ? '1' : '0',
        'thumb_width'      => (string)$s['thumb_width'],
        'thumb_height'     => (string)$s['thumb_height'],
        'image_max_width'  => (string)$s['image_max_width'],
        'image_max_height' => (string)$s['image_max_height'],
        'resize_width'     => (string)$s['resize_width'],
        'resize_height'    => (string)$s['resize_height'],
        'dedup_probe'      => $s['dedup_probe'] ? '1' : '0',
    ], $override);
}

// ---------- Реакции ----------

test('админ-реакции: валидная форма сохраняется и попадает в лог модерации', function () {
    asAdmin();
    $r = asPost('adminreactions', asReactionForm([
        'enabled' => '0', 'max_file_kb' => '512', 'personal_limit' => '20',
        'formats' => ['png', 'gif'],
    ]));
    if ($r === []) return;

    assertTrue(in_array('Настройки реакций сохранены.', $r['flash']['success'] ?? [], true));
    $s = Settings::reactions();
    assertFalse($s['enabled']);
    assertSame(512, $s['max_file_kb']);
    assertSame(20, $s['personal_limit']);
    assertSame(['png', 'gif'], $s['formats'], 'форматы в порядке реестра');

    $log = ModerationLog::last('reaction.settings');
    assertTrue($log !== null, 'запись в логе есть');
    assertTrue(str_contains($log['details'], 'реакции включены: да → нет'), 'изменение тумблера описано');
    assertTrue(str_contains($log['details'], 'размер файла, КБ'), 'изменение лимита описано');
});

test('админ-реакции: сохранение без изменений отмечено в логе отдельно', function () {
    asAdmin();
    $r = asPost('adminreactions', asReactionForm());
    if ($r === []) return;
    $log = ModerationLog::last('reaction.settings');
    assertSame('Настройки реакций сохранены без изменений', $log['details']);
});

test('админ-реакции: границы каждого числового поля отклоняются без записи', function () {
    asAdmin();
    $before = Settings::reactions();
    $cases = [
        ['max_file_kb', (string)(Settings::REACT_MIN_KB - 1), 'Размер файла: укажите число КБ от '],
        ['max_file_kb', (string)(Settings::REACT_MAX_KB + 1), 'Размер файла: укажите число КБ от '],
        ['max_width', (string)(Settings::REACT_DIM_MIN - 1), 'Максимальная ширина: укажите число пикселей от '],
        ['max_height', (string)(Settings::REACT_DIM_MAX + 1), 'Максимальная высота: укажите число пикселей от '],
        ['personal_limit', (string)(Settings::REACT_PERSONAL_MAX + 1), 'Личные реакции: укажите число от '],
        ['max_per_post', (string)(Settings::REACT_PER_POST_MAX + 1), 'Реакций на сообщение: укажите число от '],
        ['personal_quota_kb', (string)(Settings::REACT_QUOTA_MAX + 1), 'Квота личных реакций: укажите число КБ от '],
    ];
    foreach ($cases as [$field, $value, $prefix]) {
        $r = asPost('adminreactions', asReactionForm([$field => $value]));
        if ($r === []) return;
        $errors = $r['flash']['error'] ?? [];
        assertTrue($errors !== [], 'нет ошибки для ' . $field . '=' . $value);
        assertTrue(str_starts_with($errors[0], $prefix), 'не та ошибка для ' . $field . ': ' . $errors[0]);
        assertSame($before, Settings::reactions(), 'настройки не должны измениться (' . $field . ')');
        assertSame('reactions', $r['old']['form'] ?? '', 'flashOld помечен формой реакций');
        assertSame($value, (string)($r['old'][$field] ?? ''), 'введённое значение возвращено в форму');
    }
    assertSame(null, ModerationLog::last('reaction.settings'), 'отказ не пишется в лог');
});

test('админ-реакции: пустой набор форматов — ошибка, форматы в old строкой', function () {
    asAdmin();
    $before = Settings::reactions();
    $r = asPost('adminreactions', asReactionForm(['formats' => []]));
    if ($r === []) return;
    assertTrue(in_array('Отметьте хотя бы один разрешённый формат изображения.', $r['flash']['error'] ?? [], true));
    assertSame($before, Settings::reactions());
    assertSame('', $r['old']['formats'], 'пустой список formats уходит в old пустой строкой');
});

test('админ-реакции: значения из query не участвуют (Request::post)', function () {
    asAdmin();
    Settings::saveReactions(array_merge(Settings::reactions(), ['enabled' => false]));
    $form = asReactionForm(['enabled' => '0']);
    unset($form['max_file_kb']);
    $r = asPost('adminreactions', $form, ['get' => ['enabled' => '1', 'max_file_kb' => '2048']]);
    if ($r === []) return;
    $s = Settings::reactions();
    assertFalse($s['enabled'], 'query не включает реакции ссылкой');
    assertSame(256, $s['max_file_kb'], 'query не задаёт лимит — взят дефолт текущих настроек');
});

test('админ-реакции: отсутствующее поле берётся из ТЕКУЩИХ настроек', function () {
    asAdmin();
    Settings::saveReactions(array_merge(Settings::reactions(), ['max_file_kb' => 777, 'personal_limit' => 42]));
    $form = asReactionForm();
    unset($form['max_file_kb'], $form['personal_limit']);
    $r = asPost('adminreactions', $form);
    if ($r === []) return;
    $s = Settings::reactions();
    assertSame(777, $s['max_file_kb'], 'дефолт поля — текущее значение, не константа');
    assertSame(42, $s['personal_limit']);
});

test('админ-реакции: без права admin.content — 403', function () {
    asAdmin(['admin.access' => true]);
    $r = asPost('adminreactions', asReactionForm(['enabled' => '0']));
    if ($r === []) return;
    assertSame(403, $r['status']);
    assertTrue(Settings::reactions()['enabled'], 'настройки не тронуты');
});

// ---------- Вложения ----------

test('админ-вложения: валидная форма сохраняется и попадает в лог модерации', function () {
    asAdmin();
    $r = asPost('adminattachments', asAttachmentForm([
        'max_file_mb' => '7', 'max_total_mb' => '30', 'extensions' => 'jpg, png, pdf',
    ]));
    if ($r === []) return;
    assertTrue(in_array('Настройки вложений сохранены.', $r['flash']['success'] ?? [], true));
    $s = Settings::attachments();
    assertSame(7, $s['max_file_mb']);
    assertSame(30, $s['max_total_mb']);
    assertSame(['jpg', 'png', 'pdf'], $s['extensions']);

    $log = ModerationLog::last('attachment.settings');
    assertTrue($log !== null);
    assertTrue(str_contains($log['details'], 'размер одного файла, МБ'), 'поле описано в логе');
    assertTrue(str_contains($log['details'], 'разрешённые форматы'));
});

test('админ-вложения: границы числовых полей отклоняются без записи', function () {
    asAdmin();
    $before = Settings::attachments();
    $cases = [
        ['max_file_mb', (string)(Settings::ATT_MIN_FILE_MB - 1), 'Размер одного файла: укажите число МБ от '],
        ['max_file_mb', (string)(Settings::ATT_MAX_FILE_MB + 1), 'Размер одного файла: укажите число МБ от '],
        ['max_total_mb', (string)(Settings::ATT_MAX_TOTAL_MB + 1), 'Суммарный размер: укажите число МБ от '],
        ['max_files', (string)(Settings::ATT_MAX_FILES + 1), 'Количество файлов: укажите число от '],
        ['thumb_width', (string)(Settings::ATT_DIM_MIN - 1), 'Ширина миниатюры: укажите число пикселей от '],
        ['image_max_height', (string)(Settings::ATT_DIM_MAX + 1), 'Максимальная высота изображения: укажите число пикселей от '],
        ['resize_width', (string)(Settings::ATT_DIM_MAX + 1), 'Ширина уменьшения: укажите число пикселей от '],
    ];
    foreach ($cases as [$field, $value, $prefix]) {
        $r = asPost('adminattachments', asAttachmentForm([$field => $value]));
        if ($r === []) return;
        $errors = $r['flash']['error'] ?? [];
        assertTrue($errors !== [], 'нет ошибки для ' . $field . '=' . $value);
        assertTrue(str_starts_with($errors[0], $prefix), 'не та ошибка для ' . $field . ': ' . $errors[0]);
        assertSame($before, Settings::attachments(), 'настройки не должны измениться (' . $field . ')');
        assertSame('attachments', $r['old']['form'] ?? '');
        assertSame('main', $r['old']['tab'] ?? '', 'вкладка возвращается в форму');
    }
    assertSame(null, ModerationLog::last('attachment.settings'));
});

test('админ-вложения: суммарный размер не меньше размера одного файла', function () {
    asAdmin();
    $before = Settings::attachments();
    $r = asPost('adminattachments', asAttachmentForm(['max_file_mb' => '40', 'max_total_mb' => '10']));
    if ($r === []) return;
    assertTrue(in_array('Суммарный размер не может быть меньше размера одного файла.', $r['flash']['error'] ?? [], true));
    assertSame($before, Settings::attachments());

    // Правило проверяется только для суммарного в допустимом диапазоне:
    // при значении ниже минимума сообщения о диапазоне достаточно.
    $r2 = asPost('adminattachments', asAttachmentForm(['max_file_mb' => '40', 'max_total_mb' => '0']));
    $errors2 = $r2['flash']['error'] ?? [];
    assertTrue(in_array('Суммарный размер: укажите число МБ от ' . Settings::ATT_MIN_FILE_MB . ' до ' . Settings::ATT_MAX_TOTAL_MB . '.', $errors2, true));
    assertFalse(in_array('Суммарный размер не может быть меньше размера одного файла.', $errors2, true),
        'межполевое правило не дублирует ошибку диапазона');
});

test('админ-вложения: пустой список форматов — ошибка, extensions в old строкой', function () {
    asAdmin();
    $r = asPost('adminattachments', asAttachmentForm(['extensions' => 'php, svg, js']));
    if ($r === []) return;
    assertTrue(in_array('Укажите хотя бы один разрешённый формат (например: jpg, png, pdf, zip).', $r['flash']['error'] ?? [], true));
    assertSame('', $r['old']['extensions'], 'запрещённые расширения отброшены нормализатором');
});

test('админ-вложения: отсутствующее поле берётся из КОНСТАНТ, а не из текущих настроек', function () {
    asAdmin();
    Settings::saveAttachments(array_merge(Settings::attachments(), ['max_file_mb' => 10, 'max_files' => 9]));
    $form = asAttachmentForm();
    unset($form['max_file_mb'], $form['max_files']);
    $r = asPost('adminattachments', $form);
    if ($r === []) return;
    $s = Settings::attachments();
    assertSame(Settings::ATT_DEFAULT_MAX_FILE_MB, $s['max_file_mb'], 'дефолт поля — константа (отличие от реакций)');
    assertSame(Settings::ATT_DEFAULT_MAX_FILES, $s['max_files']);
});

test('админ-вложения: dedup_probe без поля сохраняет текущее значение', function () {
    asAdmin();
    Settings::saveAttachments(array_merge(Settings::attachments(), ['dedup_probe' => false]));
    $form = asAttachmentForm();
    unset($form['dedup_probe']);
    $r = asPost('adminattachments', $form);
    if ($r === []) return;
    assertFalse(Settings::attachments()['dedup_probe'], 'старая форма без поля не включает пробник');
});

test('админ-вложения: query не задаёт значения мутации; вкладка tab — GET-чтение', function () {
    asAdmin();
    $form = asAttachmentForm();
    unset($form['max_files']);
    $r = asPost('adminattachments', $form, ['get' => ['max_files' => '12', 'tab' => 'images']]);
    if ($r === []) return;
    assertSame(Settings::ATT_DEFAULT_MAX_FILES, Settings::attachments()['max_files'],
        'query не задаёт лимит — дефолт из константы, как у прочих отсутствующих полей');

    $bad = asPost('adminattachments', asAttachmentForm(['max_files' => '999']), ['get' => ['tab' => 'images']]);
    assertTrue(($bad['flash']['error'] ?? []) !== []);
    assertSame('images', $bad['old']['tab'], 'вкладка — состояние вида (GET), возвращается в форму');
});

test('админ-вложения: без права admin.content — 403', function () {
    asAdmin(['admin.access' => true]);
    $before = Settings::attachments();
    $r = asPost('adminattachments', asAttachmentForm(['max_file_mb' => '9']));
    if ($r === []) return;
    assertSame(403, $r['status']);
    assertSame($before, Settings::attachments());
});