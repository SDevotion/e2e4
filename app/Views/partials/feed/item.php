<?php
/**
 * Карточка темы — общая для главной, раздела и непрочитанных.
 * Текст — рендер Markdown (как в теме), превью обрезается по высоте в CSS.
 * Значки закрепления/новости/горячести/опроса/закрытия и бейдж «Новое» — слева,
 * вне белой карточки (2 колонки).
 *
 * Под превью — секция вложений последнего сообщения и секция опроса темы:
 * те же партиалы, что на странице темы (post/attachments, poll/panel).
 * У новостной темы (is_news) контент карточки — стартовое сообщение (Feed).
 *
 * @var array  $item
 * @var array  $reads
 * @var int    $readsBaseline
 * @var string $moreLabel подпись ссылки перехода
 */
$reads         = $reads ?? [];
$readsBaseline = (int)($readsBaseline ?? 0);
$moreLabel     = (string)($moreLabel ?? 'Читать →');
$isUnread      = auth_check() && \App\Models\Reads::isUnread($item['topic'], $reads, $readsBaseline);
$hasFlags      = $isUnread || !empty($item['is_pinned']) || !empty($item['is_news']) || !empty($item['is_hot']) || !empty($item['is_poll']) || !empty($item['is_closed']);
?>
<div class="flex gap-4 items-start">
    <?php if ($hasFlags): ?>
        <div class="flex flex-col gap-2 py-4 -ml-12">
            <?php if ($isUnread): ?>
                <span class="flex items-center justify-center w-8 h-8 bg-slate-400 rounded-full">
                    <i class="fa-solid fa-message text-xs/5 text-white" title="Есть непрочитанные"></i>
                </span>
            <?php endif; ?>
            <?php if (!empty($item['is_hot'])): ?>
                <span class="flex items-center justify-center w-8 h-8 bg-orange-400 rounded-full">
                    <i class="fa-solid fa-fire text-xs/5 text-black/75" title="Горячая тема"></i>
                </span>
            <?php endif; ?>
            <?php if (!empty($item['is_pinned'])): ?>
                <span class="flex items-center justify-center w-8 h-8 bg-yellow-400 rounded-full">
                    <i class="fa-solid fa-thumbtack text-xs/5 text-black/75" title="Закреплена"></i>
                </span>
            <?php endif; ?>
            <?php if (!empty($item['is_news'])): ?>
                <span class="flex items-center justify-center w-8 h-8 bg-yellow-400 rounded-full">
                    <i class="fa-solid fa-bullhorn text-xs/5 text-black/75" title="Новость"></i>
                </span>
            <?php endif; ?>
            <?php if (!empty($item['is_poll'])): ?>
                <span class="flex items-center justify-center w-8 h-8 bg-yellow-400 rounded-full">
                    <i class="fa-solid fa-square-poll-vertical text-xs/5 text-black/75" title="Есть опрос"></i>
                </span>
            <?php endif; ?>
            <?php if (!empty($item['is_closed'])): ?>
                <span class="flex items-center justify-center w-8 h-8 bg-yellow-400 rounded-full">
                    <i class="fa-solid fa-lock text-xs/5 text-black/75" title="Закрыта"></i>
                </span>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <article class="flex flex-col bg-white border border-zinc-200 rounded-xl shadow-sm shadow-zinc-200/60 w-full overflow-hidden">
    <header class="flex items-center gap-2 p-4">
        <?= \App\Core\View::partial('partials/author', [
            'id'        => (int)$item['author_id'],
            'name'      => (string)$item['author_name'],
            'createdAt' => (int)$item['created_at'],
            'size'      => 'lg',
        ]) ?>
    </header>

    <h2 class="text-ms/5 text-black/75 font-medium px-4 pb-4">
        <a class="hover:text-yellow-500" href="<?= e(url($item['url'])) ?>"><?= e($item['title']) ?></a>
    </h2>

    <?php if ($item['excerpt'] !== ''): ?>
        <div class="relative max-h-50 px-4 mb-4 text-xs/5 text-black/75 overflow-hidden markdown"><?= $item['excerpt'] ?></div>
    <?php endif; ?>

    <?php if ((int)$item['post_id'] > 0): ?>
        <?= \App\Core\View::partial('partials/post/attachments', [
            'post'     => ['id' => (int)$item['post_id']],
            'topicId'  => (int)$item['topic_id'],
            'returnTo' => (string)$item['url'],
        ]) ?>
        <?= \App\Core\View::partial('partials/post/reactions', [
            'topic'    => ['id' => (int)$item['topic_id'], 'is_closed' => !empty($item['is_closed'])],
            'post'     => ['id' => (int)$item['post_id'], 'author_id' => (int)$item['author_id']],
            'returnTo' => '/topic/' . (int)$item['topic_id'],
        ]) ?>
    <?php endif; ?>

    <?php if (!empty($item['poll'])): ?>
        <?= \App\Core\View::partial('partials/poll/panel', [
            'panel'   => $item['poll'],
            'topicId' => (int)$item['topic_id'],
            'domId'   => 'poll-' . (int)$item['topic_id'],
        ]) ?>
    <?php endif; ?>

    <footer class="flex items-center gap-4 p-4 text-xs/5 text-black/75 border-t border-zinc-200">
        <span class="flex items-center gap-2" title="Просмотров темы"><i class="fa-solid fa-eye text-black/50"></i> <b><?= (int)$item['views'] ?></b></span>
        <span class="flex items-center gap-2" title="Ответов в теме"><i class="fa-solid fa-comment text-black/50"></i> <b><?= (int)$item['replies'] ?></b></span>
        <?php if ($item['section_title'] !== ''): ?>
            <a class="hover:text-yellow-500" href="<?= url('/section/' . (int)$item['section_id']) ?>"><?= e($item['section_title']) ?></a>
        <?php endif; ?>
        <a class="text-xs/5 text-black/75 ml-auto hover:text-yellow-500" href="<?= e(url($item['url'])) ?>"><?= e($moreLabel) ?></a>
    </footer>
    </article>
</div>