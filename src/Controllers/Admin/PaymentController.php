<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Services\OrderPdfs;
use App\Services\OrderService;
use App\Services\PaymentReview;

/** The payments buyers reported, for staff to confirm or reject; payments staff record themselves; receipts. */
final class PaymentController extends AdminController
{
    public function __construct(
        private readonly OrderPayment $payments,
        private readonly Order $orders,
        private readonly PaymentReview $review,
        private readonly OrderService $service,
        private readonly OrderPdfs $pdfs,
    ) {
    }

    /** GET /v1/admin/payments?status=submitted|confirmed|rejected&page= */
    public function index(Request $request): Response
    {
        $status = (string) (Validator::make($request->allQuery(), ['status' => 'nullable|in:submitted,confirmed,rejected'])->validate()['status'] ?? 'submitted');
        [$page, $perPage] = $this->pagination($request, 25);

        $result = $this->payments->queue($status, $page, $perPage);
        $items = [];
        foreach ($result['items'] as $payment) {
            $order = $this->orders->find($payment['order_id']);
            if ($order === null) {
                continue;
            }
            $items[] = OrderService::presentPayment($payment, true) + [
                'order' => [
                    'id' => $order['id'],
                    'order_no' => $order['order_no'],
                    'status' => $order['status'],
                    'company_name' => $order['customer']['company_name'] ?? '',
                    'city' => $order['customer']['city'] ?? '',
                ] + OrderService::amounts($order),
            ];
        }

        return Response::data($items, self::paginationMeta($page, $perPage, $result['total']) + [
            'counts' => [
                'submitted' => $this->payments->countByStatus('submitted'),
                'confirmed' => $this->payments->countByStatus('confirmed'),
                'rejected' => $this->payments->countByStatus('rejected'),
            ],
        ]);
    }

    /**
     * POST /v1/admin/payments/{id}/confirm {received_cents, received_on, confirm_anyway}: confirm_anyway confirms the order
     * (and takes its sets out of stock) although less than the total has arrived.
     */
    public function confirm(Request $request): Response
    {
        $data = Validator::make($request->all(), [
            'received_cents' => 'required|int|min:1|max:1000000000',
            'received_on' => 'required|date',
            'confirm_anyway' => 'nullable|bool',
        ])->validate();

        return Response::data($this->review->confirm($this->id($request), $this->staff($request), $data['received_cents'], $data['received_on'], (bool) ($data['confirm_anyway'] ?? false)));
    }

    /** POST /v1/admin/payments/{id}/reject {reason} */
    public function reject(Request $request): Response
    {
        $data = Validator::make($request->all(), ['reason' => 'required|string|min:5|max:500'])->validate();

        return Response::data($this->review->reject($this->id($request), $this->staff($request), $data['reason']));
    }

    /** POST /v1/admin/orders/{id}/payments: a payment the buyer did not report, confirmed at once. */
    public function record(Request $request): Response
    {
        $order = $this->orders->find($this->id($request));
        if ($order === null) {
            throw HttpException::notFound('This order does not exist.');
        }
        $data = Validator::make($request->all(), [
            'transaction_id' => ['required', 'string', 'min:3', 'max:64', 'regex:/^[A-Za-z0-9][A-Za-z0-9 \/._#-]*$/'],
            'amount_cents' => 'required|int|min:1|max:1000000000',
            'transferred_on' => 'required|date',
            'received_on' => 'nullable|date',
            'payer_name' => 'required|string|min:2|max:120',
            'payer_bank' => 'required|string|min:2|max:120',
            'notes' => 'nullable|string|max:1000',
            'confirm_anyway' => 'nullable|bool',
        ])->validate();

        return Response::data($this->review->record($order, $this->staff($request), $data), [], 201);
    }

    /** GET /v1/admin/payments/{id}/receipt: the receipt PDF of a confirmed payment. */
    public function receipt(Request $request): Response
    {
        $payment = $this->payments->find($this->id($request));
        $order = $payment === null ? null : $this->orders->find($payment['order_id']);
        if ($payment === null || $order === null || $payment['receipt_no'] === null) {
            throw HttpException::notFound('This receipt does not exist.');
        }
        $pdf = $this->pdfs->receipt($this->service->present($order, false), OrderService::presentPayment($payment, true));

        return Response::file($pdf, 'application/pdf', OrderPdfs::receiptFilename($payment['receipt_no']));
    }
}
