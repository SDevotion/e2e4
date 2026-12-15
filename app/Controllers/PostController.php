<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\FileDB;
use App\Core\Gate;
use App\Core\Request;
use App\Core\Session;
use App\Models\Attachment;
use App\Models\ContentRevision;
use App\Models\ModerationLog;
use App\Models\Post;
use App\Models\Topic;
use App\Models\User;

final class PostController extends Controller
{
    private const ENCODING_ERROR = 'Текст содержит недопустимые символы: ожидается корректный UTF-8 без управляющих символов.';

    /** true — писать в лог и правки собственных сообщений (по умолчанию только чужие) */
    private const LOG_OWN_EDITS = false;

    public function edit(string $topicId, string $postId): void
    {
        [$topic, $post] = $this->findPair($topicId, $postId);
        $this->requirePermissionFor('post.edit', (int)$post['author_id']);
        if (!can_edit_post((int)$post['author_id'], (int)$post['created_at'])) {
            $this->abort(403, 'Время редактирования сообщения истекло.');
        }

        $this->view('post/edit', [
            'title'   => 'Редактирование сообщения',
            'topic'   => $topic,
            'post'    => $post,
            'page'    => Post::pageOf((int)$topicId, (int)$postId),
            'isFirst' => Post::isFirst((int)$topicId, (int)$postId),
        ]);
    }

