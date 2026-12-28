<?php
declare(strict_types=1);

use App\Core\Mailer;
use App\Models\Settings;

test('Mailer: payload очереди не содержит секретов', function () {
    $payload = Mailer::buildPayload('to@x.test', 'subj', 'body');
    assertFalse(isset($payload['settings']), 'настройки SMTP не должны попадать в очередь');
    assertFalse(isset($payload['password']));
    assertFalse(isset($payload['username']));
    assertSame('to@x.test', $payload['to']);
    assertSame('subj', $payload['subject']);
    assertSame('body', $payload['body']);
});

test('Mailer: resolveSettings берёт актуальные настройки; legacy payload поддержан', function () {
    Settings::saveMail([
        'enabled' => true, 'host' => 'smtp.test', 'port' => 465, 'encryption' => 'ssl',
        'username' => 'u', 'password' => 'secret', 'from_email' => 'f@x.test',
        'from_name' => 'Forum', 'site_url' => '',
    ]);

    $current = Mailer::resolveSettings(Mailer::buildPayload('to@x.test', 's', 'b'));
    assertSame('smtp.test', $current['host']);
    assertSame('secret', $current['password'], 'пароль берётся из settings, а не из очереди');

    $legacy = Mailer::resolveSettings(['settings' => ['host' => 'old.test']]);
    assertSame('old.test', $legacy['host']);
});

test('Mailer: явный API queue/sendNow, path-мост удалён', function () {
    assertTrue(method_exists(Mailer::class, 'queue'));
    assertTrue(method_exists(Mailer::class, 'sendNow'));
    assertFalse(method_exists(Mailer::class, 'isSyncContext'), 'угадывание контекста по URL должно быть удалено');
});

test('Mailer: queue отказывает без настроенной почты (не плодит ретраи)', function () {
    Settings::saveMail([
        'enabled' => false, 'host' => '', 'port' => 465, 'encryption' => 'ssl',
        'username' => '', 'password' => '', 'from_email' => '', 'from_name' => '', 'site_url' => '',
    ]);
    $r = Mailer::queue(Settings::mail(), 'to@x.test', 's', 'b');
    assertFalse($r['ok']);
    assertSame([], App\Core\Queue::pending(), 'задача не должна ставиться в очередь');
});

test('Mailer: queue только ставит задачу — доставка потребителями под замком worker', function () {
    // mailReady требует корректный site_url (защита от reset-poisoning, см.
    // resetlinks.php): без него queue() отказывает. Предусловие «настроенная
    // почта» должно включать валидный site_url.
    Settings::saveMail([
        'enabled' => true, 'host' => 'smtp.test', 'port' => 465, 'encryption' => 'ssl',
        'username' => 'u', 'password' => 'secret', 'from_email' => 'f@x.test',
        'from_name' => 'Forum', 'site_url' => 'https://forum.example.com',
    ]);
    $r = Mailer::queue(Settings::mail(), 'to@x.test', 's', 'b');
    assertTrue($r['ok']);

    $tasks = App\Core\Queue::pending();
    assertSame(1, count($tasks), 'письмо должно лежать в очереди');
    assertSame('mail.send', $tasks[0]['type']);
    assertSame('to@x.test', $tasks[0]['payload']['to']);
    assertFalse(isset($tasks[0]['payload']['settings']), 'секреты не попадают в очередь');

    assertFalse(method_exists(Mailer::class, 'flush'), 'shutdown-flush веб-запроса удалён: он гонился с воркером без замка');
});

test('Mailer: AUTH без шифрования на внешнем сервере запрещён', function () {
    $r = Mailer::sendNow([
        'host' => 'smtp.example.com', 'port' => 25, 'encryption' => 'none',
        'username' => 'u', 'password' => 'p', 'from_email' => 'f@x.test',
    ], 'to@x.test', 's', 'b');
    assertFalse($r['ok']);
    assertTrue(str_contains($r['error'], 'AUTH без шифрования запрещён'), 'отказ должен быть политикой, а не сетевой ошибкой');
});

test('Mailer: AUTH без шифрования на localhost разрешён (доходит до соединения)', function () {
    $r = Mailer::sendNow([
        'host' => '127.0.0.1', 'port' => 25, 'encryption' => 'none',
        'username' => 'u', 'password' => 'p', 'from_email' => 'f@x.test',
    ], 'to@x.test', 's', 'b');
    assertFalse($r['ok'], 'SMTP на localhost в тестах не поднят — ожидаем сетевую ошибку');
    assertFalse(str_contains($r['error'], 'AUTH без шифрования запрещён'), 'localhost — исключение из политики');
});