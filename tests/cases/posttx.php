<?php
declare(strict_types=1);

use App\Controllers\PostInput;
use App\Controllers\ViewController;
use App\Core\Auth;
use App\Core\Db;
use App\Core\Gate;
use App\Core\RateLimiter;
use App\Core\Session;
use App\Core\ViewCounter;
use App\Models\Attachment;
use App\Models\Reads;
use App\Models\Role;
use App\Models\Stats;
use App\Models\Topic;
use App\Models\User;

/**
 * v6.7 (perf): одна write-транзакция на сообщение и на гостевой просмотр.
 * Счётчик BEGIN IMMEDIATE — PDO-обёртка того же файла БД (схема мигрирована
 * оригинальным коннектом Db::pdo() до подмены); autocommit-записи ловит
 * класс стейтмента (write вне Db::inTransaction()). Кэш prepared-запросов
 * сбрасывается вместе с подменой коннекта. resetState следующего теста
 * делает Db::reset() — обёртка не переживает тест.
 * Хелперы с префиксом ptx*, чтобы не пересекаться с postinput.php/poll.php.
 */

final class PtxCountStmt extends \PDOStatement
{
    public function execute(?array $params = null): bool
    {
        $ok = parent::execute($params);
        if ($ok && !Db::inTransaction()
            && preg_match('/^\s*(INSERT|UPDATE|DELETE|REPLACE)\b/i', $this->queryString)) {
            $GLOBALS['__ptx_autocommit']++;
        }
        return $ok;
    }
}

final class PtxCountPdo extends \PDO
{
    public int $begins = 0;

    public function exec(string $statement): int|false
    {
        if (stripos(ltrim($statement), 'BEGIN IMMEDIATE') === 0) $this->begins++;
        return parent::exec($statement);
    }
}

/** Подменить коннект Db считающей обёрткой (схема уже на диске). */
function ptxInstallCounter(): PtxCountPdo
{
    Db::pdo(); // миграции — оригинальным коннектом, до подмены
    $pdo = new PtxCountPdo('sqlite:' . Db::path(), null, null, [
        \PDO::ATTR_ERRMODE            => \PDO::ERRMODE_EXCEPTION,
        \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
        \PDO::ATTR_STATEMENT_CLASS    => [PtxCountStmt::class],
    ]);
    $pdo->exec('PRAGMA busy_timeout = 10000');
    $pdo->exec('PRAGMA foreign_keys = ON');
    setStatic(Db::class, 'pdo', $pdo);
    setStatic(Db::class, 'stmts', []); // стейтменты старого коннекта не годятся
    $GLOBALS['__ptx_autocommit'] = 0;
    return $pdo;
}

/** Вход под пользователем с правом писать (паттерн pollLogin). */
function ptxLogin(): array
{
    Role::create('ptxwriter', 'ptxwriter', 1, array_merge(Gate::emptyPermissions(), [
        'post.create' => true,
    ]));
    Gate::flush();
    $user = User::create('ptxwriter', 'ptxwriter@example.com', 'secret123');
    User::setRole((int)$user['id'], 'ptxwriter');
    Session::start();
    $_SESSION['user_id']    = (int)$user['id'];
    $_SESSION['auth_stamp'] = (int)$user['password_changed_at'];
    setStatic(Auth::class, 'resolved', false);
    Session::close(); // запись сессии — до окна измерения
    return User::find((int)$user['id']);
}

test('createPost: одна write-транзакция на ответ (1 BEGIN, 0 autocommit-записей)', function () {
    seedForum();
    $uid = (int)ptxLogin()['id'];
    $topic = Topic::create(1, $uid, 'Тема');
    $tid = (int)$topic['id'];

    $pdo = ptxInstallCounter();
    $pdo->begins = 0;
    $GLOBALS['__ptx_autocommit'] = 0;

    $post = PostInput::createPost($tid, 'Первое сообщение', []);

    assertSame(1, $pdo->begins, 'сообщение + тема + счётчики + агрегаты — один BEGIN IMMEDIATE');
    assertSame(0, $GLOBALS['__ptx_autocommit'], 'записей вне транзакции нет (reads-отметка внутри)');
    assertSame(1, (int)$post['id']);
    assertSame(1, (int)Topic::find($tid)['posts_count']);
});

test('createPost: счётчики темы/автора, отметка прочитанного и агрегаты согласованы', function () {
    seedForum();
    $uid = (int)ptxLogin()['id'];
    $topic = Topic::create(1, $uid, 'Тема');
    $tid = (int)$topic['id'];

    PostInput::createPost($tid, 'Первое сообщение', []);
    PostInput::createPost($tid, 'Ответ автора', []);

    $t = Topic::find($tid);
    assertSame(2, (int)$t['posts_count']);
    assertSame(2, (int)$t['last_post_id']);
    assertSame($uid, (int)$t['last_post_author_id']);
    assertSame(2, (int)Db::scalar('SELECT post_seq FROM topics WHERE id = ?', [$tid]));

    $u = User::find($uid);
    assertSame(1, (int)$u['topics_count']);
    assertSame(2, (int)$u['posts_count']);

    // Своё сообщение отмечено прочитанным (Reads::mark внутри общей tx).
    assertSame(2, Reads::watermark($uid, $tid));

    // Агрегаты применены в той же транзакции.
    assertSame(1, Stats::totals()['topics']);
    assertSame(2, Stats::totals()['posts']);
    $recentIds = array_map(static fn (array $r): int => (int)$r['id'], Stats::recent(10));
    assertTrue(in_array($tid, $recentIds, true), 'тема в ленте последних');
});

