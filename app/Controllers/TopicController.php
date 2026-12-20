<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\Db;
use App\Core\Files;
use App\Core\Paginator;
use App\Core\Request;
use App\Core\Session;
use App\Core\ViewCounter;
use App\Models\Attachment;
use App\Models\Category;
use App\Models\ModerationLog;
use App\Models\Poll;
use App\Models\Post;
use App\Models\Reads;
use App\Models\ScheduledTopic;
use App\Models\Section;
use App\Models\Topic;
use App\Models\User;

/**
 * Страница темы и действия над ней.
 *
 * v6 (perf): посадка на первое непрочитанное считается запросами (COUNT +
 * первый подходящий id), а не чтением метаданных ВСЕЙ темы в память: на теме
 * в тысячу сообщений это разница между «тысяча строк в PHP» и тремя
 * индексными обращениями. Порядок и выбор сообщения не изменились.
 * Список разделов для «переместить» грузится только тем, у кого есть право
 * topic.move — остальным он не нужен (шаблон рисует его под тем же правом).
 *
 * Новостные темы: флаг is_news переключается тем же moderate(), что и
 * pin/close (право topic.news, лог topic.news/topic.unnews). Контент карточки
 * ленты замораживает Feed, контроллер страницы темы не меняется.
 */
final class TopicController extends Controller
{
    private const ENCODING_ERROR = 'Текст содержит недопустимые символы: ожидается корректный UTF-8 без управляющих символов.';

    public function show(string $id): void
    {
        $topic = Topic::find((int)$id);
        if (!$topic) $this->abort(404, 'Тема не найдена.');
        $section = Section::find((int)$topic['section_id']);
        if (!$section) $this->abort(404, 'Раздел темы не найден.');

        $page = Paginator::currentPage();
        $anchorPost = 0;
        $landing = false;

        if (Auth::check() && !isset($_GET['page'])) {
            [$page, $anchorPost] = $this->landing((int)$id, Auth::id());
            $landing = true;
        }

        ViewCounter::touch((int)$id);
        $result = Post::page((int)$id, $page);
        $leadPost = Post::first((int)$id);

        if (Auth::check() && $result['items'] !== []) {
            Reads::mark(Auth::id(), (int)$id, (int)$result['items'][count($result['items']) - 1]['id']);
        }

        $authorIds = [(int)$topic['author_id']];
        if ($leadPost !== null) {
            $authorIds[] = (int)$leadPost['author_id'];
            if (!empty($leadPost['updated_by'])) $authorIds[] = (int)$leadPost['updated_by'];
        }
        foreach ($result['items'] as $post) {
            $authorIds[] = (int)$post['author_id'];
            if (!empty($post['updated_by'])) $authorIds[] = (int)$post['updated_by'];
        }

        // Список разделов нужен только для инструмента «переместить».
        $canMove = can('topic.move');

        $this->view('topic/show', [
            'title'          => $topic['title'],
            'topic'          => $topic,
            'section'        => $section,
            'leadPost'       => $leadPost,
            'posts'          => $result['items'],
            'pagination'     => $result,
            'views'          => ViewCounter::get((int)$id),
            'users'          => User::mapFor($authorIds),
            'moveCategories' => $canMove ? Category::all() : [],
            'moveSections'   => $canMove ? Section::grouped() : [],
            'canonical'      => '/topic/' . (int)$id . '?page=' . (int)$result['page'],
            'landing'        => $landing,
            'anchorPost'     => $anchorPost,
            'poll'           => Poll::panel((int)$id, $topic),
        ]);
    }

    public function create(string $id): void
    {
        $this->requirePermission('post.create');
        $this->requirePermission('topic.create');

        $section = Section::find((int)$id);
        if (!$section) $this->abort(404, 'Раздел не найден.');

        $this->view('topic/create', ['title' => 'Новая тема', 'section' => $section]);
    }

