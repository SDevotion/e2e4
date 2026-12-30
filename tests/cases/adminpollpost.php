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
 * Границы админ-форм «Опросы» и «Сообщения» (этап 2 для шага B.3).
 *
 * Сестра cases/adminsettings.php: тот же приём (форма целиком в дочернем
 * процессе), но для двух оставшихся разделов настроек. Закрепляет ТЕКУЩЕЕ
 * поведение Admin\PollController::update() и Admin\PostController::update()
 * до выноса общего хелпера: диапазоны, межполевые правила, отказ без записи,
 * flashOld и содержимое лога модерации.
 *
 * Различия, которые хелпер обязан сохранить параметрами, а не «усреднить»:
 *  - опросы пишут в лог действие content.settings (отдельного действия для
 *    опросов в реестре нет), сообщения — post.settings;
 *  - у опросов в old возвращается ИСХОДНАЯ строка durations (чтобы админ
 *    видел свой ввод), а в context лога — нормализованный массив;
 *  - у сообщений два сообщения об ошибке несут хвост «(0 — без минимума)»
 *    и «(0 — бессрочно)»;
 *  - оба раздела читают только POST (SettingsForm): query в мутации не
 *    участвует вовсе, а дефолт отсутствующего поля берётся из ТЕКУЩИХ настроек.
 */

function ppAdmin(?array $permissions = null): void
{
    seedForum();
    Role::create('ppadmin', 'Админ контента', 1, $permissions ?? Gate::fullPermissions());
    Gate::flush();
    $u = User::create('ppadmin', 'pp@example.com', 'secret123');
    User::setRole((int)$u['id'], 'ppadmin');
    setStatic(Auth::class, 'cached', null);
    setStatic(Auth::class, 'cachedId', 0);
    setStatic(Auth::class, 'resolved', false);
    Session::start();
    $_SESSION['user_id']    = (int)$u['id'];
    $_SESSION['auth_stamp'] = (int)$u['password_changed_at'];
}

/** POST формы настроек в дочернем процессе; [] — proc_open недоступен. */
function ppSend(string $controller, array $post, array $spec = []): array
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
    // Ребёнок писал в БД: снапшот Settings родителя устарел (иначе проверки
    // «ничего не сохранилось» сравнивают кэш с самим собой).
    resetLocalSnapshots();
    return $result;
}

function ppPollForm(array $override = []): array
{
    $s = Settings::polls();
    return array_merge([
        'enabled'             => $s['enabled'] ? '1' : '0',
        'min_options'         => (string)$s['min_options'],
        'max_options'         => (string)$s['max_options'],
        'question_min_length' => (string)$s['question_min_length'],
        'question_max_length' => (string)$s['question_max_length'],
        'option_min_length'   => (string)$s['option_min_length'],
        'option_max_length'   => (string)$s['option_max_length'],
        'durations'           => implode(', ', $s['durations']),
    ], $override);
}

function ppPostForm(array $override = []): array
{
    $s = Settings::posts();
    return array_merge([
        'max_length'       => (string)$s['max_length'],
        'min_length'       => (string)$s['min_length'],
        'title_min_length' => (string)$s['title_min_length'],
        'title_max_length' => (string)$s['title_max_length'],
        'excerpt_length'   => (string)$s['excerpt_length'],
        'edit_window'      => (string)$s['edit_window'],
    ], $override);
}

// ---------- Опросы ----------

test('админ-опросы: валидная форма сохраняется, лог идёт под content.settings', function () {
    ppAdmin();
    $r = ppSend('adminpolls', ppPollForm([
        'enabled' => '0', 'min_options' => '3', 'max_options' => '6', 'durations' => '0, 60, 120',
    ]));
    if ($r === []) return;

    assertTrue(in_array('Настройки опросов сохранены.', $r['flash']['success'] ?? [], true));
    $s = Settings::polls();
    assertFalse($s['enabled']);
    assertSame(3, $s['min_options']);
    assertSame(6, $s['max_options']);
    assertSame([0, 60, 120], $s['durations']);

    $log = ModerationLog::last('content.settings');
    assertTrue($log !== null, 'отдельного действия для опросов в реестре нет');
    assertSame(null, ModerationLog::last('poll.settings'));
    assertTrue(str_contains($log['details'], 'опросы включены: да → нет'));
    assertTrue(str_contains($log['details'], 'длительности голосования, мин'));
    assertSame([0, 60, 120], $log['context']['durations'] ?? null, 'в context — нормализованный массив');
});

