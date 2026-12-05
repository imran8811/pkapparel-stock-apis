<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Services\TokenService;

/** Buyer accounts in the admin: the list, one account with its addresses, block or unblock, notes for the team. */
final class CustomerController extends AdminController
{
    public function __construct(
        private readonly Customer $customers,
        private readonly CustomerAddress $addresses,
        private readonly TokenService $tokens,
    ) {
    }

    /** GET /v1/admin/customers?q=&page=: newest first. */
    public function index(Request $request): Response
    {
        $q = Validator::make($request->allQuery(), ['q' => 'nullable|string|max:80'])->validate()['q'] ?? null;
        [$page, $perPage] = $this->pagination($request, 50);
        $result = $this->customers->adminList($q, $page, $perPage);

        return Response::data($result['items'], self::paginationMeta($page, $perPage, $result['total']));
    }

    /** GET /v1/admin/customers/{id} */
    public function show(Request $request): Response
    {
        $customer = $this->findOrFail($request);

        return Response::data(Customer::presentForStaff($customer) + [
            'addresses' => $this->addresses->forCustomer((int) $customer['id']),
        ]);
    }

    /** PUT /v1/admin/customers/{id} {status?: active|blocked, staff_notes?}: a blocked account is logged out at once. */
    public function update(Request $request): Response
    {
        $customer = $this->findOrFail($request);
        $data = Validator::make($request->all(), [
            'status' => 'nullable|in:' . implode(',', Customer::STATUSES),
            'staff_notes' => 'nullable|string|max:5000',
        ])->validate();
        $fields = array_intersect_key($data, array_flip(['status']));
        if (array_key_exists('staff_notes', $request->all())) {
            $notes = trim((string) ($data['staff_notes'] ?? ''));
            $fields['staff_notes'] = $notes === '' ? null : $notes;
        }
        $this->customers->updateByStaff((int) $customer['id'], $fields);
        if (($fields['status'] ?? null) === 'blocked') {
            $this->tokens->revokeAll('customer', (int) $customer['id']);
        }

        return Response::data(Customer::presentForStaff((array) $this->customers->find((int) $customer['id'])));
    }

    /** @return array<string, mixed> */
    private function findOrFail(Request $request): array
    {
        return $this->customers->find($this->id($request)) ?? throw HttpException::notFound('This account does not exist.');
    }
}
