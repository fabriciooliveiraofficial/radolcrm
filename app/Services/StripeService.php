<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use JsonException;
use RuntimeException;

final class StripeService
{
    private const API_BASE = 'https://api.stripe.com/v1';
    private const API_VERSION = '2024-06-20';

    private const DEFAULTS = [
        'stripe_enabled' => '0',
        'stripe_mode' => 'test',
        'stripe_publishable_key' => '',
        'stripe_secret_key' => '',
        'stripe_webhook_secret' => '',
        'stripe_fee_passthrough_enabled' => '0',
        'stripe_fee_brl_pct' => '3.99',
        'stripe_fee_brl_fixed' => '0.39',
        'stripe_fee_usd_pct' => '4.90',
        'stripe_fee_usd_fixed' => '0.30',
    ];

    public function __construct(private readonly Database $db)
    {
    }

    public function getSettings(bool $maskSecrets = true): array
    {
        $rows = $this->db->fetchAll(
            "SELECT setting_key, setting_value FROM settings WHERE setting_key LIKE 'stripe_%'"
        );
        $settings = self::DEFAULTS;
        foreach ($rows as $row) {
            $key = (string) ($row['setting_key'] ?? '');
            if (array_key_exists($key, $settings)) {
                $settings[$key] = (string) ($row['setting_value'] ?? '');
            }
        }

        if ($maskSecrets) {
            foreach (['stripe_secret_key', 'stripe_webhook_secret'] as $secretKey) {
                $raw = $settings[$secretKey];
                if ($raw !== '') {
                    $tail = strlen($raw) > 4 ? substr($raw, -4) : $raw;
                    $settings[$secretKey] = '••••••••' . $tail;
                }
            }
        }

        return $settings;
    }

    public function saveSettings(array $input): void
    {
        $current = $this->getSettings(false);
        $updated = $current;

        foreach (['stripe_enabled', 'stripe_fee_passthrough_enabled'] as $boolKey) {
            $updated[$boolKey] = isset($input[$boolKey]) && (string) $input[$boolKey] === '1' ? '1' : '0';
        }

        $mode = strtolower(trim((string) ($input['stripe_mode'] ?? $current['stripe_mode'])));
        $updated['stripe_mode'] = $mode === 'live' ? 'live' : 'test';

        if (array_key_exists('stripe_publishable_key', $input)) {
            $updated['stripe_publishable_key'] = trim((string) $input['stripe_publishable_key']);
        }

        foreach (['stripe_secret_key', 'stripe_webhook_secret'] as $secretKey) {
            $value = trim((string) ($input[$secretKey] ?? ''));
            if ($value !== '' && !str_contains($value, '••••')) {
                $updated[$secretKey] = $value;
            }
        }

        foreach (['stripe_fee_brl_pct', 'stripe_fee_usd_pct'] as $pctKey) {
            if (array_key_exists($pctKey, $input)) {
                $pct = (float) str_replace(',', '.', (string) $input[$pctKey]);
                $pct = max(0.0, min(99.99, $pct));
                $updated[$pctKey] = number_format($pct, 2, '.', '');
            }
        }

        foreach (['stripe_fee_brl_fixed', 'stripe_fee_usd_fixed'] as $fixedKey) {
            if (array_key_exists($fixedKey, $input)) {
                $fixed = max(0.0, (float) str_replace(',', '.', (string) $input[$fixedKey]));
                $updated[$fixedKey] = number_format($fixed, 2, '.', '');
            }
        }

        foreach ($updated as $key => $value) {
            $this->db->query(
                'INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)',
                [$key, $value]
            );
        }
    }

    public function testConnection(): array
    {
        $account = $this->request('GET', '/account');

        return [
            'id' => (string) ($account['id'] ?? ''),
            'country' => (string) ($account['country'] ?? ''),
            'default_currency' => strtoupper((string) ($account['default_currency'] ?? '')),
            'charges_enabled' => (bool) ($account['charges_enabled'] ?? false),
            'payouts_enabled' => (bool) ($account['payouts_enabled'] ?? false),
        ];
    }

