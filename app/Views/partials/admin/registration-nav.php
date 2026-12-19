<?php
/**
 * Подразделы «Регистрации»: метод, запрещённые домены и параметры — отдельные
 * страницы, переключение обычными ссылками. Активный пункт подсвечен.
 */
$current = \App\Core\Request::path();
$links = [
    '/admin/registration'         => 'Метод регистрации',
    '/admin/registration/domains' => 'Запрещённые домены',
    '/admin/registration/params'  => 'Параметры регистрации',
];
?>
<nav class="flex flex-wrap gap-2 px-4 pb-4" aria-label="Разделы регистрации">
    <?php foreach ($links as $path => $label): $active = $current === $path; ?>
        <a class="flex items-center gap-2 rounded-full text-xs/5 px-4 py-2 font-medium hover:no-underline <?= $active ? 'bg-yellow-400 text-black/75' : 'border border-zinc-200 text-black/75 hover:border-yellow-500' ?>"
           href="<?= url($path) ?>" <?= $active ? 'aria-current="page"' : '' ?>><?= e($label) ?></a>
    <?php endforeach; ?>
</nav>