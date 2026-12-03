<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\Request;
use App\Core\Session;
use App\Models\Post;
use App\Models\Topic;

final class PostController extends Controller
{
    public function edit(string $topicId, string $postId): void
    {
        [$topic, $post] = $this->findPair($topicId, $postId);
        $this->requirePermissionFor('post.edit', (int)$post['author_id']);

        $this->view('post/edit', [
            'title' => 'Редактирование сообщения',
            'topic' => $topic,
            'post'  => $post,
            'page'  => Post::pageOf((int)$topicId, (int)$postId),
        ]);
    }

    public function update(string $topicId, string $postId): void
    {
        [$topic, $post] = $this->findPair($topicId, $postId);
        $this->requirePermissionFor('post.edit', (int)$post['author_id']);

        $editUrl = '/topic/' . $topicId . '/post/' . $postId . '/edit';
        $this->throttle('post.edit', 20, 60, $editUrl, (string)Auth::id());

        $body = rtrim(Request::input('body'));
        if (mb_strlen(trim($body)) < 2) {
            Session::flash('error', 'Напишите текст сообщения.');
            Session::flashOld(['body' => $body]);
            redirect($editUrl);
        }
        if (mb_strlen($body) > Post::MAX_BODY) {
            Session::flash('error', 'Сообщение слишком длинное: максимум ' . Post::MAX_BODY . ' символов.');
            Session::flashOld(['body' => mb_substr($body, 0, Post::MAX_BODY)]);
            redirect($editUrl);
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