    public function calculateFeePassthrough(float $netAmount, string $currency, ?bool $override = null): array
    {
        $settings = $this->getSettings(false);
        $enabled = $override ?? ($settings['stripe_fee_passthrough_enabled'] === '1');

        $curr = strtoupper(trim($currency)) === 'USD' ? 'USD' : 'BRL';
        $pct = $curr === 'USD'
            ? (float) $settings['stripe_fee_usd_pct']
            : (float) $settings['stripe_fee_brl_pct'];
        $fixed = $curr === 'USD'
            ? (float) $settings['stripe_fee_usd_fixed']
            : (float) $settings['stripe_fee_brl_fixed'];

        $pct = max(0.0, min(99.99, $pct));
        $fixed = max(0.0, $fixed);
        $netAmount = max(0.0, $netAmount);

        $netCents = (int) round($netAmount * 100);
        if ($enabled && $netCents > 0) {
            $pctDecimal = $pct / 100.0;
            $grossCents = (int) round((($netAmount + $fixed) / (1.0 - $pctDecimal)) * 100);
            $feeCents = max(0, $grossCents - $netCents);
        } else {
            $grossCents = $netCents;
            $feeCents = 0;
        }

        return [
            'enabled' => $enabled,
            'net_amount' => round($netCents / 100, 2),
            'fee_amount' => round($feeCents / 100, 2),
            'gross_amount' => round($grossCents / 100, 2),
            'net_cents' => $netCents,
            'fee_cents' => $feeCents,
            'gross_cents' => $grossCents,
            'pct' => $pct,
            'fixed' => $fixed,
        ];
    }

    public function ensureCustomer(int $clientId): string
    {
        $client = $this->db->fetch(
            'SELECT id, name, email, phone, country, stripe_customer_id
             FROM clients
             WHERE id = ? AND deleted_at IS NULL',
            [$clientId]
        );
        if (!$client) {
            throw new RuntimeException('Cliente não encontrado para sincronizar com a Stripe.');
        }

        $existing = trim((string) ($client['stripe_customer_id'] ?? ''));
        if ($existing !== '') {
            return $existing;
        }

        $params = [
            'name' => (string) $client['name'],
            'preferred_locales[0]' => strtoupper((string) ($client['country'] ?? 'BR')) === 'US' ? 'en' : 'pt-BR',
            'metadata[crm_client_id]' => (string) $clientId,
        ];
        $email = trim((string) ($client['email'] ?? ''));
        if ($email !== '') {
            $params['email'] = $email;
        }
        $phone = trim((string) ($client['phone'] ?? ''));
        if ($phone !== '') {
            $params['phone'] = $phone;
        }

        $customer = $this->request('POST', '/customers', $params);
        $customerId = (string) ($customer['id'] ?? '');
        if ($customerId === '') {
            throw new RuntimeException('A Stripe não retornou o ID do cliente.');
        }

        $this->db->query(
            'UPDATE clients SET stripe_customer_id = ? WHERE id = ?',
            [$customerId, $clientId]
        );

        return $customerId;
    }

    public function ensurePortalToken(int $subscriptionId): string
    {
        $sub = $this->db->fetch(
            'SELECT id, portal_token FROM subscriptions WHERE id = ?',
            [$subscriptionId]
        );
        if (!$sub) {
            throw new RuntimeException('Assinatura não encontrada.');
        }

        $token = trim((string) ($sub['portal_token'] ?? ''));
        if ($token !== '') {
            return $token;
        }

        $token = bin2hex(random_bytes(32));
        $this->db->query(
            'UPDATE subscriptions SET portal_token = ? WHERE id = ?',
            [$token, $subscriptionId]
        );

        return $token;
    }

