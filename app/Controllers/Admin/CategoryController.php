<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Paginator;
use App\Core\Request;
use App\Core\Session;
use App\Models\Category;
use App\Models\ModerationLog;
use App\Models\Section;

final class CategoryController extends BaseController
{
    private const ENCODING_ERROR = 'Текст содержит недопустимые символы: ожидается корректный UTF-8 без управляющих символов.';

    public function index(): void
    {
        $this->requirePermission('admin.structure');

        $counts = [];
        foreach (Section::all() as $section) {
            $cid = (int)$section['category_id'];
            $counts[$cid] = ($counts[$cid] ?? 0) + 1;
        }

        $result = Paginator::paginate(Category::all(), Paginator::currentPage());

        $this->view('admin/categories', [
            'title'       => 'Категории',
            'categories'  => $result['items'],
            'pagination'  => $result,
            'counts'      => $counts,
        ]);
    }

    public function create(): void
    {
        $this->requirePermission('admin.structure');
        $this->view('admin/category_form', ['title' => 'Новая категория', 'category' => null]);
    }

    public function store(): void
    {
        $this->requirePermission('admin.structure');
        [$errors, $fields] = $this->validated();

        // Раньше невалидный UTF-8 в названии обнулял ВЕСЬ файл categories.json
        if (Request::invalidText() !== []) {
            Session::flash('error', self::ENCODING_ERROR);
            Session::flashOld($fields);
            redirect('/admin/categories/new');
        }

        if ($errors) {
            foreach ($errors as $error) Session::flash('error', $error);
            Session::flashOld($fields);
            redirect('/admin/categories/new');
        }

        $category = Category::create($fields['title'], $fields['description'], $fields['position']);

        ModerationLog::record(
            'category.create',
            'Категория «' . $fields['title'] . '» создана (позиция ' . $fields['position'] . ')',
            0,
            ['category_id' => (int)$category['id']]
        );

        Session::flash('success', 'Категория создана.');
        redirect('/admin/categories');
    }

    public function edit(string $id): void
    {
        $this->requirePermission('admin.structure');
        $category = Category::find((int)$id);
        if (!$category) $this->abort(404, 'Категория не найдена.');
        $this->view('admin/category_form', ['title' => 'Категория: ' . $category['title'], 'category' => $category]);
    }

    public function update(string $id): void
    {
        $this->requirePermission('admin.structure');
        $category = Category::find((int)$id);
        if (!$category) $this->abort(404, 'Категория не найдена.');

        [$errors, $fields] = $this->validated();

        if (Request::invalidText() !== []) {
            Session::flash('error', self::ENCODING_ERROR);
            Session::flashOld($fields);
            redirect('/admin/categories/' . $id . '/edit');
        }

        if ($errors) {
            foreach ($errors as $error) Session::flash('error', $error);
            Session::flashOld($fields);
            redirect('/admin/categories/' . $id . '/edit');
        }

        $changes = ModerationLog::diff($category, $fields, [
            'title' => 'название', 'description' => 'описание', 'position' => 'позиция',
        ]);

        Category::update((int)$id, $fields);

        ModerationLog::record(
            'category.update',
            'Категория «' . $category['title'] . '»: '
                . ($changes === [] ? 'сохранена без изменений' : implode('; ', $changes)),
            0,
            ['category_id' => (int)$id, 'before' => $category, 'after' => $fields]
        );

        Session::flash('success', 'Категория обновлена.');
        redirect('/admin/categories');
    }

    public function delete(string $id): void
    {
        $this->requirePermission('admin.structure');
        $category = Category::find((int)$id);
        if (!$category) $this->abort(404, 'Категория не найдена.');

        if (Section::countByCategory((int)$id) > 0) {
            Session::flash('error', 'В категории есть разделы — сначала удалите или перенесите их.');
            redirect('/admin/categories');
        }

        Category::delete((int)$id);

        ModerationLog::record(
            'category.delete',
            'Категория «' . $category['title'] . '» удалена',
            0,
            ['category_id' => (int)$id, 'before' => $category]
        );

        Session::flash('success', 'Категория удалена.');
        redirect('/admin/categories');
    }

    private function validated(): array
    {
        $fields = [
            'title'       => trim(Request::postText('title')),
            'description' => trim(Request::postText('description')),
            'position'    => (int)Request::post('position', '0'),
        ];
        $errors = [];
        if (mb_strlen($fields['title']) < 2 || mb_strlen($fields['title']) > 100) $errors[] = 'Название: от 2 до 100 символов.';
        if (mb_strlen($fields['description']) > 300) $errors[] = 'Описание: до 300 символов.';
        return [$errors, $fields];
    }
}