test('админ-опросы: сохранение без изменений отмечено в логе отдельно', function () {
    ppAdmin();
    $r = ppSend('adminpolls', ppPollForm());
    if ($r === []) return;
    assertSame('Настройки опросов сохранены без изменений', ModerationLog::last('content.settings')['details']);
});

test('админ-опросы: границы числовых полей отклоняются без записи', function () {
    ppAdmin();
    $before = Settings::polls();
    $cases = [
        ['min_options', (string)(Settings::POLL_MIN_OPTIONS - 1), 'Минимум вариантов ответа: укажите число от '],
        ['max_options', (string)(Settings::POLL_MAX_OPTIONS + 1), 'Максимум вариантов ответа: укажите число от '],
        ['question_min_length', (string)(Settings::POLL_MIN_QUESTION - 1), 'Минимальная длина вопроса: укажите число символов от '],
        ['question_max_length', (string)(Settings::POLL_MAX_QUESTION + 1), 'Максимальная длина вопроса: укажите число символов от '],
        ['option_min_length', (string)(Settings::POLL_MIN_OPTION - 1), 'Минимальная длина варианта ответа: укажите число символов от '],
        ['option_max_length', (string)(Settings::POLL_MAX_OPTION + 1), 'Максимальная длина варианта ответа: укажите число символов от '],
    ];
    foreach ($cases as [$field, $value, $prefix]) {
        $r = ppSend('adminpolls', ppPollForm([$field => $value]));
        if ($r === []) return;
        $errors = $r['flash']['error'] ?? [];
        assertTrue($errors !== [], 'нет ошибки для ' . $field);
        assertTrue(str_starts_with($errors[0], $prefix), 'не та ошибка для ' . $field . ': ' . $errors[0]);
        assertSame($before, Settings::polls(), 'настройки не должны измениться (' . $field . ')');
        assertSame('polls', $r['old']['form'] ?? '');
        assertSame($value, (string)($r['old'][$field] ?? ''), 'введённое значение возвращено в форму');
    }
    assertSame(null, ModerationLog::last('content.settings'), 'отказ не пишется в лог');
});

test('админ-опросы: минимум не может превышать максимум — три пары', function () {
    ppAdmin();
    $before = Settings::polls();
    $cases = [
        [['min_options' => '6', 'max_options' => '3'], 'Минимум вариантов ответа не может превышать максимум.'],
        [['question_min_length' => '40', 'question_max_length' => '20'], 'Минимальная длина вопроса не может превышать максимальную.'],
        [['option_min_length' => '30', 'option_max_length' => '10'], 'Минимальная длина варианта ответа не может превышать максимальную.'],
    ];
    foreach ($cases as [$override, $message]) {
        $r = ppSend('adminpolls', ppPollForm($override));
        if ($r === []) return;
        assertTrue(in_array($message, $r['flash']['error'] ?? [], true), 'нет межполевого правила: ' . $message);
        assertSame($before, Settings::polls());
    }
});

test('админ-опросы: длительности — пусто, мусор, слишком много значений', function () {
    ppAdmin();
    $before = Settings::polls();

    $empty = ppSend('adminpolls', ppPollForm(['durations' => '']));
    if ($empty === []) return;
    assertSame(['Длительность голосования: перечислите хотя бы одно значение в минутах (0 — бессрочно).'],
        $empty['flash']['error'] ?? []);
    assertSame('', $empty['old']['durations'] ?? null, 'в old — исходная строка, а не нормализованный список');

    // Мусор даёт ДВЕ ошибки: пустой список валидных и перечень недопустимых.
    $junk = ppSend('adminpolls', ppPollForm(['durations' => 'abc, 9999999']));
    $errors = $junk['flash']['error'] ?? [];
    assertSame('Длительность голосования: перечислите хотя бы одно значение в минутах (0 — бессрочно).', $errors[0] ?? '');
    assertSame('Длительность голосования: недопустимые значения «abc», «9999999» — целые минуты от 0 до '
        . Settings::POLL_MAX_DURATION . '.', $errors[1] ?? '');
    assertSame('abc, 9999999', $junk['old']['durations'] ?? '');

    $many = ppSend('adminpolls', ppPollForm(['durations' => implode(', ', range(0, 12))]));
    assertSame(['Длительность голосования: не больше ' . Settings::POLL_MAX_DURATIONS . ' значений.'],
        $many['flash']['error'] ?? []);
    assertSame($before, Settings::polls());
});

