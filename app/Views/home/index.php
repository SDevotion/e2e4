<?php \App\Models\Reaction::primeForPairs(array_map(
    static fn (array $it): array => [(int)$it['topic_id'], (int)$it['post_id']],
    $items ?? []
)); ?>

<?= \App\Core\View::partial('partials/composer') ?>

<?php if ($items === []): ?>
    <div class="card empty">Сообщений пока нет — создайте первую тему в разделе.</div>
<?php else: ?>
    <div class="flex flex-col gap-4">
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