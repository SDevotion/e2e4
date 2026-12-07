<div class="page-head">
    <div>
        <h1 class="page-title">Новые сообщения</h1>
        <p class="muted">Закреплённые темы — сверху, остальные — по последнему сообщению.</p>
    </div>
</div>

<?= \App\Core\View::partial('partials/composer') ?>

<?php if ($items === []): ?>
    <div class="card empty">Сообщений пока нет — создайте первую тему в разделе.</div>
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