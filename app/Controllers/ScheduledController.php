<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\Files;
use App\Core\Paginator;
use App\Core\Request;
use App\Core\Session;
use App\Models\Attachment;
use App\Models\Category;
use App\Models\ModerationLog;
use App\Models\Poll;
use App\Models\Post;
use App\Models\ScheduledTopic;
use App\Models\Section;

/**
 * Отложенные публикации (темы и ответы): личный список, правка, удаление,
 * досрочная публикация. Права общие: scheduled.create / scheduled.edit /
 * scheduled.publish / scheduled.delete (уровни «свои/все»).
 */
final class ScheduledController extends Controller
{
    private const ENCODING_ERROR = 'Текст содержит недопустимые символы: ожидается корректный UTF-8 без управляющих символов.';

    public function index(): void
    {
        $this->requireAuth();
        if (!can('scheduled.create')
            && !can_for('scheduled.edit', Auth::id())
            && !can_for('scheduled.publish', Auth::id())
            && !can_for('scheduled.delete', Auth::id())) {
            $this->abort(403, 'Недостаточно прав для работы с отложенными публикациями.');
        }

        $result = ScheduledTopic::page(Paginator::currentPage(), Auth::id(), null, 'pending');

        $this->view('scheduled/index', [
            'title'      => 'Отложенные публикации',
            'items'      => $result['items'],
            'pagination' => $result,
        ]);
    }

    public function edit(string $id): void
    {
        $item = ScheduledTopic::find((int)$id);
        if (!$item) $this->abort(404, 'Отложенная публикация не найдена.');
        $this->requirePermissionFor('scheduled.edit', (int)$item['author_id']);

        if (($item['status'] ?? '') !== 'pending') {
            Session::flash('error', 'Эту публикацию уже нельзя редактировать.');
            redirect($this->returnTo());
        }

        $this->view('scheduled/form', [
            'title'      => 'Отложенная публикация — редактирование',
            'item'       => $item,
            'categories' => Category::all(),
            'grouped'    => Section::grouped(),
            'returnTo'   => $this->returnTo(),
        ]);
    }