    public function createSubscriptionCheckout(int $subscriptionId, string $appUrl, ?string $returnBaseUrl = null): array
    {
        $sub = $this->db->fetch(
            'SELECT s.*, p.name AS product_name, p.billing_cycle
             FROM subscriptions s
             INNER JOIN products p ON p.id = s.product_id
             WHERE s.id = ?',
            [$subscriptionId]
        );
        if (!$sub) {
            throw new RuntimeException('Assinatura não encontrada.');
        }
        if (($sub['status'] ?? '') === 'canceled') {
            throw new RuntimeException('Não é possível gerar checkout Stripe para uma assinatura cancelada.');
        }

        $customerId = $this->ensureCustomer((int) $sub['client_id']);

        $quantity = max(1, (int) ($sub['quantity'] ?? 1));
        $unitPrice = (float) ($sub['unit_price'] ?? 0);
        $discount = (float) ($sub['discount'] ?? 0);
        $netAmount = max(0.0, ($unitPrice * $quantity) - $discount);
        if ($netAmount <= 0) {
            throw new RuntimeException('O valor líquido da assinatura deve ser maior que zero para gerar o checkout.');
        }

        $override = $sub['stripe_fee_passthrough'] === null
            ? null
            : ((int) $sub['stripe_fee_passthrough'] === 1);
        $feeCalc = $this->calculateFeePassthrough($netAmount, (string) $sub['currency'], $override);

        $recurring = $this->mapBillingCycle((string) ($sub['billing_cycle'] ?? 'monthly'));
        $baseUrl = rtrim($appUrl, '/');
        $cleanReturnBase = $returnBaseUrl !== null ? trim($returnBaseUrl) : '';
        if ($cleanReturnBase !== '') {
            $sep = str_contains($cleanReturnBase, '?') ? '&' : '?';
            $successUrl = $cleanReturnBase . $sep . 'stripe=success&session_id={CHECKOUT_SESSION_ID}';
            $cancelUrl = $cleanReturnBase . $sep . 'stripe=cancel';
        } else {
            $successUrl = $baseUrl . '/index.php?page=subscriptions&stripe=success&session_id={CHECKOUT_SESSION_ID}';
            $cancelUrl = $baseUrl . '/index.php?page=subscriptions&stripe=cancel&sub_id=' . $subscriptionId;
        }

        $productLabel = (string) ($sub['product_name'] ?? 'Assinatura');
        if ($quantity > 1) {
            $productLabel .= ' (x' . $quantity . ')';
        }

        $params = [
            'mode' => 'subscription',
            'customer' => $customerId,
            'payment_method_types[0]' => 'card',
            'client_reference_id' => (string) $subscriptionId,
            'success_url' => $successUrl,
            'cancel_url' => $cancelUrl,
            'line_items[0][quantity]' => 1,
            'line_items[0][price_data][currency]' => strtolower((string) $sub['currency']),
            'line_items[0][price_data][unit_amount]' => $feeCalc['gross_cents'],
            'line_items[0][price_data][product_data][name]' => $productLabel,
            'line_items[0][price_data][recurring][interval]' => $recurring['interval'],
            'line_items[0][price_data][recurring][interval_count]' => $recurring['interval_count'],
            'metadata[crm_subscription_id]' => (string) $subscriptionId,
            'metadata[net_cents]' => (string) $feeCalc['net_cents'],
            'metadata[fee_cents]' => (string) $feeCalc['fee_cents'],
            'metadata[fee_passthrough]' => $feeCalc['enabled'] ? '1' : '0',
            'subscription_data[metadata][crm_subscription_id]' => (string) $subscriptionId,
        ];

        $startDate = trim((string) ($sub['start_date'] ?? ''));
        if ($startDate !== '') {
            $startTs = strtotime($startDate . ' 00:00:00');
            if ($startTs !== false && $startTs > time() + 60) {
                $params['subscription_data[trial_end]'] = $startTs;
            }
        }

        $session = $this->request('POST', '/checkout/sessions', $params);
        $sessionId = (string) ($session['id'] ?? '');
        $sessionUrl = (string) ($session['url'] ?? '');
        if ($sessionId === '' || $sessionUrl === '') {
            throw new RuntimeException('A Stripe não retornou a URL da sessão de checkout.');
        }

        $this->db->query(
            'UPDATE subscriptions
             SET stripe_checkout_session_id = ?,
                 payment_link = ?,
                 stripe_fee_amount = ?,
                 stripe_gross_amount = ?
             WHERE id = ?',
            [
                $sessionId,
                $sessionUrl,
                $feeCalc['fee_amount'],
                $feeCalc['gross_amount'],
                $subscriptionId,
            ]
        );

        return [
            'session_id' => $sessionId,
            'url' => $sessionUrl,
            'customer_id' => $customerId,
            'fee' => $feeCalc,
        ];
    }