    public function store(string $id): void
    {
        $this->requirePermission('post.create');
        $this->requirePermission('topic.create');
        $this->throttle('topic.create', 5, 300, '/section/' . $id . '/new-topic', (string)Auth::id());

        $section = Section::find((int)$id);
        if (!$section) $this->abort(404, 'Раздел не найден.');

        $this->publish($section, '/section/' . (int)$section['id'] . '/new-topic', []);
    }

    public function storeQuick(): void
    {
        $this->requirePermission('post.create');
        $this->requirePermission('topic.create');

        $returnTo = self::composerReturnTo(Request::input('return_to', '/'));
        $this->throttle('topic.create', 5, 300, $returnTo, (string)Auth::id());

        $sectionId = (int)Request::input('section_id', '0');
        $section   = Section::find($sectionId);

        $flags = [
            'is_pinned' => can('topic.pin') && Request::input('is_pinned') === '1',
            'is_closed' => can('topic.close') && Request::input('is_closed') === '1',
            'is_news'   => can('topic.news') && Request::input('is_news') === '1',
        ];
        $oldExtra = [
            'composer'   => '1',
            'section_id' => (string)$sectionId,
            'is_pinned'  => Request::input('is_pinned'),
            'is_closed'  => Request::input('is_closed'),
            'is_news'    => Request::input('is_news'),
        ];

        if (!$section) {
            Session::flash('error', 'Выберите раздел для публикации.');
            Session::flashOld($oldExtra + [
                'title' => trim(Request::text('title')),
                'body'  => rtrim(Request::text('body')),
            ]);
            redirect($returnTo);
        }

        $this->publish($section, $returnTo, $oldExtra, $flags);
    }

