<?php if ($pagination['pages'] > 1): ?>
<?php
$current = (int)$pagination['page'];
$last = (int)$pagination['pages'];
$numbers = [1];
for ($i = max(2, $current - 2); $i <= min($last - 1, $current + 2); $i++) $numbers[] = $i;
if ($last > 1) $numbers[] = $last;
$numbers = array_values(array_unique($numbers));
sort($numbers);
$previous = 0;
?>
<nav class="pagination">
    <?php if ($current > 1): ?>
        <a class="pagination__link" href="<?= e(\App\Core\Paginator::url($current - 1)) ?>"><i class="fa-solid fa-arrow-left"></i></a>
    <?php endif; ?>

    <?php foreach ($numbers as $number): ?>
        <?php if ($previous && $number - $previous > 1): ?><span class="pagination__gap">…</span><?php endif; ?>
        <?php if ($number === $current): ?>
            <span class="pagination__link is-active"><?= $number ?></span>
        <?php else: ?>
            <a class="pagination__link" href="<?= e(\App\Core\Paginator::url($number)) ?>"><?= $number ?></a>
        <?php endif; ?>
        <?php $previous = $number; ?>
    <?php endforeach; ?>

    <?php if ($current < $last): ?>
        <a class="pagination__link" href="<?= e(\App\Core\Paginator::url($current + 1)) ?>"><i class="fa-solid fa-arrow-right"></i></a>
    <?php endif; ?>
    <span class="pagination__total muted">всего <?= (int)$pagination['total'] ?></span>
</nav>
<?php endif; ?>
