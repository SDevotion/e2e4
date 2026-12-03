<?php $hasOld = old('form') === 'mail'; ?>
<div class="page-head">
    <h1 class="page-title">Почтовый сервер</h1>
    <?php if ($ready): ?>
        <span class="badge badge--ok">отправка включена</span>
    <?php else: ?>
        <span class="badge badge--blocked">отправка выключена</span>
    <?php endif; ?>
</div>
<p class="muted">SMTP-сервер, с которого форум отправляет письма активации аккаунтов и восстановления пароля.</p>

<section class="card form-card form-card--wide">
    <form method="post" action="<?= url('/admin/mail') ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="form" value="mail">

        <div class="field">
            <label class="check">
                <input type="checkbox" name="enabled" value="1"
                    <?= ($hasOld ? old('enabled') === '1' : !empty($settings['enabled'])) ? 'checked' : '' ?>>
                Отправка писем включена
            </label>
            <small class="muted">Когда включено, новые аккаунты требуют активации по e-mail. Пока выключено — аккаунты активны сразу, восстановление пароля по e-mail недоступно.</small>
        </div>

        <div class="field">
            <label for="host">SMTP-сервер</label>
            <input id="host" type="text" name="host" value="<?= old('host', $settings['host']) ?>" placeholder="smtp.example.com">
        </div>

        <div class="field">
            <label for="port">Порт</label>
            <input id="port" type="number" name="port" value="<?= old('port', (string)$settings['port']) ?>" min="1" max="65535">
        </div>

        <div class="field">
            <label for="encryption">Шифрование</label>
            <select id="encryption" name="encryption">
                <?php foreach (\App\Models\Settings::ENCRYPTIONS as $value => $label): ?>
                    <option value="<?= e($value) ?>" <?= old('encryption', $settings['encryption']) === $value ? 'selected' : '' ?>>
                        <?= e($label) ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <small class="muted">Без шифрования логин и пароль передаются по сети открытым текстом — используйте только для локального релея.</small>
        </div>

        <div class="field">
            <label for="username">Логин SMTP</label>
            <input id="username" type="text" name="username" value="<?= old('username', $settings['username']) ?>" maxlength="200" autocomplete="off">
            <small class="muted">Оставьте пустым, если сервер принимает почту без авторизации.</small>
        </div>

        <div class="field">
            <label for="password">Пароль SMTP</label>
            <input id="password" type="password" name="password" value="" autocomplete="new-password"
                   placeholder="<?= $hasPassword ? '•••••• — оставьте пустым, чтобы не менять' : 'пароль' ?>">
            <small class="muted">Хранится в закрытом файле storage/settings/mail.json. Пустое поле — текущий пароль сохраняется.</small>
        </div>

        <div class="field">
            <label for="from_email">Адрес отправителя</label>
            <input id="from_email" type="email" name="from_email" value="<?= old('from_email', $settings['from_email']) ?>" placeholder="noreply@example.com">
            <small class="muted">С этого адреса будут приходить письма активации и восстановления.</small>
        </div>

        <div class="field">
            <label for="from_name">Имя отправителя</label>
            <input id="from_name" type="text" name="from_name" value="<?= old('from_name', $settings['from_name']) ?>" maxlength="100" placeholder="Форум">
        </div>

        <div class="field">
            <label for="site_url">Адрес форума для ссылок в письмах</label>
            <input id="site_url" type="url" name="site_url" value="<?= old('site_url', $settings['site_url']) ?>" maxlength="300" placeholder="https://example.com">
            <small class="muted">Необязательно. Если пусто — определяется автоматически из запроса; за прокси лучше указать явно.</small>
        </div>

        <div class="form-actions">
            <button class="btn btn--primary" type="submit">Сохранить</button>
        </div>
    </form>
</section>

<section class="card form-card form-card--wide">
    <h2>Тестовое письмо</h2>
    <p class="muted">Отправляется с сохранёнными настройками — сначала сохраните изменения.</p>
    <form method="post" action="<?= url('/admin/mail/test') ?>">
        <?= csrf_field() ?>
        <div class="field">
            <label for="test_email">Куда отправить</label>
            <input id="test_email" type="email" name="test_email" value="<?= old('test_email', (string)(auth_user()['email'] ?? '')) ?>" required>
        </div>
        <div class="form-actions">
            <button class="btn btn--ghost" type="submit">Отправить тестовое письмо</button>
        </div>
    </form>
</section>