<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Files;
use App\Models\Attachment;
use App\Models\Post;
use App\Models\Topic;

/**
 * Общий ввод сообщения: проверка текста формы и создание сообщения вместе
 * с привязкой вложений под одной блокировкой темы. Вынесено из
 * TopicController::publish/reply и PostController::update, где эти куски
 * были одинаковы (этап E.9, тот же приём, что ReactionForm для форм реакции).
 *
 * ЧЕГО ЗДЕСЬ НЕТ намеренно — политик, которые у площадок РАЗНЫЕ:
 *  - состав old и адрес возврата (создание темы, ответ, правка);
 *  - обрезка тела в old: ответ обрезает до лимита, создание темы — нет;
 *  - проверка заголовка: у правки только для первого сообщения темы;
 *  - опрос, расписание, флаги темы, троттлинг и лог модерации.
 *
 * Порядок ошибок закреплён: заголовок → минимум → максимум (его проверяют
 * tests/cases/postinput.php). Класс без состояния: ни БД-транзакций, ни
 * сессионных снапшотов; блокировку темы берёт ровно там, где её брали
 * контроллеры — вокруг создания сообщения и привязки вложений.
 */
final class PostInput
{
    /** Общая ошибка кодировки для форм ввода текста. */
    public const ENCODING_ERROR = 'Текст содержит недопустимые символы: ожидается корректный UTF-8 без управляющих символов.';

    /**
     * Заголовок темы вне настроенных границ.
     * @return string[]
     */
    public static function titleErrors(string $title): array
    {
        [$titleMin, $titleMax] = Post::titleLimits();
        if (mb_strlen($title) < $titleMin || mb_strlen($title) > $titleMax) {
            return ['Заголовок: от ' . $titleMin . ' до ' . $titleMax . ' символов.'];
        }
        return [];
    }

    /**
     * Тело сообщения вне настроенных границ (минимум и максимум).
     * @return string[]
     */
    public static function bodyErrors(string $body): array
    {
        $errors = [];
        $minBody = Post::minBody();
        if ($minBody > 0 && mb_strlen(trim($body)) < $minBody) $errors[] = 'Сообщение слишком короткое: минимум ' . $minBody . ' символов.';
        if (mb_strlen($body) > Post::maxBody())                $errors[] = 'Сообщение слишком длинное: максимум ' . Post::maxBody() . ' символов.';
        return $errors;
    }

    /**
     * Проверка формы ввода: заголовок (если площадка его проверяет), затем тело.
     * @return string[]
     */
    public static function validate(string $title, string $body, bool $checkTitle): array
    {
        return array_merge($checkTitle ? self::titleErrors($title) : [], self::bodyErrors($body));
    }

    /**
     * Сообщение и привязка вложений — под одной блокировкой темы, чтобы состав
     * вложений не отставал от сообщения (единое правило атомарности, как в
     * Post::delete / ScheduledTopic::publishOne). Блокировка реентерабельна.
     * @param array<int,mixed> $attachmentIds
     * @return array<string,mixed> созданное сообщение
     */
    public static function createPost(int $topicId, string $body, array $attachmentIds): array
    {
        return Files::withLock('topics/' . $topicId . '.json', function () use ($topicId, $body, $attachmentIds): array {
            $post = Post::create($topicId, Auth::id(), $body);
            Topic::onNewPost($topicId, Auth::id(), (int)$post['id']);
            Attachment::bind($attachmentIds, Auth::id(), $topicId, (int)$post['id']);
            return $post;
        });
    }
}