<?php
try {
    $needActivation = \App\Models\Settings::registrationRequiresActivation();
} catch (\Throwable $e) {
    $needActivation = false;
}
?>
<div class="auth-wrap" data-auth-page="register">
    <section class="card form-card">
        <h1>Регистрация</h1>
        <form method="post" action="<?= url('/register') ?>">
            <?= csrf_field() ?>
            <div class="field">
                <label for="username">Имя пользователя</label>
                <input id="username" type="text" name="username" value="<?= old('username') ?>" required>
                <small class="muted">3–20 символов: буквы, цифры, подчёркивание</small>
            </div>
            <div class="field">
                <label for="email">E-mail</label>
                <input id="email" type="email" name="email" value="<?= old('email') ?>" required>
                <?php if (!empty($needActivation)): ?>
                    <small class="muted">После регистрации мы отправим сюда письмо со ссылкой для активации аккаунта.</small>
                <?php endif; ?>
            </div>
            <div class="field">
                <label for="password">Пароль</label>
                <input id="password" type="password" name="password" required minlength="6">
            </div>
            <div class="field">
                <label for="password_confirm">Повторите пароль</label>
                <input id="password_confirm" type="password" name="password_confirm" required minlength="6">
            </div>
            <button class="btn btn--primary btn--block" type="submit">Создать аккаунт</button>
        </form>
        <p class="muted auth-alt">Уже есть аккаунт? <a href="<?= url('/login') ?>" data-auth-open="login">Войти</a></p>
    </section>
</div>