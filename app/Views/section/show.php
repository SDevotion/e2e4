<?php \App\Models\Reaction::primeForPairs(array_map(
    static fn (array $it): array => [(int)$it['topic_id'], (int)$it['post_id']],
    $items ?? []
)); ?>

<div class="page-head">
    <div>
        <h1 class="page-title"><?= e($section['title']) ?></h1>
        <p class="muted"><?= e($section['description'] ?? '') ?></p>
    </div>
    <?php if (!auth_check()): ?>
        <a class="btn btn--ghost" href="<?= url('/login') ?>" data-auth-open="login">Войдите, чтобы создать тему</a>
    <?php endif; ?>
</div>

<?= \App\Core\View::partial('partials/composer', ['section' => $section]) ?>

<?php if ($items === []): ?>
    <div class="bg-white border border-zinc-200 rounded-xl shadow-sm shadow-zinc-200/60 w-full overflow-hidden mb-4 p-4 text-xs/5 text-black/75 text-center">В этом разделе пока нет тем. Будьте первым!</div>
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