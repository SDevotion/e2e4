<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Controller;

/**
 * Базовый контроллер админки: проверяет право доступа.
 * Рендер идёт через общий универсальный layout (main) — отдельного
 * админ-layout больше нет; режим админки layout определяет по адресу /admin….
 */
abstract class BaseController extends Controller
{
    public function __construct()
    {
        $this->requirePermission('admin.access');
    }
}