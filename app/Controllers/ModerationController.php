<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\Gate;
use App\Core\Paginator;
use App\Core\Request;
use App\Core\Session;
use App\Models\ModerationLog;
use App\Models\Post;
use App\Models\Report;
use App\Models\ScheduledTopic;
use App\Models\Topic;
use App\Models\User;

/**
 * Панель модерации: список жалоб, лог модерационных действий, отложенные
 * публикации и корзина удалённых сообщений. Доступ по праву moderation.access;
 * решение по жалобам — moderation.reports; отложенные публикации — scheduled.*;
 * восстановление сообщений — post.delete уровня «все».
 */
final class ModerationController extends Controller
{
    public function index(): void
    {
        $this->requirePermission('moderation.access');

        $status = Request::input('status', 'open');
        if ($status !== 'all' && !isset(Report::STATUSES[$status])) $status = 'open';

        $result = Report::page(Paginator::currentPage(), $status);
        foreach ($result['items'] as &$report) {
            $report['target_url'] = $this->targetUrl($report);
        }
        unset($report);

        $this->view('moderation/reports', [
            'title'      => 'Модерация — жалобы',
            'reports'    => $result['items'],
            'pagination' => $result,
            'status'     => $status,
            'counts'     => Report::counts(),
            'canResolve' => can('moderation.reports'),
        ]);
    }

    public function log(): void
    {
        $this->requirePermission('moderation.access');
        $result = ModerationLog::page(Paginator::currentPage());

        $this->view('moderation/log', [
            'title'      => 'Модерация — лог',
            'entries'    => $result['items'],
            'pagination' => $result,
        ]);
    }

    /**
     * Корзина удалённых сообщений (мягкое удаление, 7 дней). Просмотр —
     * moderation.access; восстановление — post.delete уровня «все».
     */
    public function trash(): void
    {
        $this->requirePermission('moderation.access');
        $result = Paginator::paginate(Post::trashed(), Paginator::currentPage());

        $this->view('moderation/trash', [
            'title'      => 'Модерация — корзина',
            'items'      => $result['items'],
            'pagination' => $result,
            'canRestore' => Gate::level(Auth::user(), 'post.delete') === 'all',
        ]);
    }

    public function restorePost(): void
    {
        $this->requirePermission('moderation.access');
        if (Gate::level(Auth::user(), 'post.delete') !== 'all') {
            $this->abort(403, 'Недостаточно прав для восстановления сообщений.');
        }

        $topicId = (int)Request::input('topic_id');
        $postId  = (int)Request::input('post_id');

        $row = Post::restore($topicId, $postId);
        if ($row === null) {
            Session::flash('error', 'Не удалось восстановить сообщение: тема удалена, сообщение уже существует или срок хранения истёк.');
            redirect('/moderation/trash');
        }

        Topic::refreshAfterDelete($topicId);

        $actor = Auth::user();
        ModerationLog::add(
            'post.restore',
            (int)$actor['id'],
            (string)$actor['username'],
            'Восстановлено сообщение #' . $postId . ' в теме #' . $topicId,
            $topicId
        );

        Session::flash('success', 'Сообщение восстановлено.');
        redirect('/moderation/trash');
    }

    /**
     * Ожидающие отложенные публикации всех пользователей. Доступ: панель
     * модерации + любое из прав scheduled.edit / scheduled.publish /
     * scheduled.delete. Видны только записи, которыми зритель может
     * управлять: уровень «все» — все, уровень «свои» — только свои
     * (чужие черновики не раскрываем). Опубликованные и отменённые записи
     * не показываются — их история в логе модерации.
     */
    public function scheduled(): void
    {
        $this->requirePermission('moderation.access');
        if (!can('scheduled.edit') && !can('scheduled.publish') && !can('scheduled.delete')) {
            $this->abort(403, 'Недостаточно прав для просмотра отложенных публикаций.');
        }

        $result = ScheduledTopic::page(
            Paginator::currentPage(),
            null,
            static fn (array $row): bool =>
                can_for('scheduled.edit', (int)$row['author_id'])
                || can_for('scheduled.publish', (int)$row['author_id'])
                || can_for('scheduled.delete', (int)$row['author_id']),
            'pending'
        );

        $this->view('moderation/scheduled', [
            'title'      => 'Модерация — отложенные публикации',
            'items'      => $result['items'],
            'pagination' => $result,
        ]);
    }

    public function accept(string $id): void { $this->resolve((int)$id, 'accepted'); }
    public function reject(string $id): void { $this->resolve((int)$id, 'rejected'); }

    private function resolve(int $id, string $status): void
    {
        $this->requirePermission('moderation.reports');

        $report = Report::find($id);
        if (!$report) $this->abort(404, 'Жалоба не найдена.');
        if ((string)($report['status'] ?? 'open') !== 'open') {
            Session::flash('error', 'Жалоба уже рассмотрена.');
            redirect('/moderation');
        }

        $moderator = Auth::user();
        $updated = Report::resolve($id, $status, (int)$moderator['id'], (string)$moderator['username']);
        if ($updated === null) {
            Session::flash('error', 'Не удалось изменить статус жалобы.');
            redirect('/moderation');
        }

        ModerationLog::add(
            $status === 'accepted' ? 'report.accept' : 'report.reject',
            (int)$moderator['id'],
            (string)$moderator['username'],
            'Жалоба #' . $id . ' на ' . Report::TYPES[$report['type']] . ' «' . $report['target_title'] . '»',
            (int)($report['topic_id'] ?? 0)
        );

        Session::flash('success', $status === 'accepted' ? 'Жалоба принята.' : 'Жалоба отклонена.');
        redirect('/moderation?status=' . $status);
    }

    /** Живая ссылка на объект жалобы, если он ещё существует (иначе null) */
    private function targetUrl(array $report): ?string
    {
        $type = (string)($report['type'] ?? '');
        $targetId = (int)($report['target_id'] ?? 0);
        $topicId = (int)($report['topic_id'] ?? 0);

        if ($type === 'topic') {
            return Topic::find($targetId) ? '/topic/' . $targetId : null;
        }
        if ($type === 'user') {
            return User::find($targetId) ? '/user/' . $targetId : null;
        }
        if ($type === 'post') {
            if (!Topic::find($topicId)) return null;
            foreach (Post::rows($topicId) as $row) {
                if ((int)$row['id'] === $targetId) {
                    return topic_url($topicId, Post::pageOf($topicId, $targetId), 'post-' . $targetId);
                }
            }
        }
        return null;
    }
}