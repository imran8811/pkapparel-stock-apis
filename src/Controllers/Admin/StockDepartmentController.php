<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Models\StockDepartment;

/** /v1/admin/stock/departments: Men, Women, Boys… (a department's listings are at /{slug} on the website). */
final class StockDepartmentController extends StockSectionController
{
    public function __construct(StockDepartment $departments)
    {
        parent::__construct($departments);
    }

    protected function label(): string
    {
        return 'department';
    }

    protected function slugProblem(string $slug): ?string
    {
        return in_array($slug, StockDepartment::RESERVED, true) ? "/{$slug} is one of the website's own pages: choose another web address." : null;
    }

    protected function deleteProblem(array $section): ?string
    {
        return $section['slug'] === StockDepartment::HOME ? "{$section['name']} is listed on the home page, so it stays." : null;
    }
}
