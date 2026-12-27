<?php \App\Models\Reaction::primeForPairs(array_map(
    static fn (array $it): array => [(int)$it['topic_id'], (int)$it['post_id']],
    $items ?? []
)); ?>

<div class="page-head">
    <div>
        <h1 class="page-title">Непрочитанные темы</h1>
        <p class="muted">Темы, где есть сообщения, которые вы ещё не читали. Клик по теме ведёт на первое непрочитанное сообщение.</p>
    </div>
    <?php if ($total > 0): ?>
        <div class="row-actions">
            <span class="badge badge--unread">тем: <?= (int)$total ?></span>
            <form method="post" action="<?= url('/unread/mark-all') ?>" class="inline">
                <?= csrf_field() ?>
                <button class="btn btn--ghost" type="submit">✓ Отметить всё прочитанным</button>
            </form>
        </div>
    <?php endif; ?>
</div>

<?php if ($items === []): ?>
    <div class="card empty">Всё прочитано — непрочитанных тем нет 🎉</div>
<?php else: ?>
    <div class="feed">
        <?php foreach ($items as $item): ?>
            <?= \App\Core\View::partial('partials/feed/item', [
                'item'          => $item,
                'reads'         => $reads ?? [],
                'readsBaseline' => $readsBaseline ?? 0,
                'moreLabel'     => 'К непрочитанным →',
            ]) ?>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<?= paginate_links($pagination) ?>