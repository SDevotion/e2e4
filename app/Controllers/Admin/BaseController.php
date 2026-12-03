<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Controller;
use App\Core\View;

abstract class BaseController extends Controller
{
    public function __construct()
    {
        $this->requirePermission('admin.access');
    }

    protected function view(string $template, array $data = [], int $status = 200): void
    {
        http_response_code($status);
        echo View::render($template, $data, 'admin');
    }
}
