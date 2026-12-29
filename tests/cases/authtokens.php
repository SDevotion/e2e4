<?php
declare(strict_types=1);

use App\Core\AuthTokens;
use App\Core\Db;
use App\Models\EmailVerification;
use App\Models\PasswordReset;
use App\Models\Settings;
use App\Models\User;

/**
 * Одноразовые токены (auth_tokens): общий механизм App\Core\AuthTokens и
 * политики моделей EmailVerification/PasswordReset. До выноса механика была
 * скопирована в обе модели и проверялась только косвенно — через контроллеры
 * в дочерних процессах. Здесь инварианты закреплены прямо и детерминированно.
 */

function atRow(string $kind, int $userId): ?array
{
    return Db::row('SELECT * FROM auth_tokens WHERE kind = ? AND user_id = ?', [$kind, $userId]);
}

test('токены: активация — в БД только хэш, срок из настроек, повторная выдача гасит прежний', function () {
    $user = User::create('actman', 'act@example.com', 'secret123');
    $uid = (int)$user['id'];
    $before = time();
    $token = EmailVerification::issue($uid);

    assertTrue(preg_match('/^[a-f0-9]{64}$/', $token) === 1, 'токен — 64 hex');
    $row = atRow('activation', $uid);
    assertSame(hash('sha256', $token), $row['hash'], 'в базе только SHA-256');
    $ttl = Settings::registrationParams()['activation_hours'] * 3600;
    assertTrue((int)$row['expires_at'] >= $before + $ttl && (int)$row['expires_at'] <= time() + $ttl, 'срок из настроек');
    assertSame($uid, (int)EmailVerification::peek($token)['id']);

    $again = EmailVerification::issue($uid);
    assertTrue($again !== $token, 'новый токен отличается');
    assertSame(null, EmailVerification::peek($token), 'прежний токен погашен');
    assertSame($uid, (int)EmailVerification::peek($again)['id']);
    assertSame(1, (int)Db::scalar('SELECT COUNT(*) FROM auth_tokens WHERE kind = ? AND user_id = ?', ['activation', $uid]));
});

test('токены: сброс — часовой срок, токен одноразовый', function () {
    $user = User::create('resetman', 'r@example.com', 'secret123');
    $uid = (int)$user['id'];
    $before = time();
    $token = PasswordReset::issue($uid);

    $row = atRow('reset', $uid);
    assertTrue((int)$row['expires_at'] >= $before + PasswordReset::TTL
        && (int)$row['expires_at'] <= time() + PasswordReset::TTL, 'срок — час');

    $u = PasswordReset::consume($token);
    assertSame($uid, (int)$u['id']);
    assertSame(null, PasswordReset::consume($token), 'повторное погашение невозможно');
    assertSame(null, atRow('reset', $uid), 'строка удалена');
});

test('токены: виды не смешиваются — токен активации не годится для сброса', function () {
    $user = User::create('both', 'both@example.com', 'secret123');
    $uid = (int)$user['id'];
    $act = EmailVerification::issue($uid);
    $reset = PasswordReset::issue($uid);

    assertSame(null, PasswordReset::peek($act));
    assertSame(null, EmailVerification::peek($reset));
    assertSame($uid, (int)EmailVerification::peek($act)['id']);
    assertSame($uid, (int)PasswordReset::peek($reset)['id']);
    assertSame(2, (int)Db::scalar('SELECT COUNT(*) FROM auth_tokens WHERE user_id = ?', [$uid]));
});

test('токены: peek отклоняет мусор, неизвестный, истёкший токен и заблокированного', function () {
    $user = User::create('guarded', 'g@example.com', 'secret123');
    $uid = (int)$user['id'];
    $token = PasswordReset::issue($uid);

    assertSame(null, PasswordReset::peek('не-hex'));
    assertSame(null, PasswordReset::peek(str_repeat('a', 63)));
    assertSame(null, PasswordReset::peek(str_repeat('a', 64)), 'формат верный, токена нет');

    Db::run('UPDATE auth_tokens SET expires_at = ? WHERE kind = ? AND user_id = ?', [time() - 1, 'reset', $uid]);
    assertSame(null, PasswordReset::peek($token), 'истёкший токен не действует');

    Db::run('UPDATE auth_tokens SET expires_at = ? WHERE kind = ? AND user_id = ?', [time() + 600, 'reset', $uid]);
    User::setBlocked($uid, true);
    assertSame(null, PasswordReset::peek($token), 'заблокированный по токену не проходит');
});

test('токены: forgetForUser гасит только свой вид', function () {
    $user = User::create('forget', 'f@example.com', 'secret123');
    $uid = (int)$user['id'];
    $act = EmailVerification::issue($uid);
    $reset = PasswordReset::issue($uid);

    PasswordReset::forgetForUser($uid);
    assertSame(null, PasswordReset::peek($reset));
    assertSame($uid, (int)EmailVerification::peek($act)['id'], 'активация не затронута');
});

test('токены: gc с force убирает протухшие за грейсом, бережёт свежие и чужой вид', function () {
    $user = User::create('gcman', 'gc@example.com', 'secret123');
    $uid = (int)$user['id'];
    PasswordReset::issue($uid);
    EmailVerification::issue($uid);

    // Истёк давно — за грейсом часа; истёк только что — внутри грейса.
    Db::run('UPDATE auth_tokens SET expires_at = ? WHERE kind = ? AND user_id = ?', [time() - 7200, 'reset', $uid]);
    Db::run('UPDATE auth_tokens SET expires_at = ? WHERE kind = ? AND user_id = ?', [time() - 10, 'activation', $uid]);

    assertSame(1, AuthTokens::gc('reset', PasswordReset::TTL, true));
    assertSame(null, atRow('reset', $uid));
    assertTrue(atRow('activation', $uid) !== null, 'чужой вид не тронут');

    assertSame(0, AuthTokens::gc('activation', EmailVerification::TTL, true), 'внутри грейса строка жива');
    assertTrue(atRow('activation', $uid) !== null);
});

test('токены: грейс уборки активации — константа TTL, а не срок из настроек', function () {
    Settings::saveRegistrationParams(['activation_hours' => 1]);
    $user = User::create('shortact', 's@example.com', 'secret123');
    $uid = (int)$user['id'];
    EmailVerification::issue($uid);
    assertSame(3600, EmailVerification::ttl());

    // Истёк 2 часа назад: больше настроенного часа, но меньше грейса в 3 дня.
    Db::run('UPDATE auth_tokens SET expires_at = ? WHERE kind = ? AND user_id = ?', [time() - 7200, 'activation', $uid]);
    assertSame(0, AuthTokens::gc('activation', EmailVerification::TTL, true));
    assertTrue(atRow('activation', $uid) !== null, 'грейс — прежняя константа 3 дня');
});