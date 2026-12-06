<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\Request;
use App\Core\Session;
use App\Models\ModerationLog;
use App\Models\Post;
use App\Models\Topic;
use App\Models\User;

final class PostController extends Controller
{
    private const ENCODING_ERROR = 'Текст содержит недопустимые символы: ожидается корректный UTF-8 без управляющих символов.';

    public function edit(string $topicId, string $postId): void
    {
        [$topic, $post] = $this->findPair($topicId, $postId);
        $this->requirePermissionFor('post.edit', (int)$post['author_id']);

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

        $errors = [];
        if ($isFirst && (mb_strlen($title) < 3 || mb_strlen($title) > 150)) {
            $errors[] = 'Заголовок: от 3 до 150 символов.';
        }
        if (mb_strlen(trim($body)) < 2)        $errors[] = 'Напишите текст сообщения.';
        if (mb_strlen($body) > Post::MAX_BODY) $errors[] = 'Сообщение слишком длинное: максимум ' . Post::MAX_BODY . ' символов.';

        if ($errors) {
            foreach ($errors as $error) Session::flash('error', $error);
            Session::flashOld(['title' => $title, 'body' => $body]);
            redirect($editUrl);
        }

        // Заголовок принадлежит теме: меняем его только при правке первого сообщения
        if ($isFirst && $title !== (string)$topic['title']) {
            Topic::rename((int)$topicId, $title);
        }

        Post::updateBody((int)$topicId, (int)$postId, Auth::id(), $body);
        Session::flash('success', 'Сообщение изменено.');

        redirect(topic_url(
            (int)$topicId,
            Post::pageOf((int)$topicId, (int)$postId),
            'post-' . (int)$postId
        ));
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

        Post::delete((int)$topicId, (int)$postId);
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