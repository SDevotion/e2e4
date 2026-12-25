<?php
/**
 * Модальные окна авторизации (рендерятся только гостям в layouts/main.php):
 * вход, регистрация, восстановление пароля, повторная активация и установка
 * нового пароля (последнее — только на странице /reset-password/{token}).
 *
 * Кнопки «Войти»/«Регистрация» в шапке и ссылки «Войдите…» в темах, разделах
 * и опросах помечены data-auth-open="login|register|forgot|activate" — ui.js
 * перехватывает клик и открывает соответствующий <dialog>. Страницы /login,
 * /register, /forgot-password, /activate и /reset-password/{token} помечены
 * data-auth-page — это точки входа: ui.js открывает на них окно сразу,
 * а flash-сообщения страницы переезжают в окно. JS обязателен: отдельных
 * форм вне окон нет.
 *
 * CSRF-токена в разметке НЕТ: гостевые страницы отдаются из micro-cache без
 * сессии и Set-Cookie (Session v3 + HttpCache), а csrf_field() стартовал бы
 * сессию на каждом гостевом хите. Токен запрашивается лениво при первом
 * открытии окна (GET /auth/csrf) и подставляется в скрытые поля всех форм.
 *
 * Отправка — fetch с X-Requested-With (ui.js): сервер отвечает JSON'ом,
 * ошибки/уведомления показываются прямо в окне, успех — переход по адресу
 * из ответа либо переключение на другое окно (switch).
 *
 * m-auto обязателен: preflight Tailwind обнуляет margin, из-за чего
 * <dialog> открылся бы в левом верхнем углу.
 *
 * @var string|null $resetToken    токен со страницы сброса (окно сброса — только там)
 * @var string      $resetUsername имя аккаунта для окна сброса
 */