    private function publish(array $section, string $errorRedirect, array $oldExtra, array $flags = []): never
    {
        $title = trim(Request::text('title'));
        $body  = rtrim(Request::text('body'));

        if (Request::invalidText() !== []) {
            Session::flash('error', self::ENCODING_ERROR);
            Session::flashOld($oldExtra + ['title' => $title, 'body' => $body]);
            redirect($errorRedirect);
        }

        $pollInput = Request::postArray('poll');
        $wantPoll  = Request::input('poll_enabled') === '1' && can('poll.create');
        $pollData  = null;

        $scheduleInput = Request::input('publish_at');
        $wantSchedule  = Request::input('schedule_enabled') === '1' && can('scheduled.create');
        $publishAt     = null;

        [$titleMin, $titleMax] = Post::titleLimits();
        $minBody = Post::minBody();
        $errors = [];
        if (mb_strlen($title) < $titleMin || mb_strlen($title) > $titleMax) $errors[] = 'Заголовок: от ' . $titleMin . ' до ' . $titleMax . ' символов.';
        if ($minBody > 0 && mb_strlen(trim($body)) < $minBody)              $errors[] = 'Сообщение слишком короткое: минимум ' . $minBody . ' символов.';
        if (mb_strlen($body) > Post::maxBody())                             $errors[] = 'Сообщение слишком длинное: максимум ' . Post::maxBody() . ' символов.';

        if ($wantPoll) {
            $poll = Poll::normalize($pollInput);
            foreach ($poll['errors'] as $error) $errors[] = $error;
            $pollData = $poll['data'];
        }

        if ($wantSchedule) {
            $publishAt = ScheduledTopic::parseTime($scheduleInput);
            $timeError = ScheduledTopic::timeError($publishAt);
            if ($timeError !== null) $errors[] = $timeError;
        }

        if ($errors) {
            foreach ($errors as $error) Session::flash('error', $error);
            Session::flashOld($oldExtra + [
                'title'            => $title,
                'body'             => $body,
                'poll_enabled'     => $wantPoll ? '1' : '0',
                'poll'             => $pollInput,
                'schedule_enabled' => $wantSchedule ? '1' : '0',
                'publish_at'       => $scheduleInput,
            ]);
            redirect($errorRedirect);
        }

        if ($wantSchedule) {
            $user = Auth::user();
            $item = ScheduledTopic::create([
                'section_id'  => (int)$section['id'],
                'author_id'   => Auth::id(),
                'author_name' => (string)$user['username'],
                'title'       => $title,
                'body'        => $body,
                'poll'        => $pollData,
                'is_pinned'   => !empty($flags['is_pinned']),
                'is_closed'   => !empty($flags['is_closed']),
                'is_news'     => !empty($flags['is_news']),
                'publish_at'  => (int)$publishAt,
                'attachments' => Request::postArray('attachment_ids'),
            ]);
            // Файлы закреплены внутри ScheduledTopic::create (под блокировкой записи).

            ModerationLog::record(
                'scheduled.create',
                'Тема «' . $title . '» запланирована на ' . format_date((int)$publishAt)
                    . ' (раздел «' . $section['title'] . '»)',
                0,
                ['scheduled_id' => (int)$item['id'], 'section_id' => (int)$section['id'], 'publish_at' => (int)$publishAt]
            );

            Session::flash('success', 'Публикация запланирована: ' . format_date((int)$publishAt) . '.');
            redirect('/scheduled');
        }

        $topic = Topic::create((int)$section['id'], Auth::id(), $title);

        // Создание первого сообщения и привязка вложений — под одной блокировкой
        // темы, чтобы состав вложений не отставал от сообщения (единое правило
        // атомарности, как в Post::delete / ScheduledTopic::publishOne).
        $attachmentIds = Request::postArray('attachment_ids');
        $post = Files::withLock('topics/' . (int)$topic['id'] . '.json', function () use ($topic, $body, $attachmentIds): array {
            $post = Post::create((int)$topic['id'], Auth::id(), $body);
            Topic::onNewPost((int)$topic['id'], Auth::id(), (int)$post['id']);
            Attachment::bind($attachmentIds, Auth::id(), (int)$topic['id'], (int)$post['id']);
            return $post;
        });

        if ($pollData !== null) {
            $poll = Poll::create((int)$topic['id'], Auth::id(), $pollData);
            ModerationLog::record(
                'poll.create',
                'Опрос «' . $poll['question'] . '» в теме «' . $title . '»: ' . Poll::describe($poll),
                (int)$topic['id']
            );
        }

        if (!empty($flags['is_pinned'])) Topic::toggleFlag((int)$topic['id'], 'is_pinned');
        if (!empty($flags['is_closed'])) Topic::toggleFlag((int)$topic['id'], 'is_closed');
        if (!empty($flags['is_news'])) Topic::toggleFlag((int)$topic['id'], 'is_news');

        Session::flash('success', 'Тема создана.');
        redirect('/topic/' . $topic['id']);
    }

    private static function composerReturnTo(string $value): string
    {
        return preg_match('#^/(?:section/\d+)?$#', $value) === 1 ? $value : '/';
    }

