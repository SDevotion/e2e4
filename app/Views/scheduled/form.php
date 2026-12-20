<?php
/**
 * Правка отложенной публикации. Для темы — заголовок, раздел, текст, опрос,
 * флаги и время; для отложенного ответа — только текст и время (тема-цель
 * показана ссылкой и не меняется). Планировщик в режиме required.
 *
 * @var array  $item
 * @var array  $categories
 * @var array  $grouped
 * @var string $returnTo
 */
$isPost     = \App\Models\ScheduledTopic::isPost($item);
$oldSection = (int)old('section_id', (string)$item['section_id']);
$target     = $isPost ? \App\Models\Topic::find((int)$item['target_topic_id']) : null;
?>
<h1 class="page-title">Отложенная публикация #<?= (int)$item['id'] ?></h1>

<section class="card form-card form-card--wide">
    <form method="post" action="<?= url('/scheduled/' . (int)$item['id'] . '/edit') ?>" data-editor-form>
        <?= csrf_field() ?>
        <input type="hidden" name="return_to" value="<?= e($returnTo) ?>">

        <?php if ($isPost): ?>
            <div class="field">
                <label>Тема</label>
                <?php if ($target): ?>
                    <a href="<?= e(url(topic_url((int)$target['id'], 1))) ?>"><?= e($target['title']) ?></a>
                <?php else: ?>
                    <span class="muted">удалена</span>
                <?php endif; ?>
                <small class="muted">Отложенный ответ будет добавлен в эту тему.</small>
            </div>
        <?php else: ?>
            <div class="field">
                <label for="scheduled-title">Заголовок</label>
                <?php [$titleMin, $titleMax] = \App\Models\Post::titleLimits(); ?>
                <input id="scheduled-title" type="text" name="title" value="<?= old('title', (string)$item['title']) ?>"
                       required minlength="<?= (int)$titleMin ?>" maxlength="<?= (int)$titleMax ?>">
            </div>

            <div class="field">
                <label for="scheduled-section">Раздел</label>
                <select id="scheduled-section" name="section_id" required>
                    <?php foreach ($categories as $category): ?>
                        <optgroup label="<?= e($category['title']) ?>">
                            <?php foreach ($grouped[(int)$category['id']] ?? [] as $s): ?>
                                <option value="<?= (int)$s['id'] ?>"<?= (int)$s['id'] === $oldSection ? ' selected' : '' ?>><?= e($s['title']) ?></option>
                            <?php endforeach; ?>
                        </optgroup>
                    <?php endforeach; ?>
                </select>
            </div>
        <?php endif; ?>

        <div class="field">
            <label for="scheduled-body"><?= $isPost ? 'Текст сообщения' : 'Первое сообщение' ?></label>
            <textarea id="scheduled-body" name="body" data-easymde placeholder="Текст в формате Markdown…"><?= old('body', (string)$item['body']) ?></textarea>
        </div>

        <?php if (!$isPost && (can('topic.pin') || can('topic.close') || can('topic.news'))): ?>
            <div class="field">
                <?php if (can('topic.pin')): ?>
                    <label class="flex items-center gap-2 text-xs/5 text-black/75">
                        <input type="checkbox" name="is_pinned" value="1"<?= old('is_pinned', !empty($item['is_pinned']) ? '1' : '0') === '1' ? ' checked' : '' ?>>
                        Закрепить тему
                    </label>
                <?php endif; ?>
                <?php if (can('topic.close')): ?>
                    <label class="flex items-center gap-2 text-xs/5 text-black/75">
                        <input type="checkbox" name="is_closed" value="1"<?= old('is_closed', !empty($item['is_closed']) ? '1' : '0') === '1' ? ' checked' : '' ?>>
                        Закрыть тему
                    </label>
                <?php endif; ?>
                <?php if (can('topic.news')): ?>
                    <label class="flex items-center gap-2 text-xs/5 text-black/75">
                        <input type="checkbox" name="is_news" value="1"<?= old('is_news', !empty($item['is_news']) ? '1' : '0') === '1' ? ' checked' : '' ?>>
                        Новостная тема
                    </label>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <div class="form-actions">
            <?php if (!$isPost): ?>
                <?= \App\Core\View::partial('partials/poll/builder', [
                    'poll'        => $item['poll'] ?? null,
                    'pollEnabled' => !empty($item['poll']),
                ]) ?>
            <?php endif; ?>
            <?= \App\Core\View::partial('partials/attachment/button', [
                // Единый контракт с формой правки сообщения: закреплённые файлы
                // публикации + свободные черновики редактора (он может добавить свои).
                'attachmentRecords' => array_merge(
                    \App\Models\Attachment::forScheduled((int)$item['id']),
                    \App\Models\Attachment::forUser(auth_id())
                ),
            ]) ?>
            <?= \App\Core\View::partial('partials/schedule/picker', [
                'required'  => true,
                'publishAt' => (int)$item['publish_at'],
            ]) ?>
            <button class="btn btn--primary" type="submit">Сохранить</button>
            <a class="btn btn--ghost" href="<?= url($returnTo) ?>">Отмена</a>
        </div>
    </form>
</section>