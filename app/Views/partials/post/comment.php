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
<article class="comment" id="post-<?= (int)$post['id'] ?>">
    <header class="comment__head">
        <?= \App\Core\View::partial('partials/author', [
            'id'        => $authorId,
            'name'      => (string)($author['username'] ?? 'Неизвестный'),
            'createdAt' => (int)$post['created_at'],
            'size'      => 'md',
            'role'      => $author['role'] ?? null,
        ]) ?>

        <span class="comment__num">#<?= $number ?></span>

        <?= \App\Core\View::partial('partials/post/menu', [
            'topicId'  => (int)$topic['id'],
            'postId'   => (int)$post['id'],
            'authorId' => $authorId,
            'isFirst'  => false,
        ]) ?>
    </header>

    <div class="comment__body markdown"><?= $post['html'] ?></div>

    <?php if (!empty($post['updated_at'])): ?>
        <p class="post-edited muted">
            изменено <?= format_date((int)$post['updated_at']) ?>
            · <?= e($users[(int)($post['updated_by'] ?? 0)]['username'] ?? '—') ?>
        </p>
    <?php endif; ?>
</article>