    public function reply(string $id): void
    {
        $this->requirePermission('post.create');
        $this->throttle('post.create', 10, 60, '/topic/' . $id, (string)Auth::id());

        $topic = Topic::find((int)$id);
        if (!$topic) $this->abort(404, 'Тема не найдена.');

        if (!empty($topic['is_closed'])) {
            Session::flash('error', 'Тема закрыта для ответов.');
            redirect('/topic/' . $topic['id']);
        }

        $body = rtrim(Request::text('body'));

        if (Request::invalidText() !== []) {
            Session::flash('error', self::ENCODING_ERROR);
            Session::flashOld([
                'body' => $body,
                'schedule_enabled' => Request::input('schedule_enabled'),
                'publish_at'       => Request::input('publish_at'),
            ]);
            redirect(topic_url((int)$id, Post::pages((int)$id), 'reply'));
        }

        $minBody = Post::minBody();
        if ($minBody > 0 && mb_strlen(trim($body)) < $minBody) {
            Session::flash('error', 'Сообщение слишком короткое: минимум ' . $minBody . ' символов.');
            Session::flashOld([
                'body' => $body,
                'schedule_enabled' => Request::input('schedule_enabled'),
                'publish_at'       => Request::input('publish_at'),
            ]);
            redirect(topic_url((int)$id, Post::pages((int)$id), 'reply'));
        }
        if (mb_strlen($body) > Post::maxBody()) {
            Session::flash('error', 'Сообщение слишком длинное: максимум ' . Post::maxBody() . ' символов.');
            Session::flashOld([
                'body' => mb_substr($body, 0, Post::maxBody()),
                'schedule_enabled' => Request::input('schedule_enabled'),
                'publish_at'       => Request::input('publish_at'),
            ]);
            redirect(topic_url((int)$id, Post::pages((int)$id), 'reply'));
        }

        // Отложенная публикация ответа (picker в форме ответа).
        $scheduleInput = Request::input('publish_at');
        if (Request::input('schedule_enabled') === '1' && can('scheduled.create')) {
            $publishAt = ScheduledTopic::parseTime($scheduleInput);
            $timeError = ScheduledTopic::timeError($publishAt);
            if ($timeError !== null) {
                Session::flash('error', $timeError);
                Session::flashOld(['body' => $body, 'schedule_enabled' => '1', 'publish_at' => $scheduleInput]);
                redirect(topic_url((int)$id, Post::pages((int)$id), 'reply'));
            }
            $user = Auth::user();
            $item = ScheduledTopic::create([
                'kind'            => 'post',
                'target_topic_id' => (int)$topic['id'],
                'section_id'      => (int)$topic['section_id'],
                'author_id'       => Auth::id(),
                'author_name'     => (string)$user['username'],
                'title'           => '',
                'body'            => $body,
                'publish_at'      => (int)$publishAt,
                'attachments'     => Request::postArray('attachment_ids'),
            ]);
            // Файлы закреплены внутри ScheduledTopic::create (под блокировкой записи).
            ModerationLog::record(
                'scheduled.create',
                'Сообщение в теме «' . $topic['title'] . '» запланировано на ' . format_date((int)$publishAt),
                0,
                ['scheduled_id' => (int)$item['id'], 'target_topic_id' => (int)$topic['id'], 'publish_at' => (int)$publishAt]
            );
            Session::flash('success', 'Публикация запланирована: ' . format_date((int)$publishAt) . '.');
            redirect('/scheduled');
        }

        // Ответ и привязка вложений — под одной блокировкой темы (атомарность).
        $attachmentIds = Request::postArray('attachment_ids');
        $post = Files::withLock('topics/' . (int)$topic['id'] . '.json', function () use ($topic, $body, $attachmentIds): array {
            $post = Post::create((int)$topic['id'], Auth::id(), $body);
            Topic::onNewPost((int)$topic['id'], Auth::id(), (int)$post['id']);
            Attachment::bind($attachmentIds, Auth::id(), (int)$topic['id'], (int)$post['id']);
            return $post;
        });

        Session::flash('success', 'Сообщение добавлено.');
        redirect(topic_url((int)$topic['id'], Post::pages((int)$topic['id']), 'post-' . (int)$post['id']));
    }

    public function pin(string $id): void
    {
        $this->moderate($id, 'is_pinned', 'topic.pin');
    }

    public function close(string $id): void
    {
        $this->moderate($id, 'is_closed', 'topic.close');
    }

    public function news(string $id): void
    {
        $this->moderate($id, 'is_news', 'topic.news');
    }

    public function move(string $id): void
    {
        $this->requirePermission('topic.move');

        $topic = Topic::find((int)$id);
        if (!$topic) $this->abort(404, 'Тема не найдена.');

        $sectionId = (int)Request::input('section_id', '0');
        $section = Section::find($sectionId);
        if (!$section) {
            Session::flash('error', 'Раздел не найден.');
            redirect('/topic/' . $id);
        }
        if ($sectionId === (int)$topic['section_id']) {
            Session::flash('error', 'Тема уже находится в этом разделе.');
            redirect('/topic/' . $id);
        }

        $fromSection = Section::find((int)$topic['section_id']);
        Topic::moveTo((int)$id, $sectionId);

        $actor = Auth::user();
        ModerationLog::add(
            'topic.move',
            (int)$actor['id'],
            (string)$actor['username'],
            'Тема «' . $topic['title'] . '» из «' . ($fromSection['title'] ?? '?') . '» в «' . $section['title'] . '»',
            (int)$topic['id']
        );

        Session::flash('success', 'Тема перемещена в раздел «' . $section['title'] . '».');
        redirect('/topic/' . $id);
    }

