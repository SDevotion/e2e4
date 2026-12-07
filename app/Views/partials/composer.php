<?php
/**
 * Быстрая публикация темы — общий блок для главной и раздела.
 *
 * Строка «Что нового, username?» — это само поле заголовка: фокус/клик по нему
 * раскрывает остальные поля (раздел → первое сообщение), заголовок остаётся
 * на месте. Кнопка «Опубликовать» — справа под строкой; в свёрнутом виде она
 * раскрывает форму (app.js). Без JS форма показана целиком и работает.
 *
 * @var array|null $section раздел страницы: тема создаётся в нём, выбор раздела скрыт;
 *                          null (главная) — показываем селект раздела.
 */
$section = $section ?? null;
$user    = auth_user();

if ($user === null || !can('topic.create') || !can('post.create')) return;

$username   = (string)$user['username'];
$isOpen     = old('composer') === '1';
$oldSection = (int)old('section_id', '0');
$returnTo   = $section !== null ? '/section/' . (int)$section['id'] : '/';
$categories = $section === null ? \App\Models\Category::all() : [];
$grouped    = $section === null ? \App\Models\Section::grouped() : [];

// На главной без разделов публиковать некуда — блок не показываем.
if ($section === null && $grouped === []) return;
?>
<section class="card composer<?= $isOpen ? ' is-open' : '' ?>" data-composer>
    <form method="post" action="<?= url('/new-topic') ?>" data-editor-form>
        <?= csrf_field() ?>
        <input type="hidden" name="return_to" value="<?= e($returnTo) ?>">
        <?php if ($section !== null): ?>
            <input type="hidden" name="section_id" value="<?= (int)$section['id'] ?>">
        <?php endif; ?>

        <div class="composer__head">
            <span class="avatar avatar--lg" style="<?= avatar_style($username) ?>">
                <?= e(mb_strtoupper(mb_substr($username, 0, 1))) ?>
            </span>
            <div class="field composer__title">
                <input id="composer-title" type="text" name="title" value="<?= old('title') ?>"
                       required minlength="3" maxlength="150"
                       placeholder="Что нового, <?= e($username) ?>?"
                       aria-label="Заголовок темы" data-composer-title>
            </div>
        </div>

        <div class="composer__fields" data-composer-fields>
            <?php if ($section === null): ?>
                <div class="field">
                    <label for="composer-section">Раздел для публикации</label>
                    <select id="composer-section" name="section_id" required>
                        <option value="" disabled<?= $oldSection === 0 ? ' selected' : '' ?>>Выберите раздел…</option>
                        <?php foreach ($categories as $category): ?>
                            <optgroup label="<?= e($category['title']) ?>">
                                <?php foreach ($grouped[(int)$category['id']] ?? [] as $item): ?>
                                    <option value="<?= (int)$item['id'] ?>"<?= (int)$item['id'] === $oldSection ? ' selected' : '' ?>>
                                        <?= e($item['title']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </optgroup>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>

            <div class="field">
                <label for="composer-body">Первое сообщение</label>
                <textarea id="composer-body" name="body" data-easymde placeholder="Текст в формате Markdown…"><?= old('body') ?></textarea>
            </div>

            <?php if (can('topic.pin') || can('topic.close')): ?>
                <div class="field composer__options">
                    <?php if (can('topic.pin')): ?>
                        <label class="check">
                            <input type="checkbox" name="is_pinned" value="1"<?= old('is_pinned') === '1' ? ' checked' : '' ?>>
                            Закрепить тему
                        </label>
                    <?php endif; ?>
                    <?php if (can('topic.close')): ?>
                        <label class="check">
                            <input type="checkbox" name="is_closed" value="1"<?= old('is_closed') === '1' ? ' checked' : '' ?>>
                            Закрыть тему
                        </label>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>

        <div class="form-actions composer__actions">
            <button class="btn btn--ghost" type="button" data-composer-close hidden>Свернуть</button>
            <button class="btn btn--primary" type="submit">Опубликовать</button>
        </div>
    </form>
</section>