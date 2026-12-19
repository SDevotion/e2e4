<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\Request;
use App\Core\Session;
use App\Models\ModerationLog;
use App\Models\Poll;
use App\Models\Topic;

/**
 * Опросы: создание в существующей теме, голосование, снятие голоса,
 * правка и удаление. Вместе с темой опрос создаётся в TopicController::publish.
 *
 * Правка сбрасывает все голоса — об этом предупреждает и форма, и сообщение.
 * Создание/изменение/удаление пишутся в лог модерации.
 *
 * Выключенные опросы (админка → Форум → Опросы) блокируют создание и правку;
 * голосование и снятие голоса в существующих опросах продолжают работать,
 * удаление доступно всегда.
 */
final class PollController extends Controller
{
    /** Форма добавления опроса в уже существующую тему (меню «Действия с сообщением»). */
    public function create(string $id): void
    {
        $topic = $this->topic($id);
        $this->requirePermission('poll.create');

        if (!Poll::enabled()) {
            Session::flash('error', 'Опросы отключены администратором.');
            redirect('/topic/' . (int)$id);
        }

        // Владение проверяем ДО ветки «опрос уже есть»: иначе разница 302/403
        // выдаёт любому участнику, в каких чужих темах опрос уже существует.
        if (!Poll::canAttach($topic)) $this->abort(403, 'Добавлять опрос можно в свою тему.');

        if (Poll::find((int)$id) !== null) {
            Session::flash('error', 'В этой теме уже есть опрос — измените его или удалите.');
            redirect('/topic/' . (int)$id . '#poll');
        }

        $this->view('poll/create', [
            'title' => 'Новый опрос',
            'topic' => $topic,
        ]);
    }

    public function store(string $id): void
    {
        $topic = $this->topic($id);
        $this->requirePermission('poll.create');

        if (!Poll::enabled()) {
            Session::flash('error', 'Опросы отключены администратором.');
            redirect('/topic/' . (int)$id);
        }

        // Владение — до проверки существования: тот же оракул 302/403, что и в create().
        if (!Poll::canAttach($topic)) $this->abort(403, 'Добавлять опрос можно в свою тему.');

        $newUrl = '/topic/' . (int)$id . '/poll/new';
        $this->throttle('poll.create', 5, 300, $newUrl, (string)Auth::id());

        if (Poll::find((int)$id) !== null) {
            Session::flash('error', 'В этой теме уже есть опрос — измените его или удалите.');
            redirect('/topic/' . (int)$id . '#poll');
        }

        $input  = Request::postArray('poll');
        $result = Poll::normalize($input);

        if ($result['errors'] !== []) {
            foreach ($result['errors'] as $error) Session::flash('error', $error);
            Session::flashOld(['poll' => $input]);
            redirect($newUrl);
        }

        $poll = Poll::create((int)$id, Auth::id(), $result['data']);

        ModerationLog::record(
            'poll.create',
            'Опрос «' . $poll['question'] . '» добавлен в тему «' . $topic['title'] . '»: ' . Poll::describe($poll),
            (int)$id
        );

        Session::flash('success', 'Опрос добавлен.');
        redirect('/topic/' . (int)$id . '#poll');
    }

    public function vote(string $id): void
    {
        $this->requireAuth();
        $this->requirePermission('poll.vote');
        $topic = $this->topic($id);
        $this->throttle('poll.vote', 30, 60, '/topic/' . (int)$id, (string)Auth::id());

        $back = '/topic/' . (int)$id . '#poll';

        if (!empty($topic['is_closed'])) {
            Session::flash('error', 'Тема закрыта — голосование недоступно.');
            redirect($back);
        }

        $input  = Request::postArray('poll');
        $choice = is_array($input['options'] ?? null) ? $input['options'] : [];
        $result = Poll::vote((int)$id, Auth::id(), $choice);

        if (empty($result['ok'])) {
            Session::flash('error', (string)($result['error'] ?? 'Не удалось проголосовать.'));
            redirect($back);
        }

        Session::flash('success', 'Голос учтён.');
        redirect($back);
    }

