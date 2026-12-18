<?php
/**
 * Хлебные крошки. Цепочку строит App\ViewModels\Breadcrumbs по текущему адресу,
 * рисует её шапка: partials/header.php (каркас один на форум и админку).
 * Пустая цепочка — блока нет (неизвестный адрес, страницы ошибок).
 * На главных цепочка состоит из одного пункта — текущей страницы без ссылки.
 *
 * @var array $crumbs список [['title' => название, 'url' => путь|null], ...]
 */
$crumbs = $crumbs ?? [];
if ($crumbs === []) return;
$last = count($crumbs) - 1;
?>
<nav class="flex flex-wrap items-center gap-2 text-xs/5 text-black/50" aria-label="Хлебные крошки">
    <?php foreach ($crumbs as $i => $crumb): ?>
        <?php if ($i > 0): ?>
            <span aria-hidden="true">›</span>
        <?php endif; ?>
        <?php if ($i === $last || $crumb['url'] === null): ?>
            <span class="text-black/75 font-medium overflow-hidden" aria-current="page"><?= e($crumb['title']) ?></span>
        <?php else: ?>
            <a class="overflow-hidden hover:text-yellow-500" href="<?= e(url($crumb['url'])) ?>"><?= e($crumb['title']) ?></a>
        <?php endif; ?>
    <?php endforeach; ?>
</nav>