    public function update(string $topicId, string $postId): void
    {
        [$topic, $post] = $this->findPair($topicId, $postId);
        $this->requirePermissionFor('post.edit', (int)$post['author_id']);
        if (!can_edit_post((int)$post['author_id'], (int)$post['created_at'])) {
            $this->abort(403, 'Время редактирования сообщения истекло.');
        }

        $editUrl = '/topic/' . $topicId . '/post/' . $postId . '/edit';
        $this->throttle('post.edit', 20, 60, $editUrl, (string)Auth::id());

        $isFirst = Post::isFirst((int)$topicId, (int)$postId);
        $title = trim(Request::text('title'));
        $body  = rtrim(Request::text('body'));

        // Проверка кодировки до любой записи: раньше именно правка заголовка
        // с невалидным UTF-8 обнуляла файл темы
        if (Request::invalidText() !== []) {
            Session::flash('error', self::ENCODING_ERROR);
            Session::flashOld(['title' => $title, 'body' => $body]);
            redirect($editUrl);
        }

        [$titleMin, $titleMax] = Post::titleLimits();
        $minBody = Post::minBody();
        $errors = [];
        if ($isFirst && (mb_strlen($title) < $titleMin || mb_strlen($title) > $titleMax)) {
            $errors[] = 'Заголовок: от ' . $titleMin . ' до ' . $titleMax . ' символов.';
        }
        if ($minBody > 0 && mb_strlen(trim($body)) < $minBody) $errors[] = 'Сообщение слишком короткое: минимум ' . $minBody . ' символов.';
        if (mb_strlen($body) > Post::maxBody()) $errors[] = 'Сообщение слишком длинное: максимум ' . Post::maxBody() . ' символов.';

        if ($errors) {
            foreach ($errors as $error) Session::flash('error', $error);
            Session::flashOld(['title' => $title, 'body' => $body]);
            redirect($editUrl);
        }

        // Заголовок принадлежит теме: меняем его только при правке первого сообщения
        $oldTitle = (string)$topic['title'];
        $renamed  = $isFirst && $title !== $oldTitle;
        if ($renamed) {
            Topic::rename((int)$topicId, $title);
        }

        $actor    = Auth::user();
        $actorId  = (int)$actor['id'];
        $authorId = (int)$post['author_id'];
        $oldBody  = (string)($post['body'] ?? '');
        $audited  = $actorId !== $authorId || self::LOG_OWN_EDITS;

        // Снапшот вложений ДО применения правок — это состав архивируемой версии.
        $attSnapshot = Attachment::snapshotForPost((int)$topicId, (int)$postId);

        // Все изменения тела и вложений — атомарно и под одной блокировкой темы
        // (единое правило с Post::delete / ScheduledTopic): если что-то падает,
        // ревизия НЕ создаётся, а состав вложений не отстаёт от тела. Блокировка
        // реентерабельна — внутренний лок Post::updateBody не конфликтует.
        $revision = null;
        try {
            FileDB::withLock('topics/' . (int)$topicId . '.json', function () use ($topicId, $postId, $actorId, $body, $oldBody, $attSnapshot, &$revision): void {
                Post::updateBody((int)$topicId, (int)$postId, $actorId, $body);

                // Новые вложения из модалки привязываются к сообщению (свои черновики);
                // уже привязанные id из списка формы молча пропускаются.
                Attachment::bind(Request::postArray('attachment_ids'), Auth::id(), (int)$topicId, (int)$postId);

                // Отложенное удаление прикреплённых файлов: крестик в модалке правки лишь
                // помечает файл (attachment_remove_ids[]), реальное удаление — только здесь,
                // при сохранении. Отмена правки ничего не удаляет. Право attachment.delete
                // и принадлежность файла этому сообщению проверяются на сервере.
                foreach (Request::postArray('attachment_remove_ids') as $rawRemoveId) {
                    $removeId = (int)$rawRemoveId;
                    if ($removeId <= 0) continue;
                    $att = Attachment::find($removeId);
                    if ($att === null || (int)$att['topic_id'] !== (int)$topicId || (int)$att['post_id'] !== (int)$postId) continue;
                    if (!Gate::allowsFor(Auth::user(), 'attachment.delete', (int)$att['user_id'])) continue;
                    Attachment::remove($removeId);
                    ModerationLog::record(
                        'attachment.delete',
                        'Вложение «' . $att['name'] . '» удалено из сообщения',
                        (int)$topicId,
                        ['attachment_id' => $removeId, 'post_id' => (int)$postId, 'owner_id' => (int)$att['user_id']]
                    );
                }

                // Ревизия создаётся ТОЛЬКО после успешного применения всех изменений —
                // при смене текста ИЛИ состава вложений (правка только файлов тоже версия).
                $attAfter = Attachment::snapshotForPost((int)$topicId, (int)$postId);
                if ($body !== $oldBody || $attAfter !== $attSnapshot) {
                    $revision = ContentRevision::savePostBody((int)$topicId, (int)$postId, $oldBody, $actorId, $attSnapshot);
                }
            });
        } catch (\Throwable $e) {
            error_log('[PostController::update] ' . $e->getMessage());
            Session::flash('error', 'Не удалось сохранить изменения: ' . $e->getMessage());
            redirect($editUrl);
        }

        if ($audited) {
            $author = User::find($authorId);
            ModerationLog::add(
                'post.edit',
                $actorId,
                (string)$actor['username'],
                'Сообщение #' . $postId . ' в теме «' . $oldTitle . '» (автор: ' . ($author['username'] ?? '—') . ')'
                    . '; символов: ' . mb_strlen($oldBody) . ' → ' . mb_strlen($body)
                    . ($revision !== null ? '; прежний текст: ' . $revision : '; снапшот не сохранён'),
                (int)$topicId,
                ['post_id' => (int)$postId, 'author_id' => (int)$authorId, 'revision' => $revision]
            );
        }

        if ($renamed && ($actorId !== (int)$topic['author_id'] || self::LOG_OWN_EDITS)) {
            ModerationLog::add(
                'topic.rename',
                $actorId,
                (string)$actor['username'],
                'Тема «' . $oldTitle . '» → «' . $title . '»',
                (int)$topicId,
                ['old_title' => $oldTitle, 'new_title' => $title]
            );
        }

        Session::flash('success', 'Сообщение изменено.');

        redirect(topic_url(
            (int)$topicId,
            Post::pageOf((int)$topicId, (int)$postId),
            'post-' . (int)$postId
        ));
    }

    public function history(string $topicId, string $postId): void
    {
        [$topic, $post] = $this->findPair($topicId, $postId);
        $this->requirePermissionFor('post.edit', (int)$post['author_id']);

        $revisions = ContentRevision::forPost((int)$topicId, (int)$postId);
        $this->view('post/history', [
            'title'       => 'История правок сообщения',
            'topic'       => $topic,
            'post'        => $post,
            'revisions'   => $revisions,
            'editors'     => User::mapFor(array_column($revisions, 'editor_id')),
            'canRollback' => can_edit_post((int)$post['author_id'], (int)$post['created_at']),
            'page'        => Post::pageOf((int)$topicId, (int)$postId),
        ]);
    }

