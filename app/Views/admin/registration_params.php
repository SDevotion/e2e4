<?php
/**
 * «Регистрация» → страница «Параметры регистрации» (категория «Пользователи»).
 * Разрешённые символы и длина имени пользователя, длина пароля и срок действия
 * ссылки активации. Метод и запрещённые домены — на соседних страницах;
 * переключение ссылками (partials/admin/registration-nav).
 *
 * @var array $settings нормализованные Settings::registrationParams()
 */
$hasOld   = old('form') === 'regparams';
$chars    = $hasOld ? old_array('name_chars') : $settings['name_chars'];
$nameMin  = (int)($hasOld ? old('name_min', (string)$settings['name_min']) : $settings['name_min']);
$nameMax  = (int)($hasOld ? old('name_max', (string)$settings['name_max']) : $settings['name_max']);
$passMin  = (int)($hasOld ? old('pass_min', (string)$settings['pass_min']) : $settings['pass_min']);
$passMax  = (int)($hasOld ? old('pass_max', (string)$settings['pass_max']) : $settings['pass_max']);
$actHours = (int)($hasOld ? old('activation_hours', (string)$settings['activation_hours']) : $settings['activation_hours']);
$inputClass = 'w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white';
?>
<div class="flex items-center px-4 pb-4 justify-between">
    <h1 class="font-medium text-sm/5 text-black/75">Параметры регистрации</h1>
</div>

<?= \App\Core\View::partial('partials/admin/registration-nav') ?>

<section class="flex flex-col bg-white border border-zinc-200 rounded-xl shadow-sm shadow-zinc-200/60 w-full overflow-hidden">
    <form method="post" action="<?= url('/admin/registration/params') ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="form" value="regparams">

        <div class="flex flex-col">
            <span class="text-sm/5 text-black/75 font-medium p-4 border-b border-zinc-200">Разрешённые символы в имени пользователя</span>
            <div class="flex flex-col gap-2 p-4 border-b border-zinc-200">
                <?php foreach (\App\Models\Settings::REG_NAME_CHARS as $key => $meta): ?>
                    <label class="flex items-center gap-2 text-xs/5 text-black/75 cursor-pointer">
                        <input class="cursor-pointer" type="checkbox" name="name_chars[]" value="<?= e($key) ?>"
                            <?= in_array($key, $chars, true) ? 'checked' : '' ?>>
                        <span><?= e($meta['label']) ?></span>
                    </label>
                <?php endforeach; ?>
                <small class="text-xs/5 text-black/50">Отметьте хотя бы одну группу. Имя проверяется по этим символам и длине ниже.</small>
            </div>

            <div class="grid grid-cols-2 gap-4 p-4 border-b border-zinc-200">
                <div class="flex flex-col gap-2">
                    <label class="text-xs/5 text-black/75 font-medium" for="name_min">Минимальная длина имени пользователя</label>
                    <input class="<?= $inputClass ?>" id="name_min" type="number" name="name_min" value="<?= $nameMin ?>"
                           min="<?= (int)\App\Models\Settings::REG_NAME_MIN_BOUND ?>" max="<?= (int)\App\Models\Settings::REG_NAME_MAX_BOUND ?>" required>
                </div>
                <div class="flex flex-col gap-2">
                    <label class="text-xs/5 text-black/75 font-medium" for="name_max">Максимальная длина имени пользователя</label>
                    <input class="<?= $inputClass ?>" id="name_max" type="number" name="name_max" value="<?= $nameMax ?>"
                           min="<?= (int)\App\Models\Settings::REG_NAME_MIN_BOUND ?>" max="<?= (int)\App\Models\Settings::REG_NAME_MAX_BOUND ?>" required>
                </div>
            </div>

            <div class="grid grid-cols-2 gap-4 p-4 border-b border-zinc-200">
                <div class="flex flex-col gap-2">
                    <label class="text-xs/5 text-black/75 font-medium" for="pass_min">Минимальная длина пароля</label>
                    <input class="<?= $inputClass ?>" id="pass_min" type="number" name="pass_min" value="<?= $passMin ?>"
                           min="<?= (int)\App\Models\Settings::REG_PASS_MIN_BOUND ?>" max="<?= (int)\App\Models\Settings::REG_PASS_MAX_BOUND ?>" required>
                </div>
                <div class="flex flex-col gap-2">
                    <label class="text-xs/5 text-black/75 font-medium" for="pass_max">Максимальная длина пароля</label>
                    <input class="<?= $inputClass ?>" id="pass_max" type="number" name="pass_max" value="<?= $passMax ?>"
                           min="<?= (int)\App\Models\Settings::REG_PASS_MIN_BOUND ?>" max="<?= (int)\App\Models\Settings::REG_PASS_MAX_BOUND ?>" required>
                    <small class="text-xs/5 text-black/50">Не более 72: bcrypt хэширует не более 72 байт (кириллица — 2 байта на символ).</small>
                </div>
            </div>

            <div class="flex flex-col gap-2 p-4">
                <label class="text-xs/5 text-black/75 font-medium" for="activation_hours">Срок действия ссылки активации, часов</label>
                <input class="<?= $inputClass ?>" id="activation_hours" type="number" name="activation_hours" value="<?= $actHours ?>"
                       min="<?= (int)\App\Models\Settings::REG_ACT_MIN_HOURS ?>" max="<?= (int)\App\Models\Settings::REG_ACT_MAX_HOURS ?>" required>
                <small class="text-xs/5 text-black/50">Сейчас: <?= e(\App\Models\Settings::activationTtlText($actHours)) ?>. Применяется к новым письмам активации; уже выданные ссылки живут по прежнему сроку.</small>
            </div>
        </div>

        <div class="flex items-center gap-2 p-4 border-t border-zinc-200">
            <button class="flex items-center gap-2 rounded-full bg-yellow-400 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:bg-yellow-500 hover:no-underline" type="submit">Сохранить</button>
        </div>
    </form>
</section>