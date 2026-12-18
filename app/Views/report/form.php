<?php
/**
 * Страница жалобы /report/... — только точка входа. Форму рисует модальное
 * окно (partials/report/modal.php): контроллер передаёт reportAction/
 * reportContext, ui.js по маркеру data-report-page открывает окно сразу
 * с готовой формой и переносит в него flash-сообщения. JS обязателен.
 */
?>
<div data-report-page></div>