    public function rollback(string $topicId, string $postId): void
    {
        [$topic, $post] = $this->findPair($topicId, $postId);
        $this->requirePermissionFor('post.edit', (int)$post['author_id']);
        if (!can_edit_post((int)$post['author_id'], (int)$post['created_at'])) {
            $this->abort(403, 'Время редактирования сообщения истекло.');
        }
        $this->throttle('post.edit', 20, 60, '/topic/' . $topicId . '/post/' . $postId . '/edit', (string)Auth::id());

        $file = Request::input('file');
        $body = ContentRevision::get((int)$topicId, (int)$postId, $file);
        $histUrl = '/topic/' . $topicId . '/post/' . $postId . '/history';
        if ($body === null) {
            Session::flash('error', 'Версия не найдена.');
            redirect($histUrl);
        }
        if (mb_strlen($body) > Post::maxBody()) {
            Session::flash('error', 'Версия длиннее текущего лимита сообщения.');
            redirect($histUrl);
        }

        $actor   = Auth::user();
        $actorId = (int)$actor['id'];
        $oldBody = (string)($post['body'] ?? '');
        // Снапшот текущего текста — чтобы откат был обратим (предыдущий текст остаётся в истории)
        if ($body !== $oldBody) {
            ContentRevision::savePostBody((int)$topicId, (int)$postId, $oldBody, $actorId, Attachment::snapshotForPost((int)$topicId, (int)$postId));
        }
        Post::updateBody((int)$topicId, (int)$postId, $actorId, $body);
        // Восстановленная версия «съедается»: иначе она дублировалась бы с текущим
        // сообщением и её можно было бы восстанавливать бесконечно.
        ContentRevision::delete((int)$topicId, (int)$postId, $file);

        ModerationLog::add(
            'post.rollback',
            $actorId,
            (string)$actor['username'],
            'Сообщение #' . $postId . ' в теме «' . $topic['title'] . '» откачено к версии ' . $file,
            (int)$topicId,
            ['post_id' => (int)$postId, 'revision' => $file]
        );

        Session::flash('success', 'Сообщение откачено к выбранной версии.');
        redirect(topic_url((int)$topicId, Post::pageOf((int)$topicId, (int)$postId), 'post-' . (int)$postId));
    }

    public function delete(string $topicId, string $postId): void
    {
        [$topic, $post] = $this->findPair($topicId, $postId);
        $this->requirePermissionFor('post.delete', (int)$post['author_id']);

        $page = Post::pageOf((int)$topicId, (int)$postId);

        if (Post::isFirst((int)$topicId, (int)$postId)) {
            Session::flash('error', 'Первое сообщение темы удалить нельзя — удалите тему целиком (право «Удаление тем»).');
            redirect(topic_url((int)$topicId, $page));
        }

        $forgotten = [];
        Post::delete((int)$topicId, (int)$postId, $forgotten);
        Topic::refreshAfterDelete((int)$topicId);

        $author = User::find((int)$post['author_id']);
        $actor = Auth::user();
        ModerationLog::add(
            'post.delete',
            (int)$actor['id'],
            (string)$actor['username'],
            'Сообщение #' . $postId . ' в теме «' . $topic['title'] . '» (автор: ' . ($author['username'] ?? '—') . ')',
            (int)$topicId
        );

        if ($forgotten !== []) {
            ModerationLog::add(
                'report.purge',
                (int)$actor['id'],
                (string)$actor['username'],
                'Снято жалоб: ' . count($forgotten) . ' (' . ModerationLog::idList($forgotten)
                    . ') — удалено сообщение #' . $postId,
                (int)$topicId,
                ['report_ids' => $forgotten]
            );
        }

        $page = min($page, Post::pages((int)$topicId));

        Session::flash('success', 'Сообщение удалено.');
        redirect(topic_url((int)$topicId, $page));
    }

    private function findPair(string $topicId, string $postId): array
    {
        $topic = Topic::find((int)$topicId);
        if (!$topic) $this->abort(404, 'Тема не найдена.');
        $post = Post::find((int)$topicId, (int)$postId);
        if (!$post) $this->abort(404, 'Сообщение не найдено.');
        return [$topic, $post];
    }
}