    public function createOneOffCheckout(int $paymentId, string $appUrl, ?string $returnBaseUrl = null): array
    {
        $payment = $this->db->fetch(
            'SELECT p.id, p.client_id, p.description, p.base_amount, p.amount, p.currency,
                    p.stripe_fee_passthrough, p.portal_token, c.name AS client_name
             FROM payments p
             INNER JOIN clients c ON c.id = p.client_id
             WHERE p.id = ?',
            [$paymentId]
        );
        if (!$payment) {
            throw new RuntimeException('Cobrança não encontrada.');
        }

        $currency = strtoupper((string) ($payment['currency'] ?? 'BRL'));
        $netAmount = (float) ($payment['base_amount'] ?? $payment['amount']);
        if ($netAmount <= 0) {
            throw new RuntimeException('O valor da cobrança deve ser maior que zero para gerar o checkout.');
        }

        $passthroughOverride = $payment['stripe_fee_passthrough'] === null
            ? null
            : ((int) $payment['stripe_fee_passthrough'] === 1);
        $fee = $this->calculateFeePassthrough($netAmount, $currency, $passthroughOverride);

        $customerId = $this->ensureCustomer((int) $payment['client_id']);

        $baseUrl = rtrim($appUrl, '/');
        $cleanReturnBase = $returnBaseUrl !== null ? trim($returnBaseUrl) : '';
        if ($cleanReturnBase !== '') {
            $sep = str_contains($cleanReturnBase, '?') ? '&' : '?';
            $successUrl = $cleanReturnBase . $sep . 'stripe=success&session_id={CHECKOUT_SESSION_ID}';
            $cancelUrl = $cleanReturnBase . $sep . 'stripe=cancel';
        } else {
            $successUrl = $baseUrl . '/index.php?page=payments&stripe=success&session_id={CHECKOUT_SESSION_ID}';
            $cancelUrl = $baseUrl . '/index.php?page=payments&stripe=cancel&payment_id=' . $paymentId;
        }

        $desc = trim((string) ($payment['description'] ?? ''));
        $clientName = trim((string) ($payment['client_name'] ?? ''));
        $productName = $desc !== ''
            ? $desc
            : ('Cobrança #' . $paymentId . ($clientName !== '' ? ' - ' . $clientName : ''));

        $params = [
            'mode' => 'payment',
            'payment_method_types[0]' => 'card',
            'customer' => $customerId,
            'client_reference_id' => 'pay_' . $paymentId,
            'success_url' => $successUrl,
            'cancel_url' => $cancelUrl,
            'line_items[0][quantity]' => 1,
            'line_items[0][price_data][currency]' => strtolower($currency),
            'line_items[0][price_data][unit_amount]' => $fee['gross_cents'],
            'line_items[0][price_data][product_data][name]' => $productName,
            'metadata[crm_payment_id]' => (string) $paymentId,
            'metadata[net_cents]' => (string) $fee['net_cents'],
            'metadata[fee_cents]' => (string) $fee['fee_cents'],
            'metadata[fee_passthrough]' => $fee['enabled'] ? '1' : '0',
            'payment_intent_data[metadata][crm_payment_id]' => (string) $paymentId,
        ];

        $session = $this->request('POST', '/checkout/sessions', $params);
        $sessionId = (string) ($session['id'] ?? '');
        $checkoutUrl = (string) ($session['url'] ?? '');
        if ($sessionId === '' || $checkoutUrl === '') {
            throw new RuntimeException('A Stripe não retornou a URL da sessão de checkout.');
        }

        $this->db->query(
            'UPDATE payments
             SET stripe_checkout_session_id = ?,
                 payment_link = ?,
                 amount = ?
             WHERE id = ?',
            [
                $sessionId,
                $checkoutUrl,
                $fee['gross_amount'],
                $paymentId,
            ]
        );

        return [
            'id' => $sessionId,
            'url' => $checkoutUrl,
            'customer_id' => $customerId,
            'fee' => $fee,
        ];
    }

