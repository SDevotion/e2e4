<?php
/**
 * Быстрая публикация темы — общий блок для главной и раздела.
 *
 * Строка «Что нового, username?» — это само поле заголовка: фокус/клик по нему
 * раскрывает остальные поля (раздел → первое сообщение), заголовок остаётся
 * на месте. Кнопка «Опубликовать» — справа под строкой; в свёрнутом виде она
 * раскрывает форму (app.js). Сворачивание — клик вне формы или Esc (как у формы
 * ответа), набранный текст сохраняется. Форма отдаётся свёрнутой —
 * JS обязателен.
 *
 * Слева от «Опубликовать» — кнопка «Опрос» с модальным окном (partials/poll/builder):
 * опрос уезжает на сервер вместе с темой.
 *
 * Рядом — кнопка «Вложения» (partials/attachment/button): файлы загружаются
 * сразу, их id уезжают вместе с темой; и кнопка «Отложенная публикация»
 * (partials/schedule/picker).
 *
 * Флаги темы (по правам): «Закрепить тему» (topic.pin), «Закрыть тему»
 * (topic.close), «Новостная тема» (topic.news) — карточка новости в ленте
 * всегда показывает стартовое сообщение.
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
<section class="flex flex-col bg-white border border-zinc-200 rounded-xl shadow-sm shadow-zinc-200/60 w-full overflow-hidden mb-4<?= $isOpen ? ' is-open' : '' ?>" data-composer>
    <form method="post" action="<?= url('/new-topic') ?>" data-editor-form>
        <?= csrf_field() ?>
        <input type="hidden" name="return_to" value="<?= e($returnTo) ?>">
        <?php if ($section !== null): ?>
            <input type="hidden" name="section_id" value="<?= (int)$section['id'] ?>">
        <?php endif; ?>

        <div class="flex items-center gap-2 p-4 border-b border-zinc-200">
            <?php [$titleMin, $titleMax] = \App\Models\Post::titleLimits(); ?>
            <input id="composer-title" class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white" type="text" name="title" value="<?= old('title') ?>"
                       required minlength="<?= (int)$titleMin ?>" maxlength="<?= (int)$titleMax ?>"
                       placeholder="Что нового, <?= e($username) ?>?"
                       aria-label="Заголовок темы" data-composer-title>
        </div>

        <div class="flex flex-col" data-composer-fields<?= $isOpen ? '' : ' hidden' ?>>
            <?php if ($section === null): ?>
                <div class="p-4 border-b border-zinc-200">
                    <select id="composer-section" class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white" name="section_id" required<?= $isOpen ? '' : ' disabled' ?>>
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

            <div class="p-4 border-b border-zinc-200">
                <textarea id="composer-body" name="body" data-easymde placeholder="Текст в формате Markdown…"><?= old('body') ?></textarea>
            </div>

            <?php if (can('topic.pin') || can('topic.close') || can('topic.news')): ?>
                <div class="flex gap-4 p-4 border-b border-zinc-200">
                    <?php if (can('topic.pin')): ?>
                        <label class="flex items-center gap-2 text-xs/5 text-black/75">
                            <input type="checkbox" name="is_pinned" value="1"<?= old('is_pinned') === '1' ? ' checked' : '' ?>>
                            Закрепить тему
                        </label>
                    <?php endif; ?>
                    <?php if (can('topic.close')): ?>
                        <label class="flex items-center gap-2 text-xs/5 text-black/75">
                            <input type="checkbox" name="is_closed" value="1"<?= old('is_closed') === '1' ? ' checked' : '' ?>>
                            Закрыть тему
                        </label>
                    <?php endif; ?>
                    <?php if (can('topic.news')): ?>
                        <label class="flex items-center gap-2 text-xs/5 text-black/75">
                            <input type="checkbox" name="is_news" value="1"<?= old('is_news') === '1' ? ' checked' : '' ?>>
                            Новостная тема
                        </label>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>

        <div class="flex flex-wrap items-center gap-2 p-4">
            <?= \App\Core\View::partial('partials/poll/builder') ?>
            <?= \App\Core\View::partial('partials/attachment/button') ?>
            <?= \App\Core\View::partial('partials/schedule/picker') ?>
            <button class="flex rounded-full bg-yellow-400 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer ml-auto hover:bg-yellow-500 hover:no-underline" type="submit">Опубликовать</button>
        </div>
    </form>
</section>