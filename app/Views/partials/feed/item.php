<?php
/**
 * Карточка темы — общая для главной, раздела и непрочитанных.
 * Текст — рендер Markdown (как в теме), превью обрезается по высоте в CSS.
 * Значки закрепления/закрытия — слева, вне белой карточки (2 колонки).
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
$hasFlags      = !empty($item['is_pinned']) || !empty($item['is_closed']);
?>
<div class="feed-row<?= $hasFlags ? ' feed-row--flagged' : '' ?>">
    <?php if ($hasFlags): ?>
        <div class="feed-row__flags">
            <?php if (!empty($item['is_pinned'])): ?><i class="fa-solid fa-thumbtack feed-flag" title="Закреплена"></i><?php endif; ?>
            <?php if (!empty($item['is_closed'])): ?><i class="fa-solid fa-lock feed-flag" title="Закрыта"></i><?php endif; ?>
        </div>
    <?php endif; ?>
    <article class="card feed-item">
    <header class="feed-item__head">
        <?= \App\Core\View::partial('partials/author', [
            'id'        => (int)$item['author_id'],
            'name'      => (string)$item['author_name'],
            'createdAt' => (int)$item['created_at'],
            'size'      => 'lg',
        ]) ?>

        <div class="feed-item__tools">
            <?php if ($isUnread): ?><span class="badge badge--unread" title="Есть непрочитанные">новые</span><?php endif; ?>
        </div>
    </header>

    <h2 class="feed-item__title">
        <a href="<?= e(url($item['url'])) ?>"><?= e($item['title']) ?></a>
    </h2>

    <?php if ($item['excerpt'] !== ''): ?>
        <div class="feed-item__text markdown"><?= $item['excerpt'] ?></div>
    <?php endif; ?>

    <footer class="feed-item__meta">
        <span class="feed-item__stat" title="Просмотров темы"><i class="fa-solid fa-eye"></i> <b><?= (int)$item['views'] ?></b></span>
        <span class="feed-item__stat" title="Ответов в теме"><i class="fa-solid fa-comment"></i> <b><?= (int)$item['replies'] ?></b></span>
        <?php if ($item['section_title'] !== ''): ?>
            <a href="<?= url('/section/' . (int)$item['section_id']) ?>"><?= e($item['section_title']) ?></a>
        <?php endif; ?>
        <a class="feed-item__more" href="<?= e(url($item['url'])) ?>"><?= e($moreLabel) ?></a>
    </footer>
    </article>
</div>