    public function createBillingPortalSession(int $clientId, string $returnUrl): array
    {
        $customerId = $this->ensureCustomer($clientId);
        $session = $this->request('POST', '/billing_portal/sessions', [
            'customer' => $customerId,
            'return_url' => $returnUrl,
        ]);

        return [
            'id' => (string) ($session['id'] ?? ''),
            'url' => (string) ($session['url'] ?? ''),
            'customer_id' => $customerId,
        ];
    }

    public function syncSubscription(int $subscriptionId): array
    {
        $sub = $this->db->fetch(
            'SELECT id, status, stripe_subscription_id, next_billing_date, canceled_at
             FROM subscriptions
             WHERE id = ?',
            [$subscriptionId]
        );
        if (!$sub) {
            throw new RuntimeException('Assinatura não encontrada.');
        }

        $stripeSubId = trim((string) ($sub['stripe_subscription_id'] ?? ''));
        if ($stripeSubId === '') {
            throw new RuntimeException('Esta assinatura ainda não está vinculada a uma assinatura na Stripe.');
        }

        $remote = $this->request('GET', '/subscriptions/' . rawurlencode($stripeSubId));
        $crmStatus = $this->mapStripeStatus((string) ($remote['status'] ?? ''));

        $nextBillingDate = $sub['next_billing_date'];
        if (!empty($remote['current_period_end'])) {
            $nextBillingDate = date('Y-m-d', (int) $remote['current_period_end']);
        }

        $canceledAt = $sub['canceled_at'];
        if ($crmStatus === 'canceled' && empty($canceledAt)) {
            $canceledAt = !empty($remote['canceled_at'])
                ? date('Y-m-d', (int) $remote['canceled_at'])
                : date('Y-m-d');
        }

        $this->db->query(
            'UPDATE subscriptions
             SET status = ?, next_billing_date = ?, canceled_at = ?
             WHERE id = ?',
            [$crmStatus, $nextBillingDate, $canceledAt, $subscriptionId]
        );

        return [
            'stripe_subscription_id' => $stripeSubId,
            'stripe_status' => (string) ($remote['status'] ?? ''),
            'crm_status' => $crmStatus,
            'next_billing_date' => $nextBillingDate,
            'canceled_at' => $canceledAt,
            'cancel_at_period_end' => (bool) ($remote['cancel_at_period_end'] ?? false),
        ];
    }

    /** Motivo detalhado da última falha de um PaymentIntent (recusa do cartão, 3DS etc.). */
    public function fetchPaymentFailureDetails(string $paymentIntentId): ?array
    {
        $paymentIntentId = trim($paymentIntentId);
        if ($paymentIntentId === '') {
            return null;
        }

        $pi = $this->request('GET', '/payment_intents/' . rawurlencode($paymentIntentId));
        $err = $pi['last_payment_error'] ?? null;
        if (!is_array($err)) {
            return null;
        }

        return [
            'message' => (string) ($err['message'] ?? ''),
            'code' => (string) ($err['code'] ?? ''),
            'decline_code' => (string) ($err['decline_code'] ?? ''),
            'brand' => (string) ($err['payment_method']['card']['brand'] ?? ''),
            'last4' => (string) ($err['payment_method']['card']['last4'] ?? ''),
        ];
    }

    public function fetchChargeFee(string $chargeId): ?array
    {
        $chargeId = trim($chargeId);
        if ($chargeId === '') {
            return null;
        }

        $charge = $this->request(
            'GET',
            '/charges/' . rawurlencode($chargeId) . '?expand[]=balance_transaction'
        );

        $bt = $charge['balance_transaction'] ?? null;
        if (!is_array($bt)) {
            return null;
        }

        $feeCents = (int) ($bt['fee'] ?? 0);
        $netCents = (int) ($bt['net'] ?? 0);

        return [
            'charge_id' => $chargeId,
            'balance_transaction_id' => (string) ($bt['id'] ?? ''),
            'fee_cents' => $feeCents,
            'fee_amount' => round($feeCents / 100, 2),
            'net_cents' => $netCents,
            'net_amount' => round($netCents / 100, 2),
            'currency' => strtoupper((string) ($bt['currency'] ?? 'BRL')),
            'exchange_rate' => isset($bt['exchange_rate']) ? (float) $bt['exchange_rate'] : null,
        ];
    }

