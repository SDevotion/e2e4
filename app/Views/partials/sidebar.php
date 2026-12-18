<?php
/** @var array $nav */
/** @var array $authors */
/** @var int $currentSection */
/** @var int $currentCategory */
$nav             = $nav ?? [];
$authors         = $authors ?? [];
$currentSection  = (int)($currentSection ?? 0);
$currentCategory = (int)($currentCategory ?? 0);
?>
<aside class="flex flex-col gap-4 col-span-1" data-current-category="<?= $currentCategory ?>">

    <section class="flex flex-col bg-white border border-zinc-200 rounded-xl shadow-sm shadow-zinc-200/60 overflow-hidden">
        <h2 class="p-4 text-sm/5 font-medium">Разделы форума</h2>

        <?php if ($nav === []): ?>
            <div class="side-empty">Разделов пока нет.</div>
        <?php else: ?>
            <?php foreach ($nav as $category): ?>
                <details class="not-last:border-b not-last:border-zinc-200" data-cat="<?= (int)$category['id'] ?>" open>
                    <summary class="flex items-center gap-2 p-4 cursor-pointer hover:bg-zinc-100">
                        <i class="fa-solid fa-caret-right text-xs/5 text-black/50" aria-hidden="true"></i>
                        <span class="font-medium text-xs/5 text-black/75"><?= e($category['title']) ?></span>
                        <span class="text-xs/5 text-black/50 ml-auto"><?= (int)$category['topics'] ?></span>
                    </summary>

                    <?php if ($category['sections'] === []): ?>
                        <div class="side-empty">В категории нет разделов.</div>
                    <?php else: ?>
                        <ul>
                            <?php foreach ($category['sections'] as $section): ?>
                                <li>
                                    <a class="flex items-center gap-4 p-4 <?= $currentSection === (int)$section['id'] ? 'bg-yellow-400 font-medium text-black/75' : 'hover:bg-zinc-100' ?>"
                                       href="<?= url('/section/' . (int)$section['id']) ?>">
                                        <span class="text-xs/5 text-black/75"><?= e($section['title']) ?></span>
                                        <span class="text-xs/5 text-black/50 ml-auto"><?= (int)$section['topics'] ?></span>
                                    </a>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </details>
            <?php endforeach; ?>
        <?php endif; ?>
    </section>

    <section class="flex flex-col bg-white border border-zinc-200 rounded-xl shadow-sm shadow-zinc-200/60 overflow-hidden">
        <h2 class="p-4 text-sm/5 font-medium">Топ авторов</h2>

        <?php if ($authors === []): ?>
            <div class="side-empty">Тем пока никто не создавал.</div>
        <?php else: ?>
            <ol>
                <?php foreach ($authors as $i => $author): ?>
                    <li class="flex items-center gap-2 p-4 hover:bg-zinc-100">
                        <span class="avatar avatar--sm" style="<?= avatar_style((string)$author['username']) ?>">
                            <?= e(mb_strtoupper(mb_substr((string)$author['username'], 0, 1))) ?>
                        </span>
                        <a class="text-xs/5 text-black/75 font-medium" href="<?= url('/user/' . (int)$author['id']) ?>">
                            <?= e($author['username']) ?>
                        </a>
                        <span class="text-xs/5 text-black/50 ml-auto"><?= (int)$author['topics_count'] ?> тем</span>
                    </li>
                <?php endforeach; ?>
            </ol>
        <?php endif; ?>
    </section>

</aside>