<?php
/**
 * «Регистрация» → страница «Метод регистрации» (категория «Пользователи»).
 * Запрещённые домены вынесены на отдельную страницу /admin/registration/domains;
 * переключение — обычными ссылками подраздела (partials/admin/registration-nav).
 *
 * Полноценный метод доступен только при готовом почтовом сервере; иначе
 * действует упрощённый. Бейдж в шапке показывает действующий метод.
 *
 * @var array  $settings  нормализованные Settings::registration()
 * @var bool   $mailReady готов ли почтовый сервер к отправке
 * @var string $effective действующий метод (full|simple) с учётом почты
 */
$hasOld   = old('form') === 'registration';
$method   = $hasOld ? old('method', $settings['method']) : $settings['method'];
// Без готовой почты полноценный метод выбрать нельзя — показываем упрощённый.
$selected = $mailReady ? $method : 'simple';
?>
<div class="flex items-center px-4 pb-4 justify-between">
    <h1 class="font-medium text-sm/5 text-black/75">Регистрация</h1>
    <?php if ($effective === 'full'): ?>
        <span class="flex items-center gap-2 rounded-full bg-white text-xs/5 px-4 py-2 font-medium text-green-600 uppercase">Полноценная регистрация</span>
    <?php else: ?>
        <span class="flex items-center gap-2 rounded-full bg-white text-xs/5 px-4 py-2 font-medium text-red-400 uppercase">Упрощённая регистрация</span>
    <?php endif; ?>
</div>

<?= \App\Core\View::partial('partials/admin/registration-nav') ?>

<section class="flex flex-col bg-white border border-zinc-200 rounded-xl shadow-sm shadow-zinc-200/60 w-full overflow-hidden">
    <form method="post" action="<?= url('/admin/registration') ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="form" value="registration">

        <div class="flex flex-col">
            <span class="text-sm/5 text-black/75 font-medium p-4 border-b border-zinc-200">Метод регистрации</span>

            <label class="flex items-center gap-2 text-xs/5 text-black/75 p-4 border-b border-zinc-200 <?= $mailReady ? 'cursor-pointer' : 'opacity-60' ?>">
                <input class="cursor-pointer" type="radio" name="method" value="full"
                    <?= $selected === 'full' ? 'checked' : '' ?> <?= $mailReady ? '' : 'disabled' ?>>
                <span class="flex flex-col">
                    <span class="font-medium">Полноценная регистрация</span>
                    <span class="text-black/50">Основной режим: после регистрации пользователь обязан активировать аккаунт по ссылке из письма.</span>
                </span>
            </label>

            <label class="flex items-center gap-2 text-xs/5 text-black/75 cursor-pointer p-4 border-b border-zinc-200">
                <input class="cursor-pointer" type="radio" name="method" value="simple"
                    <?= $selected === 'simple' ? 'checked' : '' ?>>
                <span class="flex flex-col">
                    <span class="font-medium">Упрощённая регистрация</span>
                    <span class="text-black/50">Альтернативный режим: пользователь получает полный доступ сразу после регистрации, без активации аккаунта.</span>
                </span>
            </label>

            <?php if (!$mailReady): ?>
                <p class="text-xs/5 text-red-400 p-4 border border-red-200 bg-red-50 m-4 rounded-xl">
                    Полноценный режим недоступен: почтовый сервер выключен или не настроен.
                    Настройте его в разделе «Обслуживание → Почтовый сервер» и проверьте тестовым письмом.
                    Пока новые аккаунты регистрируются в упрощённом режиме.
                </p>
            <?php else: ?>
                <small class="text-xs/5 text-black/50">
                    Почтовый сервер готов — полноценная регистрация доступна. Работу почты можно проверить тестовым письмом в разделе «Почтовый сервер».
                </small>
            <?php endif; ?>
        </div>

        <div class="flex items-center gap-2 p-4 border-t border-zinc-200">
            <button class="flex items-center gap-2 rounded-full bg-yellow-400 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:bg-yellow-500 hover:no-underline" type="submit">Сохранить</button>
        </div>
    </form>
</section>