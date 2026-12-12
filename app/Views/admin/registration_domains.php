<?php
/**
 * «Регистрация» → страница «Запрещённые домены» (категория «Пользователи»).
 * Домены, с которых регистрация не принимается. Метод регистрации — на
 * соседней странице /admin/registration; переключение обычными ссылками.
 *
 * @var array $settings нормализованные Settings::registration()
 */
$hasOld  = old('form') === 'domains';
$domains = $hasOld ? old('blocked_domains') : implode("\n", $settings['blocked_domains']);
?>
<div class="flex items-center px-4 pb-4 justify-between">
    <h1 class="font-medium text-sm/5 text-black/75">Запрещённые домены</h1>
</div>

<?= \App\Core\View::partial('partials/admin/registration-nav') ?>

<section class="flex flex-col bg-white border border-zinc-200 rounded-xl shadow-sm shadow-zinc-200/60 w-full overflow-hidden">
    <form method="post" action="<?= url('/admin/registration/domains') ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="form" value="domains">

        <div class="flex flex-col p-4 gap-2">
            <label class="text-xs/5 text-black/75 font-medium" for="blocked_domains">Запрещённые домены</label>
            <textarea class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 py-2 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white font-mono"
                      id="blocked_domains" name="blocked_domains" rows="10"
                      placeholder="example.com&#10;spam.net"><?= e($domains) ?></textarea>
            <small class="text-xs/5 text-black/50">
                Домены, с которых регистрация не принимается: по одному в строке (можно через запятую).
                Блокируется домен и все его поддомены. Регистр не важен, символ @ можно не писать.
                Пример: <code>mail.ru</code> — запретит и <code>user@mail.ru</code>, и <code>user@inbox.mail.ru</code>.
            </small>
        </div>

        <div class="flex items-center gap-2 p-4 border-t border-zinc-200">
            <button class="flex items-center gap-2 rounded-full bg-yellow-400 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:bg-yellow-500 hover:no-underline" type="submit">Сохранить</button>
        </div>
    </form>
</section>