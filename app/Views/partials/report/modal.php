<?php
/**
 * Модальное окно жалобы — для вошедших с правом report.create (рендерится
 * в layouts/main.php). Одно общее окно на все типы жалоб: адрес отправки
 * и подпись объекта подставляет ui.js из ссылки data-report-open
 * (data-report-label). Без JS ссылки ведут на запасные страницы /report/...
 *
 * В отличие от гостевых окон авторизации, CSRF-токен здесь вшивается сразу:
 * страницы вошедших не попадают в гостевой micro-cache, сессия уже активна.
 *
 * Запасная страница жалобы помечена data-report-page и передаёт reportAction/
 * reportContext — окно открывается сразу с готовой формой, flash страницы
 * переезжает в окно.
 *
 * m-auto обязателен: preflight Tailwind обнуляет margin, из-за чего
 * <dialog> открылся бы в левом верхнем углу.
 *
 * @var string|null $reportAction  адрес отправки (запасная страница)
 * @var string      $reportContext подпись объекта жалобы
 */
$reportAction  = $reportAction ?? null;
$reportContext = (string)($reportContext ?? '');
?>
<dialog data-report-modal data-csrf-url="<?= url('/auth/csrf') ?>" aria-labelledby="report-modal-title"
        class="w-full max-w-110 rounded-xl shadow-sm bg-white m-auto backdrop:bg-black/50">
    <div class="flex items-center justify-between gap-4 p-4 border-b border-zinc-200">
        <h2 id="report-modal-title" class="text-sm/5 font-medium text-black/75">Жалоба</h2>
        <button type="button" class="rounded-full border border-zinc-200 cursor-pointer text-xs/5 text-black/75 min-h-7 min-w-7 hover:border-yellow-500" data-report-close aria-label="Закрыть">✕</button>
    </div>

    <form method="post" action="<?= $reportAction !== null ? e(url($reportAction)) : '' ?>" data-report-form>
        <?= csrf_field() ?>

        <div class="flex flex-col gap-4 p-4 overflow-y-auto" style="max-height: 60vh">
            <div data-report-messages hidden></div>

            <p class="text-xs/5 text-black/50" data-report-context<?= $reportContext === '' ? ' hidden' : '' ?>><?= $reportContext !== '' ? 'Вы жалуетесь на: ' . e($reportContext) : '' ?></p>

            <div class="flex flex-col items-start gap-2">
                <textarea id="report-reason" name="reason" rows="4" required minlength="2" maxlength="<?= (int)\App\Models\Report::MAX_REASON ?>"
                          placeholder="Опишите, что именно нарушает правила форума"
                          class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 py-2 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white"><?= old('reason') ?></textarea>
                <small class="text-xs/5 text-black/50">До <?= (int)\App\Models\Report::MAX_REASON ?> символов.</small>
            </div>
        </div>

        <div class="flex items-center gap-2 p-4 border-t border-zinc-200 bg-zinc-50">
            <button type="button" class="flex rounded-full border border-zinc-200 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:border-yellow-500" data-report-close>Отмена</button>
            <button type="submit" class="flex justify-center rounded-full bg-yellow-400 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer ml-auto hover:bg-yellow-500 disabled:opacity-60">Отправить жалобу</button>
        </div>
    </form>
</dialog>
