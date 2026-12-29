<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Session;
use App\Models\Reaction;

/**
 * Общая механика формы реакции: название, приём файла, позиция в каталоге и
 * ответы отказа. Вынесено из четырёх экшенов, где она была скопирована:
 * ReactionController::store/update и Admin\ReactionController::store/updateRow.
 *
 * ЧЕГО ЗДЕСЬ НЕТ намеренно — политик, которые у площадок РАЗНЫЕ:
 *  - состав полей формы (публичная: is_public; админка: position, is_visible);
 *  - проверка лимита личных реакций (только публичная площадка);
 *  - троттлинг (только публичная: reaction.create / reaction.update);
 *  - имена форм в flashOld, адреса возврата, тексты успеха и лог модерации.
 * Порядок ошибок задаёт вызывающий: название → свои проверки → файл.
 *
 * Отказ валидации и отказ сохранения — РАЗНЫЕ ответы: первый возвращает
 * введённое в форму (flashOld), второй только показывает ошибку. Раньше это
 * отличие жило в четырёх копиях и легко терялось при правках.
 */
final class ReactionForm
{
    private const ENCODING_ERROR = 'Текст содержит недопустимые символы: ожидается корректный UTF-8 без управляющих символов.';

    /** Потолок позиции в каталоге (нижняя граница — 0). */
    private const POSITION_MAX = 1000;

    /**
     * Название из POST и его ошибки: сначала кодировка (postText помечает
     * недопустимые поля), затем длина/видимость по правилам модели.
     * @return array{0:string,1:string[]}
     */
    public static function title(): array
    {
        $title = trim(Request::postText('title'));
        $errors = [];
        if (Request::invalidText() !== []) $errors[] = self::ENCODING_ERROR;
        $titleError = Reaction::titleError($title);
        if ($titleError !== null) $errors[] = $titleError;
        return [$title, $errors];
    }

    /**
     * Файл из $_FILES: при $required отсутствие файла — ошибка, иначе файл
     * просто не меняется (правка без замены картинки). Проверка самого
     * изображения остаётся в модели — здесь только транспорт и обязательность.
     * @return array{upload: ?array, error: ?string}
     */
    public static function upload(array $settings, bool $required): array
    {
        $file = $_FILES['file'] ?? null;
        $present = is_array($file) && (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
        if (!$present) {
            return ['upload' => null, 'error' => $required ? 'Выберите изображение реакции.' : null];
        }

        $upload = Reaction::validateUpload($file, $settings);
        if (empty($upload['ok'])) return ['upload' => null, 'error' => (string)$upload['error']];
        return ['upload' => $upload, 'error' => null];
    }

    /** Позиция в каталоге из POST, зажатая в 0…POSITION_MAX. */
    public static function position(string $default = '0'): int
    {
        return max(0, min(self::POSITION_MAX, (int)Request::post('position', $default)));
    }

    /**
     * Отказ валидации: ошибки в flash, введённое — в old, возврат к форме.
     * Завершает запрос.
     */
    public static function reject(array $errors, array $old, string $redirectTo): never
    {
        foreach ($errors as $error) Session::flash('error', $error);
        Session::flashOld($old);
        redirect($redirectTo);
    }

    /**
     * Отказ сохранения (модель вернула ошибку): только сообщение, без old —
     * прежнее поведение всех четырёх экшенов. Завершает запрос.
     */
    public static function saveFailed(string $message, string $redirectTo): never
    {
        Session::flash('error', $message);
        redirect($redirectTo);
    }
}