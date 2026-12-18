<?php
/**
 * Страница установки нового пароля — точка входа по ссылке из письма
 * /reset-password/{token}. Форму рисует модальное окно сброса
 * (partials/auth/modals.php, рендерится только на этой странице через
 * resetToken/resetUsername): ui.js по маркеру data-auth-page открывает его
 * сразу и переносит в окно flash-сообщения. JS обязателен.
 */
?>
<div data-auth-page="reset"></div>