    public function delete(string $id): void
    {
        $topic = Topic::find((int)$id);
        if (!$topic) $this->abort(404, 'Тема не найдена.');

        $this->requirePermissionFor('topic.delete', (int)$topic['author_id']);

        $section = Section::find((int)$topic['section_id']);
        // Вложения удаляются внутри Topic::delete (под блокировкой темы) —
        // единообразно с каскадом user.purge; отдельный вызов здесь не нужен.
        Topic::delete((int)$id);

        $actor = Auth::user();
        ModerationLog::add(
            'topic.delete',
            (int)$actor['id'],
            (string)$actor['username'],
            'Тема «' . $topic['title'] . '» (сообщений: ' . (int)$topic['posts_count'] . ')',
            0
        );

        Session::flash('success', 'Тема «' . $topic['title'] . '» удалена вместе со всеми сообщениями.');
        redirect($section ? '/section/' . $section['id'] : '/');
    }

    private function moderate(string $id, string $flag, string $permission): void
    {
        $this->requirePermission($permission);
        if (!Topic::find((int)$id)) $this->abort(404, 'Тема не найдена.');

        $topic = Topic::toggleFlag((int)$id, $flag);
        $messages = [
            'is_pinned' => $topic['is_pinned'] ? 'Тема закреплена.' : 'Тема откреплена.',
            'is_closed' => $topic['is_closed'] ? 'Тема закрыта.' : 'Тема открыта.',
            'is_news'   => $topic['is_news'] ? 'Тема отмечена как новость.' : 'Статус новости снят.',
        ];

        $actions = [
            'is_pinned' => $topic['is_pinned'] ? 'topic.pin' : 'topic.unpin',
            'is_closed' => $topic['is_closed'] ? 'topic.close' : 'topic.open',
            'is_news'   => $topic['is_news'] ? 'topic.news' : 'topic.unnews',
        ];
        $actor = Auth::user();
        ModerationLog::add($actions[$flag], (int)$actor['id'], (string)$actor['username'], 'Тема «' . $topic['title'] . '»', (int)$topic['id']);

        Session::flash('success', $messages[$flag]);
        redirect('/topic/' . $id);
    }

    /**
     * Посадка на первое непрочитанное: [страница, id сообщения].
     *
     *Прежнее правило сохранено дословно: берём первое сообщение с
     * id > водяной метки И created_at > baseline (id в теме возрастают, поэтому
     * «первое после метки, но свежее baseline» = минимальный id с обоими
     * условиями). Если такого нет — последнее сообщение темы.
     * Метаданные всей темы больше не читаются: COUNT + первый id + позиция.
     */
    private function landing(int $topicId, int $userId): array
    {
        $total = Post::count($topicId);
        if ($total === 0) return [1, 0];

        $watermark = Reads::watermark($userId, $topicId);
        $baseline  = Reads::baseline($userId);

        $firstId = Db::scalar(
            'SELECT id FROM posts WHERE topic_id = ? AND id > ? AND created_at > ? ORDER BY id LIMIT 1',
            [$topicId, $watermark, $baseline]
        );

        if ($firstId !== null) {
            $before = (int)(Db::scalar(
                'SELECT COUNT(*) FROM posts WHERE topic_id = ? AND id < ?',
                [$topicId, (int)$firstId]
            ) ?? 0);
            return [intdiv($before, Paginator::PER_PAGE) + 1, (int)$firstId];
        }

        $lastId = (int)(Db::scalar('SELECT MAX(id) FROM posts WHERE topic_id = ?', [$topicId]) ?? 0);
        return [intdiv(max(0, $total - 1), Paginator::PER_PAGE) + 1, $lastId];
    }
}