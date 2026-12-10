<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\Paginator;
use App\Core\Request;
use App\Core\Session;
use App\Core\ViewCounter;
use App\Models\Category;
use App\Models\ModerationLog;
use App\Models\Poll;
use App\Models\Post;
use App\Models\Reads;
use App\Models\ScheduledTopic;
use App\Models\Section;
use App\Models\Topic;
use App\Models\User;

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

        // Без явного ?page показываем первое непрочитанное (или последнее) СРАЗУ,
        // без редиректа. Адрес и подсветку корректирует ui.js (data-landing).
        if (Auth::check() && !isset($_GET['page'])) {
            [$page, $anchorPost] = $this->landing((int)$id, Auth::id());
            $landing = true;
        }

        ViewCounter::touch((int)$id);
        $result = Post::page((int)$id, $page);

        // Первое сообщение темы видно на любой странице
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

        $this->view('topic/show', [
            'title'          => $topic['title'],
            'topic'          => $topic,
            'section'        => $section,
            'leadPost'       => $leadPost,
            'posts'          => $result['items'],
            'pagination'     => $result,
            'views'          => ViewCounter::get((int)$id),
            'users'          => User::mapFor($authorIds),
            'moveCategories' => Category::all(),
            'moveSections'   => Section::grouped(),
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

    /**
     * Быстрая публикация из блока «Что нового?» на главной/в разделе.
     * Раздел приходит полем section_id (селект на главной, hidden в разделе),
     * при ошибке возвращаем на страницу отправки (return_to) с раскрытым блоком.
     */
    public function storeQuick(): void
    {
        $this->requirePermission('post.create');
        $this->requirePermission('topic.create');

        $returnTo = self::composerReturnTo(Request::input('return_to', '/'));
        $this->throttle('topic.create', 5, 300, $returnTo, (string)Auth::id());

        $sectionId = (int)Request::input('section_id', '0');
        $section   = Section::find($sectionId);

        // Закрепить/закрыть сразу может только тот, у кого есть соответствующее право
        $flags = [
            'is_pinned' => can('topic.pin') && Request::input('is_pinned') === '1',
            'is_closed' => can('topic.close') && Request::input('is_closed') === '1',
        ];
        $oldExtra = [
            'composer'   => '1',
            'section_id' => (string)$sectionId,
            'is_pinned'  => Request::input('is_pinned'),
            'is_closed'  => Request::input('is_closed'),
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

    /**
     * Общая валидация и создание темы для полной формы и быстрой публикации.
     * При ошибке — редирект обратно, old-значения (+ $oldExtra) переживают один GET.
     * Если включена отложенная публикация — вместо темы сохраняется черновик
     * с временем выхода (ScheduledTopic), тему выпустит планировщик.
     */
    private function publish(array $section, string $errorRedirect, array $oldExtra, array $flags = []): never
    {
        $title = trim(Request::text('title'));
        $body  = rtrim(Request::text('body'));

        if (Request::invalidText() !== []) {
            Session::flash('error', self::ENCODING_ERROR);
            Session::flashOld($oldExtra + ['title' => $title, 'body' => $body]);
            redirect($errorRedirect);
        }

        // Опрос приезжает вместе с темой из блока «Что нового?» (модальное окно).
        // Без права poll.create поля игнорируем, даже если их прислали руками.
        $pollInput = Request::postArray('poll');
        $wantPoll  = Request::input('poll_enabled') === '1' && can('poll.create');
        $pollData  = null;

        // Отложенная публикация приезжает из модалки планировщика
        // (partials/schedule/picker). Без права scheduled.create поля
        // игнорируем, даже если их прислали руками.
        $scheduleInput = Request::input('publish_at');
        $wantSchedule  = Request::input('schedule_enabled') === '1' && can('scheduled.create');
        $publishAt     = null;

        $errors = [];
        if (mb_strlen($title) < 3 || mb_strlen($title) > 150) $errors[] = 'Заголовок: от 3 до 150 символов.';
        if (mb_strlen(trim($body)) < 2)                       $errors[] = 'Напишите текст сообщения.';
        if (mb_strlen($body) > Post::MAX_BODY)                $errors[] = 'Сообщение слишком длинное: максимум ' . Post::MAX_BODY . ' символов.';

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

        // Отложенная публикация: тема сейчас не создаётся — сохраняем черновик,
        // планировщик (bin/worker.php + tick) выпустит его в назначенный срок.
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
                'publish_at'  => (int)$publishAt,
            ]);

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
        $post = Post::create((int)$topic['id'], Auth::id(), $body);
        Topic::onNewPost((int)$topic['id'], Auth::id(), (int)$post['id']);

        if ($pollData !== null) {
            $poll = Poll::create((int)$topic['id'], Auth::id(), $pollData);
            ModerationLog::record(
                'poll.create',
                'Опрос «' . $poll['question'] . '» в теме «' . $title . '»: ' . Poll::describe($poll),
                (int)$topic['id']
            );
        }

        // Закрепление/закрытие сразу при создании (права проверены в storeQuick)
        if (!empty($flags['is_pinned'])) Topic::toggleFlag((int)$topic['id'], 'is_pinned');
        if (!empty($flags['is_closed'])) Topic::toggleFlag((int)$topic['id'], 'is_closed');

        Session::flash('success', 'Тема создана.');
        redirect('/topic/' . $topic['id']);
    }

    /** Адрес возврата после ошибки быстрой публикации: только главная или раздел. */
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
            Session::flashOld(['body' => $body]);
            redirect(topic_url((int)$id, Post::pages((int)$id), 'reply'));
        }

        if (mb_strlen(trim($body)) < 2) {
            Session::flash('error', 'Напишите текст сообщения.');
            Session::flashOld(['body' => $body]);
            redirect(topic_url((int)$id, Post::pages((int)$id), 'reply'));
        }
        if (mb_strlen($body) > Post::MAX_BODY) {
            Session::flash('error', 'Сообщение слишком длинное: максимум ' . Post::MAX_BODY . ' символов.');
            Session::flashOld(['body' => mb_substr($body, 0, Post::MAX_BODY)]);
            redirect(topic_url((int)$id, Post::pages((int)$id), 'reply'));
        }

        $post = Post::create((int)$topic['id'], Auth::id(), $body);
        Topic::onNewPost((int)$topic['id'], Auth::id(), (int)$post['id']);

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
        Topic::delete((int)$id);

        $actor = Auth::user();
        ModerationLog::add(
            'topic.delete',
            (int)$actor['id'],
            (string)$actor['username'],
            'Тема «' . $topic['title'] . '» (сообщений: ' . (int)$topic['posts_count'] . ')',
            0
        );

        Session::flash('success', 'Тема «' . $topic['title'] . '» удалена вместе с сообщениями.');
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
        ];

        $action = $flag === 'is_pinned'
            ? ($topic['is_pinned'] ? 'topic.pin' : 'topic.unpin')
            : ($topic['is_closed'] ? 'topic.close' : 'topic.open');
        $actor = Auth::user();
        ModerationLog::add($action, (int)$actor['id'], (string)$actor['username'], 'Тема «' . $topic['title'] . '»', (int)$topic['id']);

        Session::flash('success', $messages[$flag]);
        redirect('/topic/' . $id);
    }

    /**
     * Куда посадить пользователя: [страница, id сообщения для якоря].
     * Прочитанным считается сообщение с id <= watermark ИЛИ созданное до baseline
     * (регистрация / «отметить всё прочитанным»).
     */
    private function landing(int $topicId, int $userId): array
    {
        $rows = Post::rows($topicId);
        if ($rows === []) return [1, 0];

        $watermark = Reads::watermark($userId, $topicId);
        $baseline = Reads::baseline($userId);

        foreach ($rows as $i => $row) {
            $id = (int)$row['id'];
            if ($id <= $watermark) continue;
            if ((int)$row['created_at'] <= $baseline) continue;
            return [intdiv($i, Paginator::PER_PAGE) + 1, $id];
        }

        $last = $rows[count($rows) - 1];
        return [intdiv(count($rows) - 1, Paginator::PER_PAGE) + 1, (int)$last['id']];
    }
}