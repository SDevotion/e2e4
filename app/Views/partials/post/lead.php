<?php
/**
 * Первое сообщение темы — карточка ровно в том же виде, что и сообщение
 * в ленте на главной: автор (аватар + имя/дата), заголовок, текст,
 * просмотры/ответы. Действия — в dropdown справа от автора.
 * Значки закрепления/новости/горячести/опроса/закрытия — слева, вне белой карточки (2 колонки).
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
 * @var array|null $poll   данные опроса (Poll::panel), null — опроса нет
 */
$post       = $post ?? null;
$users      = $users ?? [];
$views      = (int)($views ?? 0);
$section    = $section ?? null;
$isRepeated = (bool)($isRepeated ?? false);
$poll       = $poll ?? null;

$hasBody   = $post !== null;
$authorId  = $hasBody ? (int)$post['author_id'] : (int)$topic['author_id'];
$createdAt = $hasBody ? (int)$post['created_at'] : (int)$topic['created_at'];
$author    = $users[$authorId] ?? null;
$replies   = max(0, (int)$topic['posts_count'] - 1);
$isHot     = \App\Models\HotTopics::isHot($topic);
$hasFlags  = !empty($topic['is_pinned']) || !empty($topic['is_news']) || $isHot || $poll !== null || !empty($topic['is_closed']);
?>
<div class="flex gap-4 items-start mb-4">
    <?php if ($hasFlags): ?>
        <div class="flex flex-col gap-2 py-4 -ml-12">
            <?php if ($isHot): ?>
                <span class="flex items-center justify-center w-8 h-8 bg-orange-400 rounded-full">
                    <i class="fa-solid fa-fire text-black/75 text-xs/5" title="Горячая тема"></i>
                </span>
            <?php endif; ?>
            <?php if (!empty($topic['is_pinned'])): ?>
                <span class="flex items-center justify-center w-8 h-8 bg-yellow-400 rounded-full">
                    <i class="fa-solid fa-thumbtack text-black/75 text-xs/5" title="Закреплена"></i>
                </span>
            <?php endif; ?>
            <?php if (!empty($topic['is_news'])): ?>
                <span class="flex items-center justify-center w-8 h-8 bg-yellow-400 rounded-full">
                    <i class="fa-solid fa-bullhorn text-black/75 text-xs/5" title="Новость"></i>
                </span>
            <?php endif; ?>
            <?php if ($poll !== null): ?>
                <span class="flex items-center justify-center w-8 h-8 bg-yellow-400 rounded-full">
                    <i class="fa-solid fa-square-poll-vertical text-black/75 text-xs/5" title="Есть опрос"></i>
                </span>
            <?php endif; ?>
            <?php if (!empty($topic['is_closed'])): ?>
                <span class="flex items-center justify-center w-8 h-8 bg-yellow-400 rounded-full">
                    <i class="fa-solid fa-lock text-black/75 text-xs/5" title="Закрыта"></i>
                </span>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <article class="flex flex-col bg-white border border-zinc-200 rounded-xl shadow-sm shadow-zinc-200/60 w-full overflow-hidden"<?= $hasBody ? ' id="post-' . (int)$post['id'] . '"' : '' ?>>
    <header class="flex items-center gap-2 p-4">
        <?= \App\Core\View::partial('partials/author', [
            'id'        => $authorId,
            'name'      => (string)($author['username'] ?? 'Неизвестный'),
            'createdAt' => $createdAt,
            'size'      => 'lg',
            'role'      => $author['role'] ?? null,
        ]) ?>

        <?php if ($hasBody): ?>
            <div class="flex self-start ml-auto">
                <?= \App\Core\View::partial('partials/post/menu', [
                    'topicId'    => (int)$topic['id'],
                    'postId'     => (int)$post['id'],
                    'authorId'   => $authorId,
                    'isFirst'    => true,
                    'topicTitle' => (string)$topic['title'],
                    'createdAt'  => $createdAt,
                ]) ?>
            </div>
        <?php endif; ?>
    </header>

    <h1 class="text-ms/5 text-black/75 font-medium px-4 pb-4"><?= e($topic['title']) ?></h1>

    <?php if ($hasBody): ?>
        <div class="relative px-4 mb-4 text-xs/5 text-black/75 overflow-hidden markdown"><?= $post['html'] ?></div>
        <?php if (!empty($post['updated_at'])): ?>
            <p class="text-xs/5 text-black/50 px-4 pb-4">
                Изменено <?= format_date((int)$post['updated_at']) ?>
                (<?= e($users[(int)($post['updated_by'] ?? 0)]['username'] ?? '—') ?>)
            </p>
        <?php endif; ?>
        <?= \App\Core\View::partial('partials/post/attachments', ['post' => $post, 'topicId' => (int)$topic['id'], 'postBody' => $post['body'] ?? null]) ?>
        <?= \App\Core\View::partial('partials/post/reactions', ['topic' => $topic, 'post' => $post]) ?>
    <?php endif; ?>

    <?php if ($poll !== null): ?>
        <?= \App\Core\View::partial('partials/poll/panel', ['panel' => $poll, 'topicId' => (int)$topic['id']]) ?>
    <?php endif; ?>

    <footer class="flex items-center gap-4 p-4 text-xs/5 text-black/75 border-t border-zinc-200">
        <span class="flex items-center gap-2" title="Просмотров темы"><i class="fa-solid fa-eye text-black/50"></i> <b><?= $views ?></b></span>
        <span class="flex items-center gap-2" title="Ответов в теме"><i class="fa-solid fa-comment text-black/50"></i> <b><?= $replies ?></b></span>
        <?php if ($section !== null): ?>
            <a class="hover:text-yellow-500" href="<?= url('/section/' . (int)$section['id']) ?>"><?= e($section['title']) ?></a>
        <?php endif; ?>
        <?php if (!$hasBody): ?>
            <a class="feed-item__more" href="<?= e(url(topic_url((int)$topic['id'], 1))) ?>">← К первому сообщению</a>
        <?php endif; ?>
    </footer>
    </article>
</div>