    /** Снятие своего голоса (разрешено настройкой опроса). */
    public function revoke(string $id): void
    {
        $this->requireAuth();
        $this->requirePermission('poll.vote');
        $topic = $this->topic($id);
        $this->throttle('poll.vote', 30, 60, '/topic/' . (int)$id, (string)Auth::id());

        $back = '/topic/' . (int)$id . '#poll';

        if (!empty($topic['is_closed'])) {
            Session::flash('error', 'Тема закрыта — голосование недоступно.');
            redirect($back);
        }

        $result = Poll::revoke((int)$id, Auth::id());

        if (empty($result['ok'])) {
            Session::flash('error', (string)($result['error'] ?? 'Не удалось снять голос.'));
            redirect($back);
        }

        Session::flash('success', 'Голос снят.');
        redirect($back);
    }

    public function edit(string $id): void
    {
        $topic = $this->topic($id);
        $poll  = Poll::find((int)$id);
        if ($poll === null) $this->abort(404, 'Опрос не найден.');
        $this->requirePermissionFor('poll.edit', (int)$poll['author_id']);

        if (!Poll::enabled()) {
            Session::flash('error', 'Опросы отключены администратором — изменение недоступно.');
            redirect('/topic/' . (int)$id . '#poll');
        }

        $this->view('poll/edit', [
            'title' => 'Редактирование опроса',
            'topic' => $topic,
            'poll'  => $poll,
        ]);
    }

    public function update(string $id): void
    {
        $topic = $this->topic($id);
        $poll  = Poll::find((int)$id);
        if ($poll === null) $this->abort(404, 'Опрос не найден.');
        $this->requirePermissionFor('poll.edit', (int)$poll['author_id']);

        if (!Poll::enabled()) {
            Session::flash('error', 'Опросы отключены администратором — изменение недоступно.');
            redirect('/topic/' . (int)$id . '#poll');
        }

        $editUrl = '/topic/' . (int)$id . '/poll/edit';
        $this->throttle('poll.edit', 20, 60, $editUrl, (string)Auth::id());

        $input  = Request::postArray('poll');
        $result = Poll::normalize($input);

        if ($result['errors'] !== []) {
            foreach ($result['errors'] as $error) Session::flash('error', $error);
            Session::flashOld(['poll' => $input]);
            redirect($editUrl);
        }

        $voters  = (int)($poll['voters'] ?? 0);
        $updated = Poll::replace((int)$id, $result['data']);

        ModerationLog::record(
            'poll.update',
            'Опрос в теме «' . $topic['title'] . '»: «' . $poll['question'] . '» → «' . $updated['question'] . '»; '
                . Poll::describe($updated) . '; сброшено голосов: ' . $voters,
            (int)$id,
            ['voters_reset' => $voters]
        );

        Session::flash('success', 'Опрос изменён, голоса сброшены (' . $voters . ').');
        redirect('/topic/' . (int)$id . '#poll');
    }

    public function delete(string $id): void
    {
        $topic = $this->topic($id);
        $poll  = Poll::find((int)$id);
        if ($poll === null) $this->abort(404, 'Опрос не найден.');
        $this->requirePermissionFor('poll.delete', (int)$poll['author_id']);

        Poll::forget((int)$id);

        ModerationLog::record(
            'poll.delete',
            'Опрос «' . $poll['question'] . '» в теме «' . $topic['title'] . '» (проголосовало: ' . (int)($poll['voters'] ?? 0) . ')',
            (int)$id
        );

        Session::flash('success', 'Опрос удалён.');
        redirect('/topic/' . (int)$id);
    }

    private function topic(string $id): array
    {
        $topic = Topic::find((int)$id);
        if (!$topic) $this->abort(404, 'Тема не найдена.');
        return $topic;
    }
}