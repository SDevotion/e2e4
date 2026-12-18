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
<nav class="flex items-center gap-2 px-4 p-4 not-last:pt-0 last:pb-0">
    <?php if ($current > 1): ?>
        <a class="px-4 py-2 border border-zinc-200 rounded-xl bg-white text-xs/5 text-black/75 hover:border-yellow-500" href="<?= e(\App\Core\Paginator::url($current - 1)) ?>"><i class="fa-solid fa-arrow-left"></i></a>
    <?php endif; ?>

    <?php foreach ($numbers as $number): ?>
        <?php if ($previous && $number - $previous > 1): ?><span class="px-4 py-2 text-xs/5 text-black/75">...</span><?php endif; ?>
        <?php if ($number === $current): ?>
            <span class="px-4 py-2 rounded-xl bg-yellow-400 text-xs/5 text-black/75"><?= $number ?></span>
        <?php else: ?>
            <a class="px-4 py-2 border border-zinc-200 rounded-xl bg-white text-xs/5 text-black/75 hover:border-yellow-500" href="<?= e(\App\Core\Paginator::url($number)) ?>"><?= $number ?></a>
        <?php endif; ?>
        <?php $previous = $number; ?>
    <?php endforeach; ?>

    <?php if ($current < $last): ?>
        <a class="px-4 py-2 border border-zinc-200 rounded-xl bg-white text-xs/5 text-black/75 hover:border-yellow-500" href="<?= e(\App\Core\Paginator::url($current + 1)) ?>"><i class="fa-solid fa-arrow-right"></i></a>
    <?php endif; ?>
    <span class="text-xs/5 text-black/50 ml-auto">Всего: <?= (int)$pagination['total'] ?></span>
</nav>
<?php endif; ?>