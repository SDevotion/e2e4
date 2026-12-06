<nav class="breadcrumbs"><a href="<?= url('/') ?>">Форум</a> <span>›</span> <?= e($section['title']) ?></nav>

<div class="page-head">
    <div>
        <h1 class="page-title"><?= e($section['title']) ?></h1>
        <p class="muted"><?= e($section['description'] ?? '') ?></p>
    </div>
    <?php if (!auth_check()): ?>
        <a class="btn btn--ghost" href="<?= url('/login') ?>">Войдите, чтобы создать тему</a>
    <?php elseif (can('topic.create') && can('post.create')): ?>
        <a class="btn btn--primary" href="<?= url('/section/' . $section['id'] . '/new-topic') ?>">＋ Создать тему</a>
    <?php endif; ?>
</div>

<?php if ($items === []): ?>
    <div class="card empty">В этом разделе пока нет тем. Будьте первым!</div>
<?php else: ?>
    <div class="feed">
        <?php foreach ($items as $item): ?>
            <?= \App\Core\View::partial('partials/feed/item', [
                'item'          => $item,
                'reads'         => $reads ?? [],
                'readsBaseline' => $readsBaseline ?? 0,
            ]) ?>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<?= paginate_links($pagination) ?>