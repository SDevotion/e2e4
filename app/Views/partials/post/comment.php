<?php
/**
 * Комментарий (ответ) в теме. Все комментарии живут внутри одного блока
 * .comments — своей карточки у комментария нет.
 *
 * @var array $topic
 * @var array $post
 * @var array $users
 * @var int   $number сквозной номер сообщения
 */
$users    = $users ?? [];
$number   = (int)($number ?? 0);
$authorId = (int)$post['author_id'];
$author   = $users[$authorId] ?? null;
?>
<article class="not-last:border-b not-last:border-zinc-200" id="post-<?= (int)$post['id'] ?>">
    <header class="flex items-center gap-4 p-4">
        <?= \App\Core\View::partial('partials/author', [
            'id'        => $authorId,
            'name'      => (string)($author['username'] ?? 'Неизвестный'),
            'createdAt' => (int)$post['created_at'],
            'size'      => 'lg',
            'role'      => $author['role'] ?? null,
        ]) ?>

        <?= \App\Core\View::partial('partials/post/menu', [
            'topicId'    => (int)$topic['id'],
            'postId'     => (int)$post['id'],
            'authorId'   => $authorId,
            'isFirst'    => false,
            'topicTitle' => (string)$topic['title'],
            'createdAt'  => (int)$post['created_at'],
        ]) ?>
    </header>

    <div class="relative px-4 mb-4 text-xs/5 text-black/75 overflow-hidden markdown"><?= $post['html'] ?></div>

    <?php if (!empty($post['updated_at'])): ?>
        <p class="text-xs/5 text-black/50 px-4 pb-4">
            Изменено <?= format_date((int)$post['updated_at']) ?>
            (<?= e($users[(int)($post['updated_by'] ?? 0)]['username'] ?? '—') ?>)
        </p>
    <?php endif; ?>

    <?= \App\Core\View::partial('partials/post/attachments', ['post' => $post, 'topicId' => (int)$topic['id']]) ?>
    <?= \App\Core\View::partial('partials/post/reactions', ['topic' => $topic, 'post' => $post]) ?>
</article>