    public function update(string $id): void
    {
        $item = ScheduledTopic::find((int)$id);
        if (!$item) $this->abort(404, 'Отложенная публикация не найдена.');
        $this->requirePermissionFor('scheduled.edit', (int)$item['author_id']);

        $back = '/scheduled/' . (int)$id . '/edit';
        $this->throttle('scheduled.update', 10, 300, $back, (string)Auth::id());

        if (($item['status'] ?? '') !== 'pending') {
            Session::flash('error', 'Эту публикацию уже нельзя редактировать.');
            redirect($this->returnTo());
        }

        // Отложенный ответ: правятся только текст и время выхода.
        if (ScheduledTopic::isPost($item)) {
            $body          = rtrim(Request::postText('body'));
            $scheduleInput = Request::post('publish_at');
            $publishAt     = ScheduledTopic::parseTime($scheduleInput);

            $errors = [];
            if (Request::invalidText() !== [])     $errors[] = self::ENCODING_ERROR;
            $minBody = Post::minBody();
            if ($minBody > 0 && mb_strlen(trim($body)) < $minBody) $errors[] = 'Сообщение слишком короткое: минимум ' . $minBody . ' символов.';
            if (mb_strlen($body) > Post::maxBody()) $errors[] = 'Сообщение слишком длинное: максимум ' . Post::maxBody() . ' символов.';
            $timeError = ScheduledTopic::timeError($publishAt);
            if ($timeError !== null)               $errors[] = $timeError;

            if ($errors) {
                foreach ($errors as $error) Session::flash('error', $error);
                Session::flashOld(['body' => $body, 'publish_at' => $scheduleInput]);
                redirect($back);
            }

            $attachmentIds = Request::postArray('attachment_ids');
            // replace + синхронизация вложений — под одной блокировкой записи,
            // чтобы созревшая публикация не выпустилась между правкой и закреплением
            // файлов. Владелец операций — редактор (Auth::id()): модератор, правящий
            // чужую публикацию, добавляет СВОИ черновики (как при правке сообщения).
            $updated = Files::withLock('scheduled/' . (int)$id . '.json', function () use ($id, $body, $publishAt, $attachmentIds): ?array {
                $updated = ScheduledTopic::replace((int)$id, ['body' => $body, 'publish_at' => (int)$publishAt, 'attachments' => $attachmentIds]);
                if ($updated !== null) {
                    Attachment::syncScheduled($attachmentIds, Auth::id(), (int)$id);
                }
                return $updated;
            });
            if ($updated === null) {
                Session::flash('error', 'Публикация уже обработана — изменения не сохранены.');
                redirect($this->returnTo());
            }

            $changes = ModerationLog::diff(
                ['publish_at' => format_date((int)$item['publish_at']), 'body' => (string)$item['body']],
                ['publish_at' => format_date((int)$updated['publish_at']), 'body' => (string)$updated['body']],
                ['publish_at' => 'время публикации', 'body' => 'текст'],
                ['body']
            );
            $actor = Auth::user();
            ModerationLog::add(
                'scheduled.update',
                (int)$actor['id'],
                (string)$actor['username'],
                'Отложенная публикация #' . (int)$id . ' «' . ScheduledTopic::displayTitle($updated) . '» (автор ' . $item['author_name'] . '): '
                    . ($changes === [] ? 'сохранена без изменений' : implode('; ', $changes)),
                0,
                ['scheduled_id' => (int)$id, 'before' => ['publish_at' => (int)$item['publish_at']], 'after' => ['publish_at' => (int)$updated['publish_at']]]
            );
            Session::flash('success', 'Отложенная публикация обновлена.');
            redirect($this->returnTo());
        }

        $title     = trim(Request::postText('title'));
        $body      = rtrim(Request::postText('body'));
        $sectionId = (int)Request::post('section_id', '0');
        $section   = Section::find($sectionId);

        $scheduleInput = Request::post('publish_at');
        $publishAt     = ScheduledTopic::parseTime($scheduleInput);

        $pollInput  = Request::postArray('poll');
        $wantPoll   = Request::post('poll_enabled') === '1';
        $pollData   = $item['poll'] ?? null;
        $pollErrors = [];
        // При выключенных опросах черновик опроса сохраняется как есть
        // (та же ветка, что и при отсутствии права poll.create).
        if (can('poll.create') && Poll::enabled()) {
            $pollData = null;
            if ($wantPoll) {
                $poll       = Poll::normalize($pollInput);
                $pollErrors = $poll['errors'];
                $pollData   = $poll['data'];
            }
        }

        $errors = [];
        if (Request::invalidText() !== [])                     $errors[] = self::ENCODING_ERROR;
        if ($section === null)                                 $errors[] = 'Выберите раздел для публикации.';
        [$titleMin, $titleMax] = Post::titleLimits();
        $minBody = Post::minBody();
        if (mb_strlen($title) < $titleMin || mb_strlen($title) > $titleMax) $errors[] = 'Заголовок: от ' . $titleMin . ' до ' . $titleMax . ' символов.';
        if ($minBody > 0 && mb_strlen(trim($body)) < $minBody)              $errors[] = 'Сообщение слишком короткое: минимум ' . $minBody . ' символов.';
        if (mb_strlen($body) > Post::maxBody())                             $errors[] = 'Сообщение слишком длинное: максимум ' . Post::maxBody() . ' символов.';
        $timeError = ScheduledTopic::timeError($publishAt);
        if ($timeError !== null)                               $errors[] = $timeError;
        foreach ($pollErrors as $error)                        $errors[] = $error;

        if ($errors) {
            foreach ($errors as $error) Session::flash('error', $error);
            Session::flashOld([
                'title'        => $title,
                'body'         => $body,
                'section_id'   => (string)$sectionId,
                'publish_at'   => $scheduleInput,
                'poll_enabled' => $wantPoll ? '1' : '0',
                'poll'         => $pollInput,
                'is_pinned'    => Request::post('is_pinned'),
                'is_closed'    => Request::post('is_closed'),
                'is_news'      => Request::post('is_news'),
            ]);
            redirect($back);
        }

        $attachmentIds = Request::postArray('attachment_ids');
        $replaceData = [
            'section_id' => $sectionId,
            'title'      => $title,
            'body'       => $body,
            'poll'       => $pollData,
            'is_pinned'  => can('topic.pin') ? Request::post('is_pinned') === '1' : !empty($item['is_pinned']),
            'is_closed'  => can('topic.close') ? Request::post('is_closed') === '1' : !empty($item['is_closed']),
            'is_news'    => can('topic.news') ? Request::post('is_news') === '1' : !empty($item['is_news']),
            'publish_at' => (int)$publishAt,
            'attachments' => $attachmentIds,
        ];
        // replace + синхронизация вложений — под одной блокировкой записи (атомарность),
        // владелец операций — редактор (Auth::id()), как при правке сообщения.
        $updated = Files::withLock('scheduled/' . (int)$id . '.json', function () use ($id, $replaceData, $attachmentIds): ?array {
            $updated = ScheduledTopic::replace((int)$id, $replaceData);
            if ($updated !== null) {
                Attachment::syncScheduled($attachmentIds, Auth::id(), (int)$id);
            }
            return $updated;
        });
        if ($updated === null) {
            Session::flash('error', 'Публикация уже обработана — изменения не сохранены.');
            redirect($this->returnTo());
        }

        $fromSection = Section::find((int)$item['section_id']);
        $changes = ModerationLog::diff(
            [
                'title'      => (string)$item['title'],
                'section'    => (string)($fromSection['title'] ?? '?'),
                'publish_at' => format_date((int)$item['publish_at']),
                'body'       => (string)$item['body'],
                'is_pinned'  => !empty($item['is_pinned']),
                'is_closed'  => !empty($item['is_closed']),
                'is_news'    => !empty($item['is_news']),
                'poll'       => is_array($item['poll'] ?? null) ? Poll::describe($item['poll']) : '',
            ],
            [
                'title'      => (string)$updated['title'],
                'section'    => (string)$section['title'],
                'publish_at' => format_date((int)$updated['publish_at']),
                'body'       => (string)$updated['body'],
                'is_pinned'  => !empty($updated['is_pinned']),
                'is_closed'  => !empty($updated['is_closed']),
                'is_news'    => !empty($updated['is_news']),
                'poll'       => is_array($updated['poll'] ?? null) ? Poll::describe($updated['poll']) : '',
            ],
            [
                'title'      => 'заголовок',
                'section'    => 'раздел',
                'publish_at' => 'время публикации',
                'body'       => 'текст',
                'is_pinned'  => 'закреплена',
                'is_closed'  => 'закрыта',
                'is_news'    => 'новость',
                'poll'       => 'опрос',
            ],
            ['body']
        );

        $actor = Auth::user();
        ModerationLog::add(
            'scheduled.update',
            (int)$actor['id'],
            (string)$actor['username'],
            'Отложенная публикация #' . (int)$id . ' «' . $updated['title'] . '» (автор ' . $item['author_name'] . '): '
                . ($changes === [] ? 'сохранена без изменений' : implode('; ', $changes)),
            0,
            [
                'scheduled_id' => (int)$id,
                'before' => ['publish_at' => (int)$item['publish_at'], 'section_id' => (int)$item['section_id']],
                'after'  => ['publish_at' => (int)$updated['publish_at'], 'section_id' => $sectionId],
            ]
        );

        Session::flash('success', 'Отложенная публикация обновлена.');
        redirect($this->returnTo());
    }

