<?php
/**
 * Модальное окно смены роли (страница /admin/users, право admin.users).
 * Одно общее окно на все строки: адрес отправки, имя и текущая роль
 * подставляются ui.js из кнопки data-role-open. Без JS работает запасная
 * форма select+«OK» в строке (data-role-fallback).
 *
 * CSRF-токен вшит в форму: админ вошёл, сессия активна, гостевой кэш не мешает.
 *
 * @var array $roles список ролей для select
 */
$roles = $roles ?? [];
?>
<dialog data-role-modal data-csrf-url="<?= url('/auth/csrf') ?>" aria-labelledby="role-modal-title"
        class="w-full max-w-110 rounded-xl shadow-sm bg-white m-auto backdrop:bg-black/50">
    <div class="flex items-center justify-between gap-4 p-4 border-b border-zinc-200">
        <h2 id="role-modal-title" class="text-sm/5 font-medium text-black/75">Смена роли</h2>
        <button type="button" class="rounded-full border border-zinc-200 cursor-pointer text-xs/5 text-black/75 min-h-7 min-w-7 hover:border-yellow-500" data-role-close aria-label="Закрыть">✕</button>
    </div>

    <form method="post" action="" data-role-form>
        <?= csrf_field() ?>

        <div class="flex flex-col gap-4 p-4 overflow-y-auto" style="max-height: 60vh">
            <div data-role-messages hidden></div>

            <p class="text-xs/5 text-black/50" data-role-context hidden></p>

            <div class="flex flex-col items-start gap-2">
                <select name="role" data-role-select
                        class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white">
                    <?php foreach ($roles as $r): ?>
                        <option value="<?= e($r['name']) ?>"><?= e($r['label']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>

        <div class="flex items-center gap-2 p-4 border-t border-zinc-200 bg-zinc-50">
            <button type="button" class="flex rounded-full border border-zinc-200 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:border-yellow-500" data-role-close>Отмена</button>
            <button type="submit" class="flex justify-center rounded-full bg-yellow-400 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer ml-auto hover:bg-yellow-500 disabled:opacity-60">Сохранить</button>
        </div>
    </form>
</dialog>