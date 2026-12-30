<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\Request;
use App\Core\Session;
use App\Models\ModerationLog;
use App\Models\Post;
use App\Models\Report;
use App\Models\Topic;
use App\Models\User;

/**
 * Подача жалоб пользователями: на тему, на сообщение, на пользователя.
 * Доступна при праве report.create (кроме жалоб на себя).
 *
 * Форма живёт только в модальном окне (partials/report/modal.php, ui.js):
 * контроллер отвечает JSON — ошибки показываются в окне, успех —
 * уведомление «Жалоба отправлена» прямо в окне. Страницы /report/... —
 * точки входа: ui.js открывает на них окно сразу с готовой формой
 * (JS обязателен).
 */
final class ReportController extends Controller
{
    private const ENCODING_ERROR = 'Текст содержит недопустимые символы: ожидается корректный UTF-8 без управляющих символов.';

    public function topicForm(string $id): void  { $this->form('topic', (int)$id, 0); }
    public function topicStore(string $id): void { $this->store('topic', (int)$id, 0); }
    public function userForm(string $id): void   { $this->form('user', (int)$id, 0); }
    public function userStore(string $id): void  { $this->store('user', (int)$id, 0); }
    public function postForm(string $topicId, string $postId): void  { $this->form('post', (int)$postId, (int)$topicId); }
    public function postStore(string $topicId, string $postId): void { $this->store('post', (int)$postId, (int)$topicId); }

    private function form(string $type, int $targetId, int $topicId): void
    {
        $this->requirePermission('report.create');
        $target = $this->resolve($type, $targetId, $topicId);
        if ($target === null) $this->abort(404, 'Объект жалобы не найден.');

        if ((int)$target['owner_id'] === Auth::id()) {
            Session::flash('error', 'Нельзя пожаловаться на собственный контент.');
            redirect($target['back_url']);
        }

        $this->view('report/form', [
            'title' => 'Жалоба',
            // Окно в каркасе открывается сразу (data-report-page) с готовой формой
            'reportAction'  => $this->actionUrl($type, $targetId, $topicId),
            'reportContext' => $type === 'post'
                ? $target['title']
                : Report::TYPES[$type] . ' — «' . $target['title'] . '»',
        ]);
    }

    private function store(string $type, int $targetId, int $topicId): void
    {
        $this->requirePermission('report.create');
        $this->throttle('report.create', 5, 300, $this->actionUrl($type, $targetId, $topicId), (string)Auth::id());

        $target = $this->resolve($type, $targetId, $topicId);
        if ($target === null) $this->abort(404, 'Объект жалобы не найден.');

        if ((int)$target['owner_id'] === Auth::id()) {
            $this->formFail(['Нельзя пожаловаться на собственный контент.']);
        }

        $reason = trim(Request::postText('reason'));

        // Раньше невалидный UTF-8 в причине приводил к молчаливой потере жалобы
        if (Request::invalidText() !== []) {
            $this->formFail([self::ENCODING_ERROR], ['reason' => $reason]);
        }

        if (mb_strlen($reason) < 2 || mb_strlen($reason) > Report::MAX_REASON) {
            $this->formFail(['Опишите причину жалобы: от 2 до ' . Report::MAX_REASON . ' символов.'], ['reason' => $reason]);
        }

        if (Report::hasOpen(Auth::id(), $type, $targetId, $topicId)) {
            $this->formFail(['Вы уже отправляли жалобу на этот объект — она ещё на рассмотрении.']);
        }

        $user = Auth::user();
        $report = Report::create([
            'type'         => $type,
            'target_id'    => $targetId,
            'topic_id'     => $topicId,
            'target_title' => $target['title'],
            'author_id'    => (int)$user['id'],
            'author_name'  => (string)$user['username'],
            'reason'       => $reason,
        ]);

        ModerationLog::add(
            'report.create',
            (int)$user['id'],
            (string)$user['username'],
            Report::TYPES[$type] . ' «' . $target['title'] . '» — жалоба #' . $report['id'],
            $topicId
        );

        // Модалка покажет уведомление сама
        $this->formNotice('Жалоба отправлена. Модераторы рассмотрят её.', true);
    }

    /** Снапшот объекта жалобы: название, владелец, ссылка возврата; null если объект не найден */
    private function resolve(string $type, int $targetId, int $topicId): ?array
    {
        if ($type === 'topic') {
            $topic = Topic::find($targetId);
            if (!$topic) return null;
            return [
                'title'    => (string)$topic['title'],
                'owner_id' => (int)$topic['author_id'],
                'back_url' => '/topic/' . $targetId,
            ];
        }

        if ($type === 'user') {
            $user = User::find($targetId);
            if (!$user) return null;
            return [
                'title'    => (string)$user['username'],
                'owner_id' => $targetId,
                'back_url' => '/user/' . $targetId,
            ];
        }

        if ($type === 'post') {
            $topic = Topic::find($topicId);
            $post  = $topic ? Post::find($topicId, $targetId) : null;
            if (!$post) return null;
            $excerpt = trim(mb_substr((string)($post['body'] ?? ''), 0, 60));
            $title = 'Сообщение #' . $targetId . ' в теме «' . $topic['title'] . '»'
                . ($excerpt !== '' ? ': ' . $excerpt : '');
            return [
                'title'    => $title,
                'owner_id' => (int)$post['author_id'],
                'back_url' => topic_url($topicId, Post::pageOf($topicId, $targetId), 'post-' . $targetId),
            ];
        }

        return null;
    }

    private function actionUrl(string $type, int $targetId, int $topicId): string
    {
        return $type === 'post'
            ? '/report/post/' . $topicId . '/' . $targetId
            : '/report/' . $type . '/' . $targetId;
    }
}