test('админ-опросы: частичный мусор в длительностях отклоняет форму целиком', function () {
    ppAdmin();
    $before = Settings::polls();
    $r = ppSend('adminpolls', ppPollForm(['durations' => '0, 60, x']));
    if ($r === []) return;
    assertSame(['Длительность голосования: недопустимые значения «x» — целые минуты от 0 до '
        . Settings::POLL_MAX_DURATION . '.'], $r['flash']['error'] ?? []);
    assertSame($before, Settings::polls(), 'валидные значения рядом с мусором не сохраняются');
});

test('админ-опросы: дефолт отсутствующего поля — текущие настройки, query игнорируется', function () {
    ppAdmin();
    Settings::savePolls(array_merge(Settings::polls(), ['min_options' => 4, 'max_options' => 8]));
    resetLocalSnapshots();
    $before = Settings::polls();
    $form = ppPollForm();
    // Мутация читает только POST: отсутствующее поле берёт дефолт из текущих
    // настроек, query не подмешивается даже для отсутствующего в POST поля.
    unset($form['min_options'], $form['max_options'], $form['option_max_length']);
    $r = ppSend('adminpolls', $form, ['get' => ['option_max_length' => '150']]);
    if ($r === []) return;
    $s = Settings::polls();
    assertSame(4, $s['min_options'], 'дефолт — текущее значение');
    assertSame(8, $s['max_options']);
    assertSame($before['option_max_length'], $s['option_max_length'], 'query не задаёт значение отсутствующему полю');

    ppSend('adminpolls', ppPollForm(['option_max_length' => '100']), ['get' => ['option_max_length' => '150']]);
    assertSame(100, Settings::polls()['option_max_length'], 'значение задаёт POST, query игнорируется');
});

test('админ-опросы: без права admin.content — 403', function () {
    ppAdmin(['admin.access' => true]);
    $before = Settings::polls();
    $r = ppSend('adminpolls', ppPollForm(['enabled' => '0']));
    if ($r === []) return;
    assertSame(403, $r['status']);
    assertSame($before, Settings::polls());
});

// ---------- Сообщения ----------

test('админ-сообщения: валидная форма сохраняется и попадает в лог post.settings', function () {
    ppAdmin();
    $r = ppSend('posts', ppPostForm([
        'max_length' => '5000', 'min_length' => '5', 'title_max_length' => '120', 'edit_window' => '30',
    ]));
    if ($r === []) return;

    assertTrue(in_array('Настройки сообщений сохранены.', $r['flash']['success'] ?? [], true));
    $s = Settings::posts();
    assertSame(5000, $s['max_length']);
    assertSame(5, $s['min_length']);
    assertSame(120, $s['title_max_length']);
    assertSame(30, $s['edit_window']);

    $log = ModerationLog::last('post.settings');
    assertTrue($log !== null);
    assertTrue(str_contains($log['details'], 'максимальный размер сообщения'));
    assertTrue(str_contains($log['details'], 'время редактирования, мин'));
    assertSame(5000, $log['context']['max_length'] ?? 0);
});

test('админ-сообщения: сохранение без изменений отмечено в логе отдельно', function () {
    ppAdmin();
    $r = ppSend('posts', ppPostForm());
    if ($r === []) return;
    assertSame('Настройки сообщений сохранены без изменений', ModerationLog::last('post.settings')['details']);
});