    public function verifyWebhookSignature(string $rawBody, string $sigHeader, string $secret, int $tolerance = 300): array
    {
        $secret = trim($secret);
        if ($secret === '') {
            throw new RuntimeException('Segredo do webhook Stripe não configurado.');
        }

        $sigHeader = trim($sigHeader);
        if ($sigHeader === '') {
            throw new RuntimeException('Cabeçalho Stripe-Signature ausente.');
        }

        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $sigHeader) as $part) {
            $kv = explode('=', trim($part), 2);
            if (count($kv) !== 2) {
                continue;
            }
            if ($kv[0] === 't') {
                $timestamp = $kv[1];
            } elseif ($kv[0] === 'v1') {
                $signatures[] = $kv[1];
            }
        }

        if ($timestamp === null || !ctype_digit($timestamp) || $signatures === []) {
            throw new RuntimeException('Formato inválido no cabeçalho Stripe-Signature.');
        }

        if (abs(time() - (int) $timestamp) > $tolerance) {
            throw new RuntimeException('Timestamp do webhook Stripe fora da janela de tolerância.');
        }

        $expected = hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret);
        $valid = false;
        foreach ($signatures as $sig) {
            if (hash_equals($expected, $sig)) {
                $valid = true;
                break;
            }
        }

        if (!$valid) {
            throw new RuntimeException('Assinatura do webhook Stripe inválida.');
        }

        try {
            $event = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException('Payload JSON do webhook Stripe inválido.', 0, $e);
        }

        if (!is_array($event) || empty($event['id']) || empty($event['type'])) {
            throw new RuntimeException('Evento Stripe incompleto.');
        }

        return $event;
    }

    private function request(string $method, string $path, array $params = []): array
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('A extensão cURL do PHP é necessária para integrar com a Stripe.');
        }

        $settings = $this->getSettings(false);
        $secretKey = trim((string) ($settings['stripe_secret_key'] ?? ''));
        if ($secretKey === '') {
            throw new RuntimeException('Chave secreta da Stripe (Secret Key) não configurada.');
        }

        $url = self::API_BASE . $path;
        $method = strtoupper($method);
        if ($method === 'GET' && $params !== []) {
            $separator = str_contains($url, '?') ? '&' : '?';
            $url .= $separator . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        }

        $headers = [
            'Authorization: Bearer ' . $secretKey,
            'Stripe-Version: ' . self::API_VERSION,
            'Accept: application/json',
        ];
        if ($method === 'POST') {
            $headers[] = 'Idempotency-Key: ' . $this->generateUuidV4();
        }

        $curl = curl_init($url);
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
        ];
        if ($method === 'POST') {
            $options[CURLOPT_POSTFIELDS] = http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        }
        curl_setopt_array($curl, $options);

        $body = curl_exec($curl);
        $curlError = curl_error($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);

        if ($body === false) {
            throw new RuntimeException('Não foi possível conectar à API da Stripe: ' . ($curlError ?: 'erro de rede.'));
        }

        $decoded = json_decode((string) $body, true);
        if ($status < 200 || $status >= 300) {
            $msg = is_array($decoded) ? (string) ($decoded['error']['message'] ?? '') : '';
            throw new RuntimeException(
                'A Stripe recusou a solicitação (HTTP ' . $status . ')' . ($msg !== '' ? ': ' . $msg : '.')
            );
        }

        if (!is_array($decoded)) {
            throw new RuntimeException('A Stripe retornou uma resposta inválida.');
        }

        return $decoded;
    }

    public function refundPayment(int $paymentId, ?string $reason = null): array
    {
        $payment = $this->db->fetch(
            'SELECT id, business_unit_id, subscription_id, client_id, category_id, description,
                    status, amount, base_amount, currency, exchange_rate, exchange_rate_source,
                    amount_brl, fee_amount, fee_brl, net_brl, due_date, payment_date, settlement_date,
                    payment_method, stripe_invoice_id, stripe_payment_intent_id, stripe_charge_id,
                    renewal_start_date, renewal_end_date, notes
             FROM payments
             WHERE id = ?',
            [$paymentId]
        );
        if (!$payment) {
            throw new RuntimeException('Pagamento não encontrado.');
        }
        if ((string) ($payment['status'] ?? '') !== 'paid') {
            throw new RuntimeException('Apenas pagamentos com status Pago podem ser estornados.');
        }
        if (str_contains((string) ($payment['notes'] ?? ''), '[Estornado')) {
            throw new RuntimeException('Este pagamento já foi estornado anteriormente.');
        }

        $paymentIntentId = trim((string) ($payment['stripe_payment_intent_id'] ?? ''));
        $chargeId = trim((string) ($payment['stripe_charge_id'] ?? ''));
        $invoiceId = trim((string) ($payment['stripe_invoice_id'] ?? ''));

        if ($paymentIntentId === '' && $chargeId === '' && $invoiceId !== '') {
            $invoice = $this->request('GET', '/invoices/' . rawurlencode($invoiceId));
            $paymentIntentId = trim((string) ($invoice['payment_intent'] ?? ''));
            $chargeId = trim((string) ($invoice['charge'] ?? ''));
            if ($paymentIntentId === '' && $chargeId === '') {
                $invPayments = $this->request('GET', '/invoice_payments', ['invoice' => $invoiceId, 'limit' => 5]);
                foreach ((array) ($invPayments['data'] ?? []) as $ip) {
                    $pi = trim((string) ($ip['payment']['payment_intent'] ?? ''));
                    $ch = trim((string) ($ip['payment']['charge'] ?? ''));
                    if ($pi !== '' || $ch !== '') {
                        $paymentIntentId = $pi;
                        $chargeId = $ch;
                        break;
                    }
                }
            }
            if ($paymentIntentId !== '' || $chargeId !== '') {
                $this->db->query(
                    'UPDATE payments SET stripe_payment_intent_id = COALESCE(NULLIF(?, \'\'), stripe_payment_intent_id), stripe_charge_id = COALESCE(NULLIF(?, \'\'), stripe_charge_id) WHERE id = ?',
                    [$paymentIntentId, $chargeId, $paymentId]
                );
            }
        }

        if ($paymentIntentId === '' && $chargeId === '') {
            throw new RuntimeException('Este pagamento não possui identificador da Stripe para estorno.');
        }

        $payload = [];
        if ($paymentIntentId !== '') {
            $payload['payment_intent'] = $paymentIntentId;
        } else {
            $payload['charge'] = $chargeId;
        }
        if ($reason !== null && in_array($reason, ['duplicate', 'fraudulent', 'requested_by_customer'], true)) {
            $payload['reason'] = $reason;
        }

        $refund = $this->request('POST', '/refunds', $payload);
        $refundId = trim((string) ($refund['id'] ?? ''));
        if ($refundId === '') {
            throw new RuntimeException('A Stripe não retornou o identificador do estorno.');
        }

        $noteLine = '[Estornado em ' . date('d/m/Y H:i') . ' — ref. ' . $refundId . ']';
        $existingNotes = trim((string) ($payment['notes'] ?? ''));
        $updatedNotes = $existingNotes !== '' ? ($existingNotes . "\n" . $noteLine) : $noteLine;
        $today = date('Y-m-d');
        $origDesc = trim((string) ($payment['description'] ?? 'Pagamento Stripe'));
        $refundDesc = mb_substr('Estorno: ' . $origDesc, 0, 190);

        $this->db->transaction(static function (Database $db) use ($paymentId, $payment, $refundId, $updatedNotes, $today, $refundDesc, $paymentIntentId, $chargeId): void {
            $db->query(
                'UPDATE payments SET notes = ? WHERE id = ?',
                [$updatedNotes, $paymentId]
            );

            $refundPaymentId = $db->insert(
                "INSERT INTO payments (
                    business_unit_id, subscription_id, client_id, category_id, description,
                    amount, base_amount, currency, exchange_rate, exchange_rate_source,
                    amount_brl, fee_amount, fee_brl, net_brl, status,
                    due_date, payment_date, settlement_date, payment_method, external_reference,
                    stripe_invoice_id, stripe_payment_intent_id, stripe_charge_id,
                    notes
                 ) VALUES (
                    ?, ?, ?, ?, ?,
                    ?, ?, ?, ?, ?,
                    ?, 0.00, 0.00, ?, 'refunded',
                    ?, ?, ?, ?, ?,
                    NULL, ?, ?,
                    ?
                 )",
                [
                    $payment['business_unit_id'] ?: null,
                    $payment['subscription_id'] ?: null,
                    (int) $payment['client_id'],
                    $payment['category_id'] ?: null,
                    $refundDesc,
                    (float) $payment['amount'],
                    (float) ($payment['base_amount'] ?? $payment['amount']),
                    (string) $payment['currency'],
                    (float) ($payment['exchange_rate'] ?? 1.0),
                    (string) ($payment['exchange_rate_source'] ?? ''),
                    (float) $payment['amount_brl'],
                    (float) $payment['net_brl'],
                    $today,
                    $today,
                    $today,
                    (string) ($payment['payment_method'] ?: 'Stripe'),
                    $refundId,
                    $paymentIntentId !== '' ? $paymentIntentId : null,
                    $chargeId !== '' ? $chargeId : null,
                    'Estorno do pagamento #' . $paymentId . ' (' . $refundId . ').',
                ]
            );

            $subId = (int) ($payment['subscription_id'] ?? 0);
            if ($subId > 0) {
                $prevBillingDate = trim((string) ($payment['renewal_start_date'] ?? ''));
                if ($prevBillingDate === '') {
                    $prevBillingDate = (string) ($db->value(
                        "SELECT COALESCE(renewal_end_date, due_date)
                         FROM payments
                         WHERE subscription_id = ? AND id < ? AND status = 'paid'
                         ORDER BY id DESC LIMIT 1",
                        [$subId, $paymentId]
                    ) ?: '');
                }
                if ($prevBillingDate !== '') {
                    $db->query(
                        'UPDATE subscriptions SET next_billing_date = ? WHERE id = ?',
                        [$prevBillingDate, $subId]
                    );
                }

                $db->insert(
                    'INSERT INTO subscription_events (subscription_id, payment_id, user_id, event_type, event_date, summary, details) VALUES (?, ?, NULL, ?, ?, ?, ?)',
                    [
                        $subId,
                        $refundPaymentId,
                        'refund',
                        $today,
                        'Estorno processado via Stripe (' . $refundId . ')',
                        json_encode([
                            'stripe_refund_id' => $refundId,
                            'original_payment_id' => $paymentId,
                            'amount' => (float) $payment['amount'],
                            'currency' => (string) $payment['currency'],
                            'reverted_next_billing_date' => $prevBillingDate !== '' ? $prevBillingDate : null,
                        ], JSON_UNESCAPED_UNICODE),
                    ]
                );
            }
        });

        return [
            'refund_id' => $refundId,
            'status' => (string) ($refund['status'] ?? ''),
            'amount' => round(((int) ($refund['amount'] ?? 0)) / 100, 2),
        ];
    }

    private function mapBillingCycle(string $cycle): array
    {
        return match ($cycle) {
            'quarterly' => ['interval' => 'month', 'interval_count' => 3],
            'semiannual' => ['interval' => 'month', 'interval_count' => 6],
            'annual' => ['interval' => 'year', 'interval_count' => 1],
            default => ['interval' => 'month', 'interval_count' => 1],
        };
    }

    private function mapStripeStatus(string $stripeStatus): string
    {
        return match ($stripeStatus) {
            'trialing' => 'trial',
            'active' => 'active',
            'paused' => 'paused',
            'canceled', 'incomplete_expired' => 'canceled',
            default => 'past_due',
        };
    }

    private function generateUuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
