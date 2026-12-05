<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Services\OrderService;
use App\Services\OrderWorkflow;
use App\Services\PrivateFiles;

/**
 * Orders in the admin: the list, the order page, payment slips, and the staff workflow (cancel, sent by cargo,
 * delivered, collected, notes). Payments are confirmed in PaymentController.
 */
final class OrderController extends AdminController
{
    public function __construct(
        private readonly Order $orders,
        private readonly OrderPayment $payments,
        private readonly Customer $customers,
        private readonly OrderService $service,
        private readonly OrderWorkflow $workflow,
        private readonly PrivateFiles $files,
    ) {
    }

    /** GET /v1/admin/orders?status=&q=&customer_id=&page= (status "open": every open order) */
    public function index(Request $request): Response
    {
        $query = Validator::make($request->allQuery(), [
            'status' => 'nullable|in:open,' . implode(',', array_keys(Order::STATUSES)),
            'q' => 'nullable|string|max:100',
            'customer_id' => 'nullable|int|min:1',
        ])->validate();
        [$page, $perPage] = $this->pagination($request, 25);
        $result = $this->orders->adminList($query['status'] ?? null, $query['q'] ?? null, $query['customer_id'] ?? null, $page, $perPage);

        return Response::data(
            array_map(static fn (array $order): array => OrderService::summary($order, true), $result['items']),
            self::paginationMeta($page, $perPage, $result['total']) + [
                'counts' => $this->orders->countByStatus(),
                'payments_to_check' => $this->payments->countByStatus('submitted'),
            ],
        );
    }

    /** GET /v1/admin/orders/{id} */
    public function show(Request $request): Response
    {
        return Response::data($this->details($this->order($request)));
    }

    /** GET /v1/admin/payments/{id}/slip: the slip a buyer attached to a payment. */
    public function slip(Request $request): Response
    {
        $payment = $this->payments->find($this->id($request));
        $content = $payment === null || $payment['slip_path'] === null ? null : $this->files->read((string) $payment['slip_path']);
        if ($payment === null || $content === null) {
            throw HttpException::notFound('This slip does not exist.');
        }
        $extension = pathinfo((string) $payment['slip_path'], PATHINFO_EXTENSION);
        $order = $this->orders->find($payment['order_id']);

        return Response::file($content, (string) $payment['slip_type'], sprintf('slip-%s-%d.%s', $order['order_no'] ?? 'order', $payment['id'], $extension));
    }

    /** POST /v1/admin/orders/{id}/cancel {reason, notify}: a paid order's sets go back into stock. */
    public function cancel(Request $request): Response
    {
        $data = Validator::make($request->all(), [
            'reason' => 'required|string|min:3|max:500',
            'notify' => 'nullable|bool',
        ])->validate();
        $order = $this->order($request);
        $this->workflow->cancel($order, $this->staff($request), $data['reason'], (bool) ($data['notify'] ?? true));

        return $this->fresh($order);
    }

    /** POST /v1/admin/orders/{id}/ship {cargo_company, bilty_no, shipped_on, note}: sent by cargo. */
    public function ship(Request $request): Response
    {
        $data = Validator::make($request->all(), [
            'cargo_company' => 'required|string|min:2|max:120',
            'bilty_no' => 'nullable|string|max:120',
            'shipped_on' => 'required|date',
            'note' => 'nullable|string|max:500',
        ])->validate();
        $order = $this->order($request);
        $this->workflow->ship($order, $this->staff($request), $data);

        return $this->fresh($order);
    }

    /** POST /v1/admin/orders/{id}/deliver */
    public function deliver(Request $request): Response
    {
        $order = $this->order($request);
        $this->workflow->deliver($order, $this->staff($request));

        return $this->fresh($order);
    }

    /** POST /v1/admin/orders/{id}/collected: the buyer collected a paid order. */
    public function collected(Request $request): Response
    {
        $order = $this->order($request);
        $this->workflow->collected($order, $this->staff($request));

        return $this->fresh($order);
    }

    /** POST /v1/admin/orders/{id}/notes {note}: for the team only. */
    public function note(Request $request): Response
    {
        $data = Validator::make($request->all(), ['note' => 'required|string|min:2|max:2000'])->validate();
        $order = $this->order($request);
        $this->workflow->addNote($order, $this->staff($request), $data['note']);

        return $this->fresh($order);
    }

    /**
     * @param array<string, mixed> $order
     * @return array<string, mixed>
     */
    private function details(array $order): array
    {
        $customer = $this->customers->find($order['customer_id']);

        return $this->service->present($order, true) + [
            'account' => $customer === null ? null : [
                'id' => (int) $customer['id'],
                'email' => (string) $customer['email'],
                'status' => (string) $customer['status'],
                'email_verified' => $customer['email_verified_at'] !== null,
            ],
        ];
    }

    /** @param array<string, mixed> $order */
    private function fresh(array $order): Response
    {
        return Response::data($this->details((array) $this->orders->find($order['id'])));
    }

    /** @return array<string, mixed> */
    private function order(Request $request): array
    {
        $order = $this->orders->find($this->id($request));
        if ($order === null) {
            throw HttpException::notFound('This order does not exist.');
        }

        return $order;
    }
}
