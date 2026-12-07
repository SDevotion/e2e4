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
<aside class="layout__sidebar" data-current-category="<?= $currentCategory ?>">

    <section class="side-block">
        <h2 class="side-block__title">Разделы форума</h2>

        <?php if ($nav === []): ?>
            <div class="side-empty">Разделов пока нет.</div>
        <?php else: ?>
            <?php foreach ($nav as $category): ?>
                <details class="side-cat" data-cat="<?= (int)$category['id'] ?>" open>
                    <summary>
                        <i class="fa-solid fa-caret-right side-cat__caret" aria-hidden="true"></i>
                        <span class="side-cat__title"><?= e($category['title']) ?></span>
                        <span class="side-cat__count"><?= (int)$category['topics'] ?></span>
                    </summary>

                    <?php if ($category['sections'] === []): ?>
                        <div class="side-empty">В категории нет разделов.</div>
                    <?php else: ?>
                        <ul class="side-sections">
                            <?php foreach ($category['sections'] as $section): ?>
                                <li>
                                    <a class="<?= $currentSection === (int)$section['id'] ? 'is-active' : '' ?>"
                                       href="<?= url('/section/' . (int)$section['id']) ?>">
                                        <span class="side-sections__title"><?= e($section['title']) ?></span>
                                        <span class="side-sections__count"><?= (int)$section['topics'] ?></span>
                                    </a>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </details>
            <?php endforeach; ?>
        <?php endif; ?>
    </section>

    <section class="side-block">
        <h2 class="side-block__title">Топ авторов</h2>

        <?php if ($authors === []): ?>
            <div class="side-empty">Тем пока никто не создавал.</div>
        <?php else: ?>
            <ol class="side-authors">
                <?php foreach ($authors as $i => $author): ?>
                    <li>
                        <span class="side-authors__rank"><?= $i + 1 ?></span>
                        <span class="avatar avatar--sm" style="<?= avatar_style((string)$author['username']) ?>">
                            <?= e(mb_strtoupper(mb_substr((string)$author['username'], 0, 1))) ?>
                        </span>
                        <a class="side-authors__name" href="<?= url('/user/' . (int)$author['id']) ?>">
                            <?= e($author['username']) ?>
                        </a>
                        <span class="side-authors__count"><?= (int)$author['topics_count'] ?> тем</span>
                    </li>
                <?php endforeach; ?>
            </ol>
        <?php endif; ?>
    </section>

</aside>