    public function delete(string $id): void
    {
        $item = ScheduledTopic::find((int)$id);
        if (!$item) $this->abort(404, 'Отложенная публикация не найдена.');
        $this->requirePermissionFor('scheduled.delete', (int)$item['author_id']);

        $deleted = ScheduledTopic::delete((int)$id);
        if ($deleted === null) {
            Session::flash('error', 'Публикация уже удалена.');
            redirect($this->returnTo());
        }

        $actor = Auth::user();
        ModerationLog::add(
            'scheduled.delete',
            (int)$actor['id'],
            (string)$actor['username'],
            'Отложенная публикация #' . (int)$id . ' «' . ScheduledTopic::displayTitle($deleted) . '» (автор ' . $deleted['author_name']
                . ', статус: ' . ScheduledTopic::statusLabel((string)$deleted['status'])
                . ', планировалась на ' . format_date((int)$deleted['publish_at']) . ') удалена',
            0,
            ['scheduled_id' => (int)$id, 'status' => (string)$deleted['status']]
        );

        Session::flash('success', 'Отложенная публикация удалена.');
        redirect($this->returnTo());
    }

    /** «Опубликовать сейчас» — досрочный выпуск темы или ответа. */
    public function publishNow(string $id): void
    {
        $item = ScheduledTopic::find((int)$id);
        if (!$item) $this->abort(404, 'Отложенная публикация не найдена.');
        $this->requirePermissionFor('scheduled.publish', (int)$item['author_id']);

        $this->throttle('scheduled.publish', 5, 300, $this->returnTo(), (string)Auth::id());

        $actor  = Auth::user();
        $result = ScheduledTopic::publishOne((int)$id, true, (int)$actor['id'], (string)$actor['username']);

        if (!empty($result['ok'])) {
            $isPost = ($result['kind'] ?? 'topic') === 'post';
            Session::flash('success', $isPost ? 'Сообщение опубликовано досрочно.' : 'Тема опубликована досрочно.');
            if ($isPost) {
                redirect(topic_url(
                    (int)$result['topic_id'],
                    Post::pageOf((int)$result['topic_id'], (int)$result['post_id']),
                    'post-' . (int)$result['post_id']
                ));
            }
            redirect('/topic/' . (int)$result['topic_id']);
        }

        Session::flash('error', (string)($result['error'] ?? 'Не удалось опубликовать.'));
        redirect($this->returnTo());
    }

    private function returnTo(): string
    {
        $value = Request::post('return_to', '/scheduled');
        return preg_match('#^/(?:scheduled|moderation/scheduled)$#', $value) === 1 ? $value : '/scheduled';
    }
}