test('createPost: сбой создания откатывает всё и не протекает транзакцией', function () {
    seedForum();
    $uid = (int)ptxLogin()['id'];
    $topic = Topic::create(1, $uid, 'Тема');
    $tid = (int)$topic['id'];
    PostInput::createPost($tid, 'Первое сообщение', []);

    $postsBefore = (int)User::find($uid)['posts_count'];
    $seqBefore = (int)Db::scalar('SELECT post_seq FROM topics WHERE id = ?', [$tid]);

    expectException(static function (): void {
        PostInput::createPost(999999, 'Тело', []);
    }, \RuntimeException::class);

    assertFalse(Db::inTransaction(), 'глубина транзакций сброшена после отката');
    assertSame($postsBefore, (int)User::find($uid)['posts_count'], 'счётчик автора не тронут');
    assertSame($seqBefore, (int)Db::scalar('SELECT post_seq FROM topics WHERE id = ?', [$tid]));
    assertSame(0, (int)Db::scalar('SELECT COUNT(*) FROM posts WHERE topic_id = 999999'));

    // Соединение живо: следующий ответ проходит.
    $post = PostInput::createPost($tid, 'Ответ после сбоя', []);
    assertSame(2, (int)$post['id']);
    assertSame(2, (int)Topic::find($tid)['posts_count']);
});

test('bind: пустой список вложений не открывает write-транзакцию', function () {
    seedForum();
    $uid = (int)ptxLogin()['id'];
    $topic = Topic::create(1, $uid, 'Тема');
    $tid = (int)$topic['id'];
    PostInput::createPost($tid, 'Первое сообщение', []);

    $pdo = ptxInstallCounter();
    $pdo->begins = 0;
    $GLOBALS['__ptx_autocommit'] = 0;
    $q0 = Db::stats()['queries'];

    assertSame(0, Attachment::bind([], $uid, $tid, 1));
    assertSame(0, Attachment::bind([0, -3, 0], $uid, $tid, 1), 'мусорные id тоже не открывают tx');
    assertSame(0, $pdo->begins);
    assertSame(0, $GLOBALS['__ptx_autocommit']);
    assertSame($q0, Db::stats()['queries'], 'пустой bind не стоит ни одного запроса');
});

test('бикон: успешный просмотр — одна write-транзакция, views растёт', function () {
    seedForum();
    $topic = Topic::create(1, 10, 'Тема');
    $tid = (int)$topic['id'];

    $pdo = ptxInstallCounter();

    $pdo->begins = 0;
    $GLOBALS['__ptx_autocommit'] = 0;
    (new ViewController())->topic((string)$tid);
    assertSame(204, http_response_code());
    assertSame(1, $pdo->begins, 'лимит + инкремент — один BEGIN IMMEDIATE');
    assertSame(0, $GLOBALS['__ptx_autocommit']);
    assertSame(1, ViewCounter::get($tid));

    $pdo->begins = 0;
    $GLOBALS['__ptx_autocommit'] = 0;
    (new ViewController())->topic((string)$tid);
    assertSame(204, http_response_code());
    assertSame(1, $pdo->begins);
    assertSame(0, $GLOBALS['__ptx_autocommit']);
    assertSame(2, ViewCounter::get($tid));
});

test('бикон: 404 для несуществующей темы не создаёт строку views', function () {
    seedForum();
    $pdo = ptxInstallCounter();
    $pdo->begins = 0;
    $GLOBALS['__ptx_autocommit'] = 0;

    (new ViewController())->topic('999999');

    assertSame(404, http_response_code());
    assertSame(1, $pdo->begins);
    assertSame(0, $GLOBALS['__ptx_autocommit']);
    assertSame(0, (int)Db::scalar('SELECT COUNT(*) FROM views WHERE topic_id = 999999'));
});

test('бикон: 429 после лимита не инкрементирует счётчик', function () {
    seedForum();
    $topic = Topic::create(1, 10, 'Тема');
    $tid = (int)$topic['id'];

    // Заполняем окно лимита (120/мин) до окна измерения.
    for ($i = 0; $i < 120; $i++) {
        RateLimiter::hit('topic.view', 60);
    }

    $pdo = ptxInstallCounter();
    $pdo->begins = 0;
    $GLOBALS['__ptx_autocommit'] = 0;

    (new ViewController())->topic((string)$tid);

    assertSame(429, http_response_code());
    assertSame(0, $GLOBALS['__ptx_autocommit']);
    assertSame(0, ViewCounter::get($tid), 'заблокированная попытка счётчик не двигает');
    assertSame(0, (int)Db::scalar('SELECT COUNT(*) FROM views WHERE topic_id = ?', [$tid]));
});