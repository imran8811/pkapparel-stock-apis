<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Response;
use App\Models\ProductTypes;
use App\Models\StockCategory;

/**
 * /v1/admin/stock/categories: Jeans, Cotton pants… Each has the specs of a wholesale product type sold in waist sizes
 * (product_type). Changing it keeps what listings saved; fields the new type lacks are no longer shown.
 */
final class StockCategoryController extends StockSectionController
{
    public function __construct(StockCategory $categories)
    {
        parent::__construct($categories);
    }

    /**
     * GET /v1/admin/stock/product-types: the product types a category can take its specs from (those sold in waist
     * sizes, as every stock set is), each with its specs in display order. Listings also have the stock's own
     * (StockStyle::OWN_SPECS: the label).
     */
    public function productTypes(): Response
    {
        return Response::data(array_map(static fn (string $slug): array => [
            'slug' => $slug,
            'label' => ProductTypes::label($slug),
            'specs' => ProductTypes::specs($slug),
        ], StockCategory::productTypes()));
    }

    protected function label(): string
    {
        return 'category';
    }

    protected function rules(): array
    {
        return ['product_type' => 'required|in:' . implode(',', StockCategory::productTypes())];
    }
}
