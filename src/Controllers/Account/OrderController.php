<?php

declare(strict_types=1);

namespace App\Controllers\Account;

use App\Core\HttpException;
use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Services\OrderPdfs;
use App\Services\OrderService;

/** The buyer's own orders: list, detail, receipts, cancel, report a payment. */
final class OrderController
{
    public function __construct(
        private readonly Order $orders,
        private readonly OrderService $service,
        private readonly OrderPdfs $pdfs,
        private readonly OrderPayment $payments,
        private readonly RateLimiter $limiter,
    ) {
    }

    /** GET /v1/account/orders?page= */
    public function index(Request $request): Response
    {
        $page = (int) (Validator::make($request->allQuery(), ['page' => 'nullable|int|min:1|max:1000'])->validate()['page'] ?? 1);
        $perPage = 20;
        $result = $this->orders->forCustomer((int) AuthController::customer($request)['id'], $page, $perPage);

        return Response::data(
            array_map(static fn (array $order): array => OrderService::summary($order, false), $result['items']),
            ['pagination' => ['page' => $page, 'per_page' => $perPage, 'total' => $result['total'], 'pages' => (int) ceil($result['total'] / $perPage)]],
        );
    }

    /** GET /v1/account/orders/{orderNo} */
    public function show(Request $request): Response
    {
        return Response::data($this->service->present($this->order($request), false));
    }

    /** GET /v1/account/orders/{orderNo}/receipts/{receiptNo}: a payment's receipt as a PDF. */
    public function receipt(Request $request): Response
    {
        $order = $this->order($request);
        $payment = $this->payments->findByReceipt($order['id'], (string) $request->param('receiptNo'));
        if ($payment === null) {
            throw HttpException::notFound('This receipt does not exist.');
        }
        $pdf = $this->pdfs->receipt($this->service->present($order, false), OrderService::presentPayment($payment, true));

        return Response::file($pdf, 'application/pdf', OrderPdfs::receiptFilename((string) $payment['receipt_no']));
    }

    /** POST /v1/account/orders/{orderNo}/cancel {reason} */
    public function cancel(Request $request): Response
    {
        $data = Validator::make($request->all(), ['reason' => 'nullable|string|max:500'])->validate();
        $order = $this->order($request);
        $this->service->cancelByCustomer($order, (int) AuthController::customer($request)['id'], $data['reason'] ?? null);

        return Response::data($this->service->present((array) $this->orders->find($order['id']), false));
    }

    /** POST /v1/account/orders/{orderNo}/payments (multipart, with an optional "slip" file) */
    public function submitPayment(Request $request): Response
    {
        $data = Validator::make($request->all(), [
            'transaction_id' => ['required', 'string', 'min:3', 'max:64', 'regex:/^[A-Za-z0-9][A-Za-z0-9 \/._#-]*$/'],
            'amount_cents' => 'required|int|min:1|max:1000000000',
            'transferred_on' => 'required|date',
            'payer_name' => 'required|string|min:2|max:120',
            'payer_bank' => 'required|string|min:2|max:120',
            'notes' => 'nullable|string|max:1000',
        ])->validate();
        $order = $this->order($request);
        $customerId = (int) AuthController::customer($request)['id'];
        // At most 10 payment reports an hour per account (each may carry a slip of up to 4 MB).
        $bucket = 'payment-report:' . $customerId;
        if ($this->limiter->hit($bucket, 10, 3600)) {
            throw HttpException::tooManyRequests($this->limiter->retryAfter($bucket, 3600));
        }
        $slip = $request->files()['slip'] ?? null;

        $payment = $this->service->submitPayment($order, $customerId, $data, is_array($slip) ? $slip : null);

        return Response::data(['payment' => $payment, 'order' => $this->service->present((array) $this->orders->find($order['id']), false)], [], 201);
    }

    /** @return array<string, mixed> The order, when it belongs to the logged-in buyer. */
    private function order(Request $request): array
    {
        $order = $this->orders->findForCustomer((int) AuthController::customer($request)['id'], (string) $request->param('orderNo'));
        if ($order === null) {
            throw HttpException::notFound('This order does not exist.');
        }

        return $order;
    }
}
