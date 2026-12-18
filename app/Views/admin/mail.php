<?php $hasOld = old('form') === 'mail'; ?>
<div class="flex items-center px-4 pb-4 justify-between">
    <h1 class="font-medium text-sm/5 text-black/75">Почтовый сервер</h1>
    <?php if ($ready): ?>
        <span class="flex items-center gap-2 rounded-full bg-white text-xs/5 px-4 py-2 font-medium text-green-600 uppercase">Почтовый сервер включен</span>
    <?php else: ?>
        <span class="flex items-center gap-2 rounded-full bg-white text-xs/5 px-4 py-2 font-medium text-red-400 uppercase">Почтовый сервер отключен</span>
    <?php endif; ?>
</div>

<section class="flex flex-col bg-white border border-zinc-200 rounded-xl shadow-sm shadow-zinc-200/60 w-full overflow-hidden">
    <form method="post" action="<?= url('/admin/mail') ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="form" value="mail">

        <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
            <label class="flex items-center gap-2 text-xs/5 text-black/75">
                <input class="cursor-pointer accent-yellow-500" type="checkbox" name="enabled" value="1"
                    <?= ($hasOld ? old('enabled') === '1' : !empty($settings['enabled'])) ? 'checked' : '' ?>>
                Включить почтовый сервер
            </label>
            <small class="text-xs/5 text-black/50">Когда включено, новые аккаунты требуют активации по e-mail. Пока выключено — аккаунты активны сразу, восстановление пароля по e-mail недоступно.</small>
        </div>

        <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
            <label class="text-xs/5 text-black/75 font-medium" for="host">SMTP-сервер</label>
            <input class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white" id="host" type="text" name="host" value="<?= old('host', $settings['host']) ?>" placeholder="smtp.example.com">
        </div>

        <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
            <label class="flex items-center gap-2 text-xs/5 text-black/75" for="port">Порт</label>
            <input class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white" id="port" type="number" name="port" value="<?= old('port', (string)$settings['port']) ?>" min="1" max="65535">
        </div>

        <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
            <label class="text-xs/5 text-black/75 font-medium" for="encryption">Шифрование</label>
            <select class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white" id="encryption" name="encryption">
                <?php foreach (\App\Models\Settings::ENCRYPTIONS as $value => $label): ?>
                    <option value="<?= e($value) ?>" <?= old('encryption', $settings['encryption']) === $value ? 'selected' : '' ?>>
                        <?= e($label) ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <small class="text-xs/5 text-black/50">Без шифрования логин и пароль передаются по сети открытым текстом — используйте только для локального релея.</small>
        </div>

        <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
            <label class="text-xs/5 text-black/75 font-medium" for="username">Логин SMTP</label>
            <input class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white" id="username" type="text" name="username" value="<?= old('username', $settings['username']) ?>" maxlength="200" autocomplete="off">
            <small class="text-xs/5 text-black/50">Оставьте пустым, если сервер принимает почту без авторизации.</small>
        </div>

        <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
            <label class="text-xs/5 text-black/75 font-medium" for="password">Пароль SMTP</label>
            <input class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white" id="password" type="password" name="password" value="" autocomplete="new-password"
                   placeholder="<?= $hasPassword ? '•••••• — оставьте пустым, чтобы не менять' : 'пароль' ?>">
            <small class="text-xs/5 text-black/50">Хранится в закрытом файле storage/settings/mail.json. Пустое поле — текущий пароль сохраняется.</small>
        </div>

        <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
            <label class="text-xs/5 text-black/75 font-medium" for="from_email">Адрес отправителя</label>
            <input class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white" id="from_email" type="email" name="from_email" value="<?= old('from_email', $settings['from_email']) ?>" placeholder="noreply@example.com">
            <small class="text-xs/5 text-black/50">С этого адреса будут приходить письма активации и восстановления.</small>
        </div>

        <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
            <label class="text-xs/5 text-black/75 font-medium" for="from_name">Имя отправителя</label>
            <input class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white" id="from_name" type="text" name="from_name" value="<?= old('from_name', $settings['from_name']) ?>" maxlength="100" placeholder="Форум">
        </div>

        <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
            <label class="text-xs/5 text-black/75 font-medium" for="site_url">Адрес форума для ссылок в письмах</label>
            <input class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white" id="site_url" type="url" name="site_url" value="<?= old('site_url', $settings['site_url']) ?>" maxlength="300" placeholder="https://example.com">
            <small class="text-xs/5 text-black/50">Необязательно. Если пусто — определяется автоматически из запроса; за прокси лучше указать явно.</small>
        </div>

        <div class="flex items-center gap-2 p-4">
            <button class="flex items-center gap-2 rounded-full bg-yellow-400 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:bg-yellow-500 hover:no-underline" type="submit">Сохранить</button>
        </div>
    </form>
</section>

<section class="flex flex-col bg-white border border-zinc-200 rounded-xl shadow-sm shadow-zinc-200/60 w-full overflow-hidden mt-4">
    <h2 class="font-medium text-sm/5 text-black/75 px-4 pt-4">Тестовое письмо</h2>
    <p class="text-xs/5 text-black/50 p-4 border-b border-zinc-200">Отправляется с сохранёнными настройками — сначала сохраните изменения.</p>
    <form method="post" action="<?= url('/admin/mail/test') ?>">
        <?= csrf_field() ?>
        <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
            <label class="text-xs/5 text-black/75 font-medium" for="test_email">Куда отправить</label>
            <input class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white" id="test_email" type="email" name="test_email" value="<?= old('test_email', (string)(auth_user()['email'] ?? '')) ?>" required>
        </div>
        <div class="flex items-center gap-2 p-4">
            <button class="flex items-center gap-2 rounded-full border border-zinc-200 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:border-yellow-500" type="submit">Отправить тестовое письмо</button>
        </div>
    </form>
</section>
