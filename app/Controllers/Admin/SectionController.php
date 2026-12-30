<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Paginator;
use App\Core\Request;
use App\Core\Session;
use App\Models\Category;
use App\Models\ModerationLog;
use App\Models\ScheduledTopic;
use App\Models\Section;
use App\Models\Stats;
use App\Models\Topic;

final class SectionController extends BaseController
{
    private const ENCODING_ERROR = 'Текст содержит недопустимые символы: ожидается корректный UTF-8 без управляющих символов.';

    public function index(): void
    {
        $this->requirePermission('admin.structure');

        $categories = [];
        foreach (Category::all() as $category) $categories[(int)$category['id']] = $category;

        $result = Paginator::paginate(Section::all(), Paginator::currentPage());

        $this->view('admin/sections', [
            'title'      => 'Разделы',
            'sections'   => $result['items'],
            'pagination' => $result,
            'categories' => $categories,
            'stats'      => Stats::sectionStats(),
        ]);
    }

    public function create(): void
    {
        $this->requirePermission('admin.structure');
        $this->view('admin/section_form', ['title' => 'Новый раздел', 'section' => null, 'categories' => Category::all()]);
    }

    public function store(): void
    {
        $this->requirePermission('admin.structure');
        [$errors, $fields] = $this->validated();

        // Раньше невалидный UTF-8 в названии обнулял ВЕСЬ файл sections.json
        if (Request::invalidText() !== []) {
            Session::flash('error', self::ENCODING_ERROR);
            Session::flashOld($fields);
            redirect('/admin/sections/new');
        }

        if ($errors) {
            foreach ($errors as $error) Session::flash('error', $error);
            Session::flashOld($fields);
            redirect('/admin/sections/new');
        }

        $section = Section::create($fields['category_id'], $fields['title'], $fields['description'], $fields['position']);
        Stats::refreshSection((int)$section['id']);

        ModerationLog::record(
            'section.create',
            'Раздел «' . $fields['title'] . '» создан (позиция ' . $fields['position'] . ')',
            0,
            ['section_id' => (int)$section['id'], 'category_id' => $fields['category_id']]
        );

        Session::flash('success', 'Раздел создан.');
        redirect('/admin/sections');
    }

    public function edit(string $id): void
    {
        $this->requirePermission('admin.structure');
        $section = Section::find((int)$id);
        if (!$section) $this->abort(404, 'Раздел не найден.');
        $this->view('admin/section_form', ['title' => 'Раздел: ' . $section['title'], 'section' => $section, 'categories' => Category::all()]);
    }

    public function update(string $id): void
    {
        $this->requirePermission('admin.structure');
        $section = Section::find((int)$id);
        if (!$section) $this->abort(404, 'Раздел не найден.');

        [$errors, $fields] = $this->validated();

        if (Request::invalidText() !== []) {
            Session::flash('error', self::ENCODING_ERROR);
            Session::flashOld($fields);
            redirect('/admin/sections/' . $id . '/edit');
        }

        if ($errors) {
            foreach ($errors as $error) Session::flash('error', $error);
            Session::flashOld($fields);
            redirect('/admin/sections/' . $id . '/edit');
        }

        $changes = ModerationLog::diff($section, $fields, [
            'title' => 'название', 'description' => 'описание', 'position' => 'позиция',
        ]);
        if ((int)$section['category_id'] !== $fields['category_id']) {
            $from = Category::find((int)$section['category_id']);
            $to   = Category::find($fields['category_id']);
            $changes[] = 'категория: «' . ($from['title'] ?? '?') . '» → «' . ($to['title'] ?? '?') . '»';
        }

        Section::update((int)$id, $fields);

        ModerationLog::record(
            'section.update',
            'Раздел «' . $section['title'] . '»: '
                . ($changes === [] ? 'сохранён без изменений' : implode('; ', $changes)),
            0,
            ['section_id' => (int)$id, 'before' => $section, 'after' => $fields]
        );

        Session::flash('success', 'Раздел обновлён.');
        redirect('/admin/sections');
    }

    public function delete(string $id): void
    {
        $this->requirePermission('admin.structure');
        $section = Section::find((int)$id);
        if (!$section) $this->abort(404, 'Раздел не найден.');

        if (Topic::countBySection((int)$id) > 0) {
            Session::flash('error', 'В разделе есть темы — удаление запрещено (перенос тем будет позже).');
            redirect('/admin/sections');
        }

        // Ожидающие отложенные публикации тоже держат раздел: иначе черновик
        // в назначенный срок был бы отменён с причиной «раздел удалён».
        $pending = ScheduledTopic::countPendingBySection((int)$id);
        if ($pending > 0) {
            Session::flash('error', 'В разделе есть отложенные публикации (' . $pending
                . ') — сначала удалите их или перенесите в другой раздел (панель модерации → Отложенные публикации).');
            redirect('/admin/sections');
        }

        Section::delete((int)$id);
        Stats::refreshSection((int)$id);

        ModerationLog::record(
            'section.delete',
            'Раздел «' . $section['title'] . '» удалён',
            0,
            ['section_id' => (int)$id, 'before' => $section]
        );

        Session::flash('success', 'Раздел удалён.');
        redirect('/admin/sections');
    }

    private function validated(): array
    {
        $fields = [
            'category_id' => (int)Request::post('category_id', '0'),
            'title'       => trim(Request::postText('title')),
            'description' => trim(Request::postText('description')),
            'position'    => (int)Request::post('position', '0'),
        ];
        $errors = [];
        if (Category::find($fields['category_id']) === null) $errors[] = 'Выберите существующую категорию.';
        if (mb_strlen($fields['title']) < 2 || mb_strlen($fields['title']) > 100) $errors[] = 'Название: от 2 до 100 символов.';
        if (mb_strlen($fields['description']) > 300) $errors[] = 'Описание: до 300 символов.';
        return [$errors, $fields];
    }
}