<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Models\Settings;
use App\Services\StockSettings;

/**
 * The company's details, how buyers contact us, the stock rules (smallest order, days to send, days to pay, where to
 * collect) and the accounts buyers pay into. Each group is saved on its own: PUT /v1/admin/settings/{group}. The
 * company and contact are public (GET /v1/site); the stock rules and payment accounts are private.
 */
final class SettingsController extends AdminController
{
    /** @var array<string, bool> Each group, and whether visitors may see it. */
    private const GROUPS = ['company' => true, 'contact' => true, 'stock' => false, 'stock_payment' => false];

    public function __construct(private readonly Settings $settings, private readonly StockSettings $stock)
    {
    }

    /** GET /v1/admin/settings */
    public function index(Request $request): Response
    {
        $payment = $this->settings->get('stock_payment', []);
        $payment = is_array($payment) ? $payment : [];

        return Response::data([
            'company' => $this->settings->get('company', []),
            'contact' => $this->settings->get('contact', []),
            'stock' => $this->stock->values(),
            'stock_payment' => array_combine(
                StockSettings::PAYMENT_FIELDS,
                array_map(static fn (string $field): mixed => $payment[$field] ?? null, StockSettings::PAYMENT_FIELDS),
            ),
        ]);
    }

    /** PUT /v1/admin/settings/{group} */
    public function update(Request $request): Response
    {
        $group = (string) $request->param('group');
        $value = match ($group) {
            'company' => $this->company($request->all()),
            'contact' => $this->contact($request->all()),
            'stock' => $this->stockRules($request->all()),
            'stock_payment' => $this->stockPayment($request->all()),
            default => throw HttpException::notFound('Unknown settings group.'),
        };

        $this->settings->set($group, $value, self::GROUPS[$group]);

        return Response::data($value);
    }

    /**
     * @param array<string, mixed> $input
     * @return array{name: string, legal_name: ?string, address: ?string, city: string, postal_code: ?string}
     */
    private function company(array $input): array
    {
        $data = Validator::make($input, [
            'name' => 'required|string|max:120',
            'legal_name' => 'nullable|string|max:160',
            'address' => 'nullable|string|max:200',
            'city' => 'required|string|max:80',
            'postal_code' => ['nullable', 'string', 'max:12', 'regex:/^[A-Za-z0-9][A-Za-z0-9 -]*$/'],
        ])->validate();

        return [
            'name' => $data['name'],
            'legal_name' => self::orNull($data['legal_name'] ?? null),
            'address' => self::orNull($data['address'] ?? null),
            'city' => $data['city'],
            'postal_code' => self::orNull($data['postal_code'] ?? null),
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{phone: string, whatsapp: ?string, email: string}
     */
    private function contact(array $input): array
    {
        if (is_string($input['whatsapp'] ?? null)) {
            // "+92 300-0911000" → "923000911000" (letters are kept, so they fail the format check)
            $input['whatsapp'] = preg_replace('/[\s()+\-.]+/', '', $input['whatsapp']);
        }
        $validator = Validator::make($input, [
            'phone' => 'required|phone',
            'whatsapp' => ['nullable', 'regex:/^[1-9][0-9]{7,14}$/'],
            'email' => 'required|email',
        ]);
        if (!$validator->passes()) {
            $errors = $validator->errors();
            if (isset($errors['whatsapp'])) {
                $errors['whatsapp'] = 'Use the full number with the country code, in digits, e.g. 923001234567.';
            }
            throw new ValidationException($errors);
        }
        $data = $validator->validate();

        return ['phone' => $data['phone'], 'whatsapp' => self::orNull($data['whatsapp'] ?? null), 'email' => mb_strtolower($data['email'])];
    }

    /**
     * The smallest order in sets, the days to send a paid order, the days before an unpaid order is cancelled, and
     * where and when buyers collect their orders.
     *
     * @param array<string, mixed> $input
     * @return array{min_sets_per_order: int, dispatch_days: int, payment_days: int, pickup_address: ?string, pickup_hours: ?string}
     */
    private function stockRules(array $input): array
    {
        $data = Validator::make($input, [
            'min_sets_per_order' => 'required|int|min:1|max:1000',
            'dispatch_days' => 'required|int|min:1|max:60',
            'payment_days' => 'required|int|min:1|max:60',
            'pickup_address' => 'nullable|string|max:300',
            'pickup_hours' => 'nullable|string|max:160',
        ])->validate();

        return [
            'min_sets_per_order' => $data['min_sets_per_order'],
            'dispatch_days' => $data['dispatch_days'],
            'payment_days' => $data['payment_days'],
            'pickup_address' => self::orNull($data['pickup_address'] ?? null),
            'pickup_hours' => self::orNull($data['pickup_hours'] ?? null),
        ];
    }

    /**
     * The accounts buyers pay into: a bank account, JazzCash and Easypaisa (any may be left empty).
     *
     * @param array<string, mixed> $input
     * @return array<string, ?string>
     */
    private function stockPayment(array $input): array
    {
        $data = Validator::make($input, [
            'bank_name' => 'nullable|string|max:160',
            'account_title' => 'nullable|string|max:160',
            'account_number' => 'nullable|string|max:60',
            'iban' => ['nullable', 'string', 'max:42', 'regex:/^[A-Za-z]{2}[0-9]{2}[A-Za-z0-9 ]{8,36}$/'],
            'jazzcash_name' => 'nullable|string|max:120',
            'jazzcash_number' => ['nullable', 'string', 'regex:/^[0-9+][0-9 -]{9,17}$/'],
            'easypaisa_name' => 'nullable|string|max:120',
            'easypaisa_number' => ['nullable', 'string', 'regex:/^[0-9+][0-9 -]{9,17}$/'],
            'notes' => 'nullable|string|max:500',
        ])->validate();

        $payment = [];
        foreach (StockSettings::PAYMENT_FIELDS as $key) {
            $payment[$key] = self::orNull($data[$key] ?? null);
        }
        if ($payment['iban'] !== null) {
            $payment['iban'] = strtoupper(trim((string) preg_replace('/\s+/', ' ', $payment['iban'])));
        }
        if (($payment['account_number'] !== null || $payment['iban'] !== null) && $payment['account_title'] === null) {
            throw new ValidationException(['account_title' => 'Enter the account title as well.']);
        }
        if ($payment['jazzcash_number'] !== null && $payment['jazzcash_name'] === null) {
            throw new ValidationException(['jazzcash_name' => 'Enter the name on the JazzCash account as well.']);
        }
        if ($payment['easypaisa_number'] !== null && $payment['easypaisa_name'] === null) {
            throw new ValidationException(['easypaisa_name' => 'Enter the name on the Easypaisa account as well.']);
        }

        return $payment;
    }

    private static function orNull(mixed $value): mixed
    {
        return $value === null || $value === '' ? null : $value;
    }
}