test('админ-сообщения: границы полей и хвосты сообщений зафиксированы', function () {
    ppAdmin();
    $before = Settings::posts();
    $cases = [
        ['max_length', (string)(Settings::POST_MIN_MAX_LENGTH - 1),
            'Максимальный размер сообщения: укажите число символов от ' . Settings::POST_MIN_MAX_LENGTH . ' до ' . Settings::POST_MAX_MAX_LENGTH . '.'],
        ['min_length', (string)(Settings::POST_MAX_MIN_LENGTH + 1),
            'Минимальный размер сообщения: укажите число символов от ' . Settings::POST_MIN_MIN_LENGTH . ' до ' . Settings::POST_MAX_MIN_LENGTH . ' (0 — без минимума).'],
        ['title_min_length', (string)(Settings::POST_MAX_TITLE_MIN_LENGTH + 1),
            'Минимальная длина заголовка: укажите число символов от ' . Settings::POST_MIN_TITLE_MIN_LENGTH . ' до ' . Settings::POST_MAX_TITLE_MIN_LENGTH . '.'],
        ['title_max_length', (string)(Settings::POST_MIN_TITLE_MAX_LENGTH - 1),
            'Максимальная длина заголовка: укажите число символов от ' . Settings::POST_MIN_TITLE_MAX_LENGTH . ' до ' . Settings::POST_MAX_TITLE_MAX_LENGTH . '.'],
        ['excerpt_length', (string)(Settings::POST_MAX_EXCERPT_LENGTH + 1),
            'Длина превью сообщения: укажите число символов от ' . Settings::POST_MIN_EXCERPT_LENGTH . ' до ' . Settings::POST_MAX_EXCERPT_LENGTH . '.'],
        ['edit_window', (string)(Settings::POST_MAX_EDIT_WINDOW + 1),
            'Время редактирования: укажите число минут от 0 до ' . Settings::POST_MAX_EDIT_WINDOW . ' (0 — бессрочно).'],
    ];
    foreach ($cases as [$field, $value, $message]) {
        $r = ppSend('posts', ppPostForm([$field => $value]));
        if ($r === []) return;
        $errors = $r['flash']['error'] ?? [];
        assertSame($message, $errors[0] ?? '', 'не та ошибка для ' . $field);
        assertSame($before, Settings::posts(), 'настройки не должны измениться (' . $field . ')');
        assertSame('posts', $r['old']['form'] ?? '');
        assertSame($value, (string)($r['old'][$field] ?? ''));
    }
    assertSame(null, ModerationLog::last('post.settings'));
});

test('админ-сообщения: минимум не может превышать максимум — две пары', function () {
    ppAdmin();
    $before = Settings::posts();
    $a = ppSend('posts', ppPostForm(['min_length' => '900', 'max_length' => '500']));
    if ($a === []) return;
    assertTrue(in_array('Минимальный размер сообщения не может превышать максимальный.', $a['flash']['error'] ?? [], true));
    assertSame($before, Settings::posts());

    $b = ppSend('posts', ppPostForm(['title_min_length' => '100', 'title_max_length' => '50']));
    assertTrue(in_array('Минимальная длина заголовка не может превышать максимальную.', $b['flash']['error'] ?? [], true));
    assertSame($before, Settings::posts());
});

test('админ-сообщения: edit_window = 0 допустим (бессрочно)', function () {
    ppAdmin();
    $r = ppSend('posts', ppPostForm(['edit_window' => '0']));
    if ($r === []) return;
    assertSame([], $r['flash']['error'] ?? []);
    assertSame(0, Settings::posts()['edit_window']);
});

test('админ-сообщения: дефолт отсутствующего поля — текущие настройки, query игнорируется', function () {
    ppAdmin();
    Settings::savePosts(array_merge(Settings::posts(), ['max_length' => 12345, 'excerpt_length' => 321]));
    resetLocalSnapshots();
    $before = Settings::posts();
    $form = ppPostForm();
    // Как и у опросов: мутация читает только POST, query не участвует вовсе.
    unset($form['max_length'], $form['excerpt_length'], $form['edit_window']);
    $r = ppSend('posts', $form, ['get' => ['edit_window' => '45']]);
    if ($r === []) return;
    $s = Settings::posts();
    assertSame(12345, $s['max_length'], 'дефолт — текущее значение');
    assertSame(321, $s['excerpt_length']);
    assertSame($before['edit_window'], $s['edit_window'], 'query не задаёт значение отсутствующему полю');

    ppSend('posts', ppPostForm(['edit_window' => '15']), ['get' => ['edit_window' => '45']]);
    assertSame(15, Settings::posts()['edit_window'], 'значение задаёт POST, query игнорируется');
});

test('админ-сообщения: без права admin.content — 403', function () {
    ppAdmin(['admin.access' => true]);
    $before = Settings::posts();
    $r = ppSend('posts', ppPostForm(['max_length' => '999']));
    if ($r === []) return;
    assertSame(403, $r['status']);
    assertSame($before, Settings::posts());
});