<?php
/**
 * Кнопка «Вложения» и модальное окно с ограничениями и drag&drop-зоной.
 * Вставляется ВНУТРЬ формы (composer, форма ответа): <dialog> — потомок
 * формы, скрытые attachment_ids[] уезжают на сервер вместе с сообщением.
 * Файлы загружаются сразу (fetch /attachment/upload) и живут как черновики
 * пользователя до публикации; список инициализируется сервером (data-initial),
 * дальше им управляет app.js. Открытие/закрытие — как у модалки опроса.
 *
 * margin: auto инлайном не нужен — класс m-auto (как у poll/builder).
 *
 * Дедупликация: доступность пробника по хэшу и потолок хэширования приезжают
 * в data-limits из Attachment::jsLimits(); сам пробник работает на том же
 * адресе data-upload-url. Модуль attachment-dedup.js подключается один раз
 * на страницу (partial может быть отрендерен в нескольких формах).
 */
if (!can('attachment.upload')) return;

$attSettings = \App\Models\Settings::attachments();
if (empty($attSettings['enabled'])) return;

// Список инициализации: по умолчанию — свободные черновики пользователя.
// Форма правки сообщения передаёт уже прикреплённые файлы + черновики,
// форма отложенной публикации — файлы, закреплённые за записью планировщика.
$attRecords = $attachmentRecords ?? \App\Models\Attachment::forUser(auth_id());
// bound — файл уже привязан к опубликованному сообщению (форма правки): его
// удаление откладывается до сохранения формы. can_delete — право убрать файл.
$attHasBound = false;
$attDrafts = array_map(static function (array $r) use (&$attHasBound): array {
    $row = \App\Models\Attachment::viewRow($r);
    $row['bound'] = (int)$r['post_id'] > 0;
    $row['can_delete'] = $row['bound'] ? can_for('attachment.delete', (int)$r['user_id']) : true;
    if ($row['bound']) $attHasBound = true;
    return $row;
}, $attRecords);
$attLimits = \App\Models\Attachment::jsLimits();
$attJsonFlags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

// Скрипт пробника — один на страницу, даже если модалок несколько.
static $attDedupScript = false;
$attNeedScript = !$attDedupScript;
$attDedupScript = true;
?>
<button type="button" data-attachment-open
        class="flex items-center gap-2 rounded-full border border-zinc-200 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:border-yellow-500">
    <i class="fa-solid fa-paperclip" aria-hidden="true"></i>
    <span data-attachment-label>Вложения<?= $attDrafts !== [] ? ' (' . count($attDrafts) . ')' : '' ?></span>
</button>

<dialog data-attachment-modal
        data-upload-url="<?= e(url('/attachment/upload')) ?>"
        data-delete-url="<?= e(url('/attachment')) ?>"
        data-csrf-url="<?= e(url('/auth/csrf')) ?>"
        data-limits="<?= e(json_encode($attLimits, $attJsonFlags)) ?>"
        data-initial="<?= e(json_encode($attDrafts, $attJsonFlags)) ?>"
        class="w-full max-w-140 rounded-xl shadow-sm bg-white m-auto backdrop:bg-black/50">
    <div class="flex items-center justify-between gap-4 p-4 border-b border-zinc-200">
        <h2 class="text-sm/5 font-medium text-black/75">Вложения</h2>
        <button type="button" class="rounded-full border border-zinc-200 cursor-pointer text-xs/5 text-black/75 min-h-7 min-w-7 hover:border-yellow-500" data-attachment-close aria-label="Закрыть">✕</button>
    </div>

    <div class="overflow-y-auto" style="max-height: 70vh">
        <p class="px-4 pt-4 text-xs/5 text-black/50">
            До <?= (int)$attSettings['max_files'] ?> файлов · каждый до <?= (int)$attSettings['max_file_mb'] ?> МБ ·
            всего до <?= (int)$attSettings['max_total_mb'] ?> МБ.<br>
            Форматы: <?= e(implode(', ', $attSettings['extensions'])) ?>.
        </p>

        <div class="p-4">
            <button type="button" data-attachment-drop
                    class="flex flex-col items-center justify-center gap-2 w-full border-2 border-dashed border-zinc-300 rounded-xl p-6 text-xs/5 text-black/50 cursor-pointer hover:border-yellow-500">
                <i class="fa-solid fa-cloud-arrow-up text-lg" aria-hidden="true"></i>
                <span>Перетащите файлы сюда или нажмите, чтобы выбрать</span>
            </button>
            <input type="file" multiple hidden data-attachment-file
                   accept="<?= e('.' . implode(',.', $attSettings['extensions'])) ?>">
        </div>

        <p class="px-4 pb-2 text-xs/5 text-black/50" data-attachment-empty<?= $attDrafts !== [] ? ' hidden' : '' ?>>Загруженных файлов пока нет.</p>
        <div data-attachment-list></div>
        <p class="px-4 pb-2 text-xs/5 text-black/50" data-attachment-note<?= $attHasBound ? '' : ' hidden' ?>>Удаление прикреплённых файлов применится только после сохранения сообщения. Отмена правки ничего не удаляет.</p>
        <p class="alert alert--error" data-attachment-error hidden></p>
    </div>

    <div class="flex items-center gap-2 p-4 border-t border-zinc-200 bg-zinc-50">
        <span class="text-xs/5 text-black/50">Файлы сохраняются сразу. «Вставить» добавляет картинку в текст сообщения.</span>
        <button type="button" class="flex rounded-full bg-yellow-400 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:bg-yellow-500 hover:no-underline ml-auto" data-attachment-close>Готово</button>
    </div>
</dialog>

<div data-attachment-inputs hidden>
    <?php foreach ($attDrafts as $att): ?>
        <input type="hidden" name="attachment_ids[]" value="<?= (int)$att['id'] ?>">
    <?php endforeach; ?>
</div>
<div data-attachment-remove-inputs hidden></div>

<?php if ($attNeedScript): ?>
<script src="<?= e(url('/assets/js/attachment-dedup.js')) ?>" defer></script>
<?php endif; ?>