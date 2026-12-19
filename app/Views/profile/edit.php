<?php $passParams = \App\Models\Settings::registrationParams(); ?>
<div class="page-head">
    <h1 class="page-title">Мой профиль</h1>
    <a class="btn btn--ghost" href="<?= url('/user/' . (int)$user['id']) ?>">Как видят другие</a>
</div>

<section class="card form-card form-card--wide">
    <h2>Данные профиля</h2>
    <form method="post" action="<?= url('/profile') ?>">
        <?= csrf_field() ?>
        <div class="field">
            <label for="username">Имя пользователя</label>
            <input id="username" type="text" value="<?= e($user['username']) ?>" disabled>
            <small class="muted">Имя пользователя изменить нельзя.</small>
        </div>
        <div class="field">
            <label for="email">E-mail</label>
            <input id="email" type="email" value="<?= e($user['email']) ?>" disabled>
            <small class="muted">E-mail изменить нельзя. Используется для активации и восстановления пароля; другим пользователям не показывается.</small>
        </div>
        <div class="field">
            <label for="location">Город</label>
            <input id="location" type="text" name="location" value="<?= old('location', (string)($user['location'] ?? '')) ?>" maxlength="100">
        </div>
        <div class="field">
            <label for="website">Сайт</label>
            <input id="website" type="url" name="website" value="<?= old('website', (string)($user['website'] ?? '')) ?>" maxlength="200" placeholder="https://…">
        </div>
        <div class="field">
            <label for="about">О себе</label>
            <textarea id="about" name="about" class="about-input" maxlength="500"><?= old('about', (string)($user['about'] ?? '')) ?></textarea>
            <small class="muted">До 500 символов, обычный текст.</small>
        </div>
        <div class="form-actions">
            <button class="btn btn--primary" type="submit">Сохранить</button>
        </div>
    </form>
</section>

<section class="card form-card form-card--wide">
    <h2>Смена пароля</h2>
    <form method="post" action="<?= url('/profile/password') ?>">
        <?= csrf_field() ?>
        <div class="field">
            <label for="current_password">Текущий пароль</label>
            <input id="current_password" type="password" name="current_password" required autocomplete="current-password">
        </div>
        <div class="field">
            <label for="password">Новый пароль</label>
            <input id="password" type="password" name="password" required minlength="<?= (int)$passParams['pass_min'] ?>" maxlength="<?= (int)$passParams['pass_max'] ?>" autocomplete="new-password">
        </div>
        <div class="field">
            <label for="password_confirm">Повторите новый пароль</label>
            <input id="password_confirm" type="password" name="password_confirm" required minlength="<?= (int)$passParams['pass_min'] ?>" maxlength="<?= (int)$passParams['pass_max'] ?>" autocomplete="new-password">
        </div>
        <p class="muted">После смены пароля все остальные сессии будут завершены.</p>
        <div class="form-actions">
            <button class="btn btn--primary" type="submit">Изменить пароль</button>
        </div>
    </form>
</section>