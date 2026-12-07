<?php
/**
 * Первое сообщение темы — карточка ровно в том же виде, что и сообщение
 * в ленте на главной: автор (аватар + имя/дата), заголовок, текст,
 * просмотры/ответы. Действия — в dropdown справа от автора.
 * Значки закрепления/закрытия — слева, вне белой карточки (2 колонки).
 *
 * Показывается на КАЖДОЙ странице темы. Если страница не первая,
 * помечаем карточку бейджем «начало темы», чтобы не путать с ответами.
 * $post === null остаётся только для темы без сообщений.
 *
 * @var array      $topic
 * @var array|null $post
 * @var array      $users
 * @var int        $views
 * @var array|null $section
 * @var bool       $isRepeated
 */
$post       = $post ?? null;
$users      = $users ?? [];
$views      = (int)($views ?? 0);
$section    = $section ?? null;
$isRepeated = (bool)($isRepeated ?? false);

$hasBody   = $post !== null;
$authorId  = $hasBody ? (int)$post['author_id'] : (int)$topic['author_id'];
$createdAt = $hasBody ? (int)$post['created_at'] : (int)$topic['created_at'];
$author    = $users[$authorId] ?? null;
$replies   = max(0, (int)$topic['posts_count'] - 1);
$hasFlags  = !empty($topic['is_pinned']) || !empty($topic['is_closed']);
?>
<div class="feed-row<?= $hasFlags ? ' feed-row--flagged' : '' ?>">
    <?php if ($hasFlags): ?>
        <div class="feed-row__flags">
            <?php if (!empty($topic['is_pinned'])): ?><i class="fa-solid fa-thumbtack feed-flag" title="Закреплена"></i><?php endif; ?>
            <?php if (!empty($topic['is_closed'])): ?><i class="fa-solid fa-lock feed-flag" title="Закрыта"></i><?php endif; ?>
        </div>
    <?php endif; ?>
    <article class="card feed-item post-lead"<?= $hasBody ? ' id="post-' . (int)$post['id'] . '"' : '' ?>>
    <header class="feed-item__head">
        <?= \App\Core\View::partial('partials/author', [
            'id'        => $authorId,
            'name'      => (string)($author['username'] ?? 'Неизвестный'),
            'createdAt' => $createdAt,
            'size'      => 'lg',
            'role'      => $author['role'] ?? null,
        ]) ?>

        <div class="feed-item__tools">
            <?php if ($isRepeated): ?><span class="badge" title="Первое сообщение темы">начало темы</span><?php endif; ?>
            <?php if ($hasBody): ?>
                <?= \App\Core\View::partial('partials/post/menu', [
                    'topicId'  => (int)$topic['id'],
                    'postId'   => (int)$post['id'],
                    'authorId' => $authorId,
                    'isFirst'  => true,
                ]) ?>
            <?php endif; ?>
        </div>
    </header>

    <h1 class="feed-item__title"><?= e($topic['title']) ?></h1>

    <?php if ($hasBody): ?>
        <div class="markdown"><?= $post['html'] ?></div>
        <?php if (!empty($post['updated_at'])): ?>
            <p class="post-edited muted">
                изменено <?= format_date((int)$post['updated_at']) ?>
                · <?= e($users[(int)($post['updated_by'] ?? 0)]['username'] ?? '—') ?>
            </p>
        <?php endif; ?>
    <?php endif; ?>

    <footer class="feed-item__meta">
        <span class="feed-item__stat" title="Просмотров темы"><i class="fa-solid fa-eye"></i> <b><?= $views ?></b></span>
        <span class="feed-item__stat" title="Ответов в теме"><i class="fa-solid fa-comment"></i> <b><?= $replies ?></b></span>
        <?php if ($section !== null): ?>
            <a href="<?= url('/section/' . (int)$section['id']) ?>"><?= e($section['title']) ?></a>
        <?php endif; ?>
        <?php if (!$hasBody): ?>
            <a class="feed-item__more" href="<?= e(url(topic_url((int)$topic['id'], 1))) ?>">← К первому сообщению</a>
        <?php endif; ?>
    </footer>
    </article>
</div>
