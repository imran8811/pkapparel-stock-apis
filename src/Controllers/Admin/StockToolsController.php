<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Format;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Services\StockCounts;
use App\Services\StockListingImport;

/**
 * Stock in bulk: the stock list as CSV, stock counts imported from a CSV file (a preview first, then applied), new
 * listings imported from a CSV file (the same way), and the stock report. Copying the wholesale shop's styles was
 * dropped when stock became a project of its own (owner decision 2026-12-05).
 */
final class StockToolsController extends AdminController
{
    public function __construct(
        private readonly StockCounts $counts,
        private readonly StockListingImport $listingImport,
    ) {
    }

    /** GET /v1/admin/stock/export: every stock color with its sets in stock, as CSV. */
    public function export(Request $request): Response
    {

        return Response::file($this->counts->export(), 'text/csv; charset=utf-8', 'stock-' . Format::local()->format('Y-m-d') . '.csv');
    }

    /** POST /v1/admin/stock/import {csv, apply}: what the file would change; with apply true, the change itself. */
    public function import(Request $request): Response
    {
        $data = Validator::make($request->all(), [
            'csv' => 'required|string|max:' . StockCounts::MAX_BYTES,
            'apply' => 'nullable|bool',
        ])->validate();

        return Response::data($this->counts->import($data['csv'], (bool) ($data['apply'] ?? false), $this->staff($request)['id']));
    }

    /** GET /v1/admin/stock/import-listings/template: the columns of a new-listings file, as an empty CSV. */
    public function listingsTemplate(Request $request): Response
    {

        return Response::file($this->listingImport->template(), 'text/csv; charset=utf-8', 'stock-listings-template.csv');
    }

    /** POST /v1/admin/stock/import-listings {csv, apply}: the listings a file would create; with apply true, creates them. */
    public function importListings(Request $request): Response
    {
        $data = Validator::make($request->all(), [
            'csv' => 'required|string|max:' . StockListingImport::MAX_BYTES,
            'apply' => 'nullable|bool',
        ])->validate();

        return Response::data($this->listingImport->import($data['csv'], (bool) ($data['apply'] ?? false), $this->staff($request)['id']));
    }

    /** GET /v1/admin/stock/report?days=30 */
    public function report(Request $request): Response
    {
        $days = Validator::make($request->allQuery(), ['days' => 'nullable|int|min:1|max:366'])->validate()['days'] ?? 30;

        return Response::data($this->counts->report($days));
    }
}
