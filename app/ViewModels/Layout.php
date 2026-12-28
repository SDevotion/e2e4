<?php
declare(strict_types=1);

namespace App\ViewModels;

use App\Core\Auth;
use App\Core\Request;
use App\Models\Authors;
use App\Models\Category;
use App\Models\Reads;
use App\Models\Section;
use App\Models\Stats;
use App\Models\Topic;

/**
 * Данные каркаса публичных страниц: шапка (пользователь, непрочитанные,
 * хлебные крошки) и правая колонка (категории с разделами, топ авторов).
 *
 * Подмешивается в layout через View::render — контроллеры об этом не знают.
 * Каркас не имеет права ронять страницу: при любом сбое хранилища отдаём
 * пустые блоки и пишем в error_log (важно для pages ошибок и установки).
 *
 * v6.5 (perf): layoutUnread — 0/1, а не точное число: шапка рисует только
 * красную точку ($unread > 0). Reads::hasUnread() (EXISTS … LIMIT 1, ранний
 * выход) вместо полного COUNT по всем темам на каждый запрос вошедшего.
 */
final class Layout
{
    public static function data(): array
    {
        try {
            $user = Auth::user();
            [$sectionId, $categoryId] = self::place();

            return [
                'layoutUser'        => $user,
                'layoutUnread'      => $user !== null && Reads::hasUnread((int)$user['id']) ? 1 : 0,
                'layoutNav'         => self::nav(),
                'layoutAuthors'     => Authors::top(5),
                'layoutSection'     => $sectionId,
                'layoutCategory'    => $categoryId,
                'layoutBreadcrumbs' => Breadcrumbs::build(),
            ];
        } catch (\Throwable $e) {
            error_log('[Layout] каркас не собран: ' . $e->getMessage());
            return [
                'layoutUser'        => null,
                'layoutUnread'      => 0,
                'layoutNav'         => [],
                'layoutAuthors'     => [],
                'layoutSection'     => 0,
                'layoutCategory'    => 0,
                'layoutBreadcrumbs' => [],
            ];
        }
    }

    /** Категории + вложенные разделы со счётчиками тем. */
    private static function nav(): array
    {
        $stats   = Stats::sectionStats();
        $grouped = Section::grouped();
        $nav     = [];

        foreach (Category::all() as $category) {
            $id       = (int)$category['id'];
            $sections = [];
            $topics   = 0;

            foreach ($grouped[$id] ?? [] as $section) {
                $sid   = (int)$section['id'];
                $count = (int)($stats[$sid]['topics'] ?? 0);
                $topics += $count;
                $sections[] = ['id' => $sid, 'title' => (string)$section['title'], 'topics' => $count];
            }

            $nav[] = [
                'id'       => $id,
                'title'    => (string)$category['title'],
                'sections' => $sections,
                'topics'   => $topics,
            ];
        }

        return $nav;
    }

    /** @return array{0:int,1:int} текущий раздел и его категория (0 вне раздела/темы) */
    private static function place(): array
    {
        $path = Request::path();

        if (preg_match('#^/section/(\d+)$#', $path, $m) === 1) {
            $section = Section::find((int)$m[1]);
            return $section ? [(int)$section['id'], (int)$section['category_id']] : [0, 0];
        }

        if (preg_match('#^/topic/(\d+)$#', $path, $m) === 1) {
            $topic = Topic::find((int)$m[1]);
            if (!$topic) return [0, 0];
            $section = Section::find((int)$topic['section_id']);
            return $section ? [(int)$section['id'], (int)$section['category_id']] : [0, 0];
        }

        return [0, 0];
    }
}