$resetToken    = $resetToken ?? null;
$resetUsername = (string)($resetUsername ?? '');
try {
    $needActivation = \App\Models\Settings::registrationRequiresActivation();
    $regParams      = \App\Models\Settings::registrationParams();
    $usernameRule   = \App\Models\Settings::usernameRuleText($regParams);
    $activationTtl  = \App\Models\Settings::activationTtlText($regParams['activation_hours']);
} catch (\Throwable $e) {
    // Каркас не имеет права ронять страницу (как Layout::data)
    error_log('[auth/modals] needActivation: ' . $e->getMessage());
    $needActivation = false;
    $regParams      = ['name_min' => 3, 'name_max' => 20, 'pass_min' => 6, 'pass_max' => 72];
    $usernameRule   = '3–20 символов: латинские буквы, кириллические буквы, цифры, подчёркивание';
    $activationTtl  = '3 дня';
}
?>
<div data-auth-modals data-csrf-url="<?= url('/auth/csrf') ?>">

    <dialog data-auth-modal="login" aria-labelledby="auth-login-title"
            class="w-full max-w-110 rounded-xl shadow-sm bg-white m-auto backdrop:bg-black/50">
        <div class="flex items-center justify-between gap-4 p-4 border-b border-zinc-200">
            <h2 id="auth-login-title" class="text-sm/5 font-medium text-black/75">Вход</h2>
            <button type="button" class="rounded-full border border-zinc-200 cursor-pointer text-xs/5 text-black/75 min-h-7 min-w-7 hover:border-yellow-500" data-auth-close aria-label="Закрыть">✕</button>
        </div>

        <form method="post" action="<?= url('/login') ?>" data-auth-form>
            <input type="hidden" name="_token" value="" data-auth-token>

            <div class="flex flex-col gap-4 p-4 overflow-y-auto" style="max-height: 60vh">
                <div data-auth-messages hidden></div>

                <div class="flex flex-col items-start gap-2">
                    <input id="auth-login-username" type="text" name="username" placeholder="Имя пользователя" value="<?= old('username') ?>"
                           required autocomplete="username" class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white">
                </div>

                <div class="flex flex-col items-start gap-2">
                    <input id="auth-login-password" type="password" name="password" placeholder="Пароль"
                           required autocomplete="current-password" class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white">
                </div>

                <label class="flex items-center gap-2 text-xs/5 text-black/75 cursor-pointer select-none">
                    <input type="checkbox" name="remember" value="1" class="h-4 w-4 rounded border-zinc-300 text-yellow-500 focus:ring-violet-200">
                    Запомнить меня на этом устройстве
                </label>
            </div>

            <div class="flex flex-col gap-3 p-4 border-t border-zinc-200 bg-zinc-50">
                <button type="submit" class="flex justify-center w-full rounded-full bg-yellow-400 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:bg-yellow-500 disabled:opacity-60">Войти</button>
                <p class="text-xs/5 text-black/50 text-center">
                    <a class="text-yellow-600 hover:underline" href="<?= url('/forgot-password') ?>" data-auth-open="forgot">Забыли пароль?</a>
                    <?php if ($needActivation): ?>
                        <span class="mx-1">·</span>
                        <a class="text-yellow-600 hover:underline" href="<?= url('/activate') ?>" data-auth-open="activate">Не пришло письмо активации?</a>
                    <?php endif; ?>
                </p>
                <p class="text-xs/5 text-black/50 text-center">
                    Нет аккаунта?
                    <a class="text-yellow-600 hover:underline" href="<?= url('/register') ?>" data-auth-open="register">Зарегистрируйтесь</a>
                </p>
            </div>
        </form>
    </dialog>

    <dialog data-auth-modal="register" aria-labelledby="auth-register-title"
            class="w-full max-w-110 rounded-xl shadow-sm bg-white m-auto backdrop:bg-black/50">
        <div class="flex items-center justify-between gap-4 p-4 border-b border-zinc-200">
            <h2 id="auth-register-title" class="text-sm/5 font-medium text-black/75">Регистрация</h2>
            <button type="button" class="rounded-full border border-zinc-200 cursor-pointer text-xs/5 text-black/75 min-h-7 min-w-7 hover:border-yellow-500" data-auth-close aria-label="Закрыть">✕</button>
        </div>

        <form method="post" action="<?= url('/register') ?>" data-auth-form>
            <input type="hidden" name="_token" value="" data-auth-token>

            <div class="flex flex-col gap-4 p-4 overflow-y-auto" style="max-height: 60vh">
                <div data-auth-messages hidden></div>

                <div class="flex flex-col items-start gap-2">
                    <input id="auth-register-username" type="text" name="username" placeholder="Имя пользователя" value="<?= old('username') ?>"
                           required minlength="<?= (int)$regParams['name_min'] ?>" maxlength="<?= (int)$regParams['name_max'] ?>" autocomplete="username" class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white">
                    <small class="text-xs/5 text-black/50"><?= e($usernameRule) ?></small>
                </div>

                <div class="flex flex-col items-start gap-2">
                    <input id="auth-register-email" type="email" name="email" placeholder="E-Mail адрес" value="<?= old('email') ?>"
                           required autocomplete="email" class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white">
                    <?php if ($needActivation): ?>
                        <small class="text-xs/5 text-black/50">После регистрации мы отправим сюда письмо со ссылкой для активации аккаунта.</small>
                    <?php endif; ?>
                </div>

                <div class="flex flex-col items-start gap-2">
                    <input id="auth-register-password" type="password" name="password" placeholder="Пароль"
                           required minlength="<?= (int)$regParams['pass_min'] ?>" maxlength="<?= (int)$regParams['pass_max'] ?>" autocomplete="new-password" class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white">
                </div>

                <div class="flex flex-col items-start gap-2">
                    <input id="auth-register-password-confirm" type="password" name="password_confirm" placeholder="Повторите пароль"
                           required minlength="<?= (int)$regParams['pass_min'] ?>" maxlength="<?= (int)$regParams['pass_max'] ?>" autocomplete="new-password" class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white">
                </div>
            </div>

            <div class="flex flex-col gap-3 p-4 border-t border-zinc-200 bg-zinc-50">
                <button type="submit" class="flex justify-center w-full rounded-full bg-yellow-400 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:bg-yellow-500 disabled:opacity-60">Создать аккаунт</button>
                <p class="text-xs/5 text-black/50 text-center">
                    Уже есть аккаунт?
                    <a class="text-yellow-600 hover:underline" href="<?= url('/login') ?>" data-auth-open="login">Войти</a>
                </p>
            </div>
        </form>
    </dialog>

    <dialog data-auth-modal="forgot" aria-labelledby="auth-forgot-title"
            class="w-full max-w-110 rounded-xl shadow-sm bg-white m-auto backdrop:bg-black/50">
        <div class="flex items-center justify-between gap-4 p-4 border-b border-zinc-200">
            <h2 id="auth-forgot-title" class="text-sm/5 font-medium text-black/75">Восстановление пароля</h2>
            <button type="button" class="rounded-full border border-zinc-200 cursor-pointer text-xs/5 text-black/75 min-h-7 min-w-7 hover:border-yellow-500" data-auth-close aria-label="Закрыть">✕</button>
        </div>

        <form method="post" action="<?= url('/forgot-password') ?>" data-auth-form>
            <input type="hidden" name="_token" value="" data-auth-token>

            <div class="flex flex-col gap-4 p-4 overflow-y-auto" style="max-height: 60vh">
                <div data-auth-messages hidden></div>
                <p class="text-xs/5 text-black/50">Укажите e-mail, введённый при регистрации. Мы отправим ссылку для установки нового пароля.</p>

                <div class="flex flex-col items-start gap-2">
                    <input id="auth-forgot-email" type="email" name="email" placeholder="E-Mail адрес" value="<?= old('email') ?>"
                           required autocomplete="email" class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white">
                </div>
            </div>

            <div class="flex flex-col gap-3 p-4 border-t border-zinc-200 bg-zinc-50">
                <button type="submit" class="flex justify-center w-full rounded-full bg-yellow-400 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:bg-yellow-500 disabled:opacity-60">Отправить ссылку</button>
                <p class="text-xs/5 text-black/50 text-center">
                    <a class="text-yellow-600 hover:underline" href="<?= url('/login') ?>" data-auth-open="login">Вернуться ко входу</a>
                </p>
            </div>
        </form>
    </dialog>

    <dialog data-auth-modal="activate" aria-labelledby="auth-activate-title"
            class="w-full max-w-110 rounded-xl shadow-sm bg-white m-auto backdrop:bg-black/50">
        <div class="flex items-center justify-between gap-4 p-4 border-b border-zinc-200">
            <h2 id="auth-activate-title" class="text-sm/5 font-medium text-black/75">Активация аккаунта</h2>
            <button type="button" class="rounded-full border border-zinc-200 cursor-pointer text-xs/5 text-black/75 min-h-7 min-w-7 hover:border-yellow-500" data-auth-close aria-label="Закрыть">✕</button>
        </div>

        <form method="post" action="<?= url('/activate/resend') ?>" data-auth-form>
            <input type="hidden" name="_token" value="" data-auth-token>

            <div class="flex flex-col gap-4 p-4 overflow-y-auto" style="max-height: 60vh">
                <div data-auth-messages hidden></div>
                <?php if ($needActivation): ?>
                    <p class="text-xs/5 text-black/50">Чтобы войти, перейдите по ссылке из письма, которое мы отправили после регистрации. Ссылка действует <?= e($activationTtl) ?>.</p>
                    <p class="text-xs/5 text-black/50">Письмо не пришло? Проверьте папку «Спам» или запросите новое — прежняя ссылка перестанет действовать.</p>

                    <div class="flex flex-col items-start gap-2">
                        <input id="auth-activate-email" type="email" name="email" placeholder="E-Mail адрес" value="<?= old('email') ?>"
                               required autocomplete="email" class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white">
                    </div>
                <?php else: ?>
                    <p class="text-xs/5 text-black/50">На этом форуме подтверждение по почте не используется: аккаунт активен сразу после регистрации. Если войти не получается, восстановите пароль или обратитесь к администрации.</p>
                <?php endif; ?>
            </div>

            <div class="flex flex-col gap-3 p-4 border-t border-zinc-200 bg-zinc-50">
                <?php if ($needActivation): ?>
                    <button type="submit" class="flex justify-center w-full rounded-full bg-yellow-400 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:bg-yellow-500 disabled:opacity-60">Отправить письмо заново</button>
                <?php endif; ?>
                <p class="text-xs/5 text-black/50 text-center">
                    <a class="text-yellow-600 hover:underline" href="<?= url('/login') ?>" data-auth-open="login">Вернуться ко входу</a>
                </p>
            </div>
        </form>
    </dialog>

    <?php if ($resetToken !== null): ?>
    <dialog data-auth-modal="reset" aria-labelledby="auth-reset-title"
            class="w-full max-w-110 rounded-xl shadow-sm bg-white m-auto backdrop:bg-black/50">
        <div class="flex items-center justify-between gap-4 p-4 border-b border-zinc-200">
            <h2 id="auth-reset-title" class="text-sm/5 font-medium text-black/75">Новый пароль</h2>
            <button type="button" class="rounded-full border border-zinc-200 cursor-pointer text-xs/5 text-black/75 min-h-7 min-w-7 hover:border-yellow-500" data-auth-close aria-label="Закрыть">✕</button>
        </div>

        <form method="post" action="<?= url('/reset-password/' . $resetToken) ?>" data-auth-form>
            <input type="hidden" name="_token" value="" data-auth-token>

            <div class="flex flex-col gap-4 p-4 overflow-y-auto" style="max-height: 60vh">
                <div data-auth-messages hidden></div>
                <p class="text-xs/5 text-black/50">
                    <?php if ($resetUsername !== ''): ?>
                        Аккаунт: <b><?= e($resetUsername) ?></b>.
                    <?php endif; ?>
                    Придумайте новый пароль.
                </p>

                <div class="flex flex-col items-start gap-2">
                    <input id="auth-reset-password" type="password" name="password" placeholder="Новый пароль"
                           required minlength="<?= (int)$regParams['pass_min'] ?>" maxlength="<?= (int)$regParams['pass_max'] ?>" autocomplete="new-password" class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white">
                </div>

                <div class="flex flex-col items-start gap-2">
                    <input id="auth-reset-password-confirm" type="password" name="password_confirm" placeholder="Повторите пароль"
                           required minlength="<?= (int)$regParams['pass_min'] ?>" maxlength="<?= (int)$regParams['pass_max'] ?>" autocomplete="new-password" class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white">
                </div>
            </div>

            <div class="flex flex-col gap-3 p-4 border-t border-zinc-200 bg-zinc-50">
                <button type="submit" class="flex justify-center w-full rounded-full bg-yellow-400 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:bg-yellow-500 disabled:opacity-60">Сохранить пароль</button>
                <p class="text-xs/5 text-black/50 text-center">
                    <a class="text-yellow-600 hover:underline" href="<?= url('/login') ?>" data-auth-open="login">Вернуться ко входу</a>
                </p>
            </div>
        </form>
    </dialog>
    <?php endif; ?>

</div>