<?php

declare(strict_types=1);

use App\Core\Database;
use App\Services\ExchangeRateService;
use App\Services\StripeService;
use App\Services\TelegramService;

require __DIR__ . '/app/bootstrap.php';

header('Content-Type: application/json; charset=UTF-8');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method Not Allowed'], JSON_UNESCAPED_UNICODE);
    exit;
}

$rawBody = (string) file_get_contents('php://input');
$sigHeader = (string) ($_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '');

$stripe = new StripeService($db);
$settings = $stripe->getSettings(false);

try {
    $event = $stripe->verifyWebhookSignature(
        $rawBody,
        $sigHeader,
        (string) ($settings['stripe_webhook_secret'] ?? '')
    );
} catch (Throwable $exception) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => $exception->getMessage()], JSON_UNESCAPED_UNICODE);
    exit;
}

$eventId = (string) $event['id'];
$eventType = (string) $event['type'];

$existing = $db->fetch(
    'SELECT id, status FROM stripe_webhook_events WHERE event_id = ?',
    [$eventId]
);

if ($existing && $existing['status'] !== 'failed') {
    http_response_code(200);
    echo json_encode(['ok' => true, 'duplicate' => true, 'event_id' => $eventId], JSON_UNESCAPED_UNICODE);
    exit;
}

if (!$existing) {
    try {
        $db->insert(
            "INSERT INTO stripe_webhook_events (event_id, event_type, status, payload_json) VALUES (?, ?, 'processed', ?)",
            [$eventId, $eventType, $rawBody]
        );
    } catch (PDOException $exception) {
        if ((string) $exception->getCode() === '23000') {
            http_response_code(200);
            echo json_encode(['ok' => true, 'duplicate' => true, 'event_id' => $eventId], JSON_UNESCAPED_UNICODE);
            exit;
        }
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'Erro ao registrar evento webhook.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
} else {
    $db->query(
        "UPDATE stripe_webhook_events SET status = 'processed', error_message = NULL, processed_at = NOW() WHERE event_id = ?",
        [$eventId]
    );
}

try {
    $handled = handleStripeWebhookEvent($db, $stripe, $event);

    // Notificações Telegram (nunca lançam exceção; falha aqui não afeta o webhook).
    (new TelegramService($db))->notifyStripeEvent($event, $stripe);

    if (!$handled) {
        $db->query(
            "UPDATE stripe_webhook_events SET status = 'ignored' WHERE event_id = ?",
            [$eventId]
        );
    }

    http_response_code(200);
    echo json_encode([
        'ok' => true,
        'event_id' => $eventId,
        'event_type' => $eventType,
        'handled' => $handled,
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $exception) {
    $db->query(
        "UPDATE stripe_webhook_events SET status = 'failed', error_message = ? WHERE event_id = ?",
        [mb_substr($exception->getMessage(), 0, 2000), $eventId]
    );
    error_log('[Nexo Stripe webhook] ' . $eventId . ': ' . $exception->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Erro ao processar evento Stripe.'], JSON_UNESCAPED_UNICODE);
}

/**
 * Processa eventos Stripe suportados e atualiza o CRM.
 */
function handleStripeWebhookEvent(Database $db, StripeService $stripe, array $event): bool
{
    $eventType = (string) ($event['type'] ?? '');
    $object = is_array($event['data']['object'] ?? null) ? $event['data']['object'] : [];

    return match ($eventType) {
        'checkout.session.completed' => handleCheckoutSessionCompleted($db, $stripe, $object),
        'invoice.paid' => handleInvoicePaid($db, $stripe, $object),
        'invoice.payment_failed' => handleInvoicePaymentFailed($db, $object),
        'charge.refunded' => handleChargeRefunded($db, $object),
        'payment_intent.payment_failed',
        'invoice.payment_action_required',
        'checkout.session.expired',
        'charge.dispute.created' => true, // tratados apenas como notificação Telegram
        'customer.subscription.updated', 'customer.subscription.deleted' => handleSubscriptionSyncEvent($db, $eventType, $object),
        default => false,
    };
}

function handleCheckoutSessionCompleted(Database $db, StripeService $stripe, array $session): bool
{
    if (($session['mode'] ?? '') === 'payment') {
        return handleOneOffCheckoutCompleted($db, $stripe, $session);
    }

    $crmSubId = (int) ($session['client_reference_id'] ?? $session['metadata']['crm_subscription_id'] ?? 0);
    $stripeSubId = trim((string) ($session['subscription'] ?? ''));
    $stripeCustomerId = trim((string) ($session['customer'] ?? ''));
    $sessionId = trim((string) ($session['id'] ?? ''));

    if ($crmSubId <= 0 && $sessionId !== '') {
        $crmSubId = (int) $db->value(
            'SELECT id FROM subscriptions WHERE stripe_checkout_session_id = ?',
            [$sessionId]
        );
    }

    if ($crmSubId <= 0) {
        return false;
    }

    $sub = $db->fetch('SELECT id, client_id, status FROM subscriptions WHERE id = ?', [$crmSubId]);
    if (!$sub) {
        return false;
    }

    $db->transaction(static function (Database $db) use ($sub, $crmSubId, $stripeSubId, $stripeCustomerId, $sessionId): void {
        $db->query(
            "UPDATE subscriptions
             SET stripe_subscription_id = COALESCE(NULLIF(?, ''), stripe_subscription_id),
                 stripe_checkout_session_id = COALESCE(NULLIF(?, ''), stripe_checkout_session_id),
                 status = 'active',
                 canceled_at = NULL,
                 payment_method = COALESCE(NULLIF(payment_method, ''), 'Stripe')
             WHERE id = ?",
            [$stripeSubId, $sessionId, $crmSubId]
        );

        if ($stripeCustomerId !== '') {
            $db->query(
                "UPDATE clients
                 SET stripe_customer_id = ?
                 WHERE id = ? AND (stripe_customer_id IS NULL OR stripe_customer_id = '')",
                [$stripeCustomerId, (int) $sub['client_id']]
            );
        }

        $db->insert(
            'INSERT INTO subscription_events (subscription_id, user_id, event_type, event_date, summary, details) VALUES (?, NULL, ?, ?, ?, ?)',
            [
                $crmSubId,
                'stripe_checkout_completed',
                date('Y-m-d'),
                'Checkout Stripe concluído; assinatura ativada.',
                json_encode([
                    'stripe_subscription_id' => $stripeSubId,
                    'stripe_checkout_session_id' => $sessionId,
                    'stripe_customer_id' => $stripeCustomerId,
                ], JSON_UNESCAPED_UNICODE),
            ]
        );
    });

    return true;
}

function handleOneOffCheckoutCompleted(Database $db, StripeService $stripe, array $session): bool
{
    $sessionId = trim((string) ($session['id'] ?? ''));
    $crmPaymentId = (int) ($session['metadata']['crm_payment_id'] ?? 0);

    if ($crmPaymentId <= 0) {
        $clientRef = trim((string) ($session['client_reference_id'] ?? ''));
        if (preg_match('/^pay_(\d+)$/', $clientRef, $m)) {
            $crmPaymentId = (int) $m[1];
        }
    }

    if ($crmPaymentId <= 0 && $sessionId !== '') {
        $crmPaymentId = (int) $db->value(
            'SELECT id FROM payments WHERE stripe_checkout_session_id = ?',
            [$sessionId]
        );
    }

    if ($crmPaymentId <= 0) {
        return false;
    }

    $payment = $db->fetch(
        'SELECT id, client_id, status, amount, currency, notes FROM payments WHERE id = ?',
        [$crmPaymentId]
    );
    if (!$payment) {
        return false;
    }

    if (($payment['status'] ?? '') === 'paid') {
        return true;
    }

    $today = date('Y-m-d');
    $currency = strtoupper(trim((string) ($session['currency'] ?? $payment['currency'] ?? 'BRL')));
    if (!in_array($currency, ['BRL', 'USD'], true)) {
        $currency = strtoupper((string) ($payment['currency'] ?? 'BRL')) === 'USD' ? 'USD' : 'BRL';
    }

    $amountTotalCents = (int) ($session['amount_total'] ?? 0);
    $amount = $amountTotalCents > 0 ? round($amountTotalCents / 100, 2) : (float) ($payment['amount'] ?? 0);

    if ($currency === 'USD') {
        $rates = new ExchangeRateService($db);
        $quote = $rates->forDate($today, false, 'USD', 'BRL');
        $exchangeRate = (float) ($quote['usd_to_brl'] ?? $quote['bid'] ?? 1.0);
        if ($exchangeRate <= 0) {
            $exchangeRate = 1.0;
        }
        $exchangeRateSource = mb_substr((string) ($quote['source'] ?? 'Frankfurter'), 0, 80);
        $amountBrl = round($amount * $exchangeRate, 2);
    } else {
        $exchangeRate = 1.0;
        $exchangeRateSource = 'BRL';
        $amountBrl = round($amount, 2);
    }

    $paymentIntentId = trim((string) ($session['payment_intent'] ?? ''));
    $stripeCustomerId = trim((string) ($session['customer'] ?? ''));
    $chargeId = '';
    $feeAmount = 0.0;
    $feeBrl = 0.0;

    if ($paymentIntentId !== '') {
        try {
            $piFee = fetchOneOffPaymentIntentFee($stripe, $paymentIntentId);
            if ($piFee !== null) {
                $chargeId = (string) ($piFee['charge_id'] ?? '');
                $btCurrency = strtoupper((string) ($piFee['currency'] ?? 'BRL'));
                $btFee = (float) ($piFee['fee_amount'] ?? 0.0);
                if ($btCurrency === 'BRL') {
                    $feeBrl = $btFee;
                    $feeAmount = ($currency === 'USD' && $exchangeRate > 0)
                        ? round($feeBrl / $exchangeRate, 2)
                        : $feeBrl;
                } else {
                    $feeAmount = $btFee;
                    $feeBrl = $btCurrency === 'USD'
                        ? round($feeAmount * $exchangeRate, 2)
                        : $feeAmount;
                }
            }
        } catch (Throwable $exception) {
            error_log('[Nexo Stripe webhook] Falha ao consultar taxa do payment_intent ' . $paymentIntentId . ': ' . $exception->getMessage());
        }
    }

    $netBrl = round(max(0.0, $amountBrl - $feeBrl), 2);
    $noteLine = '[Pagamento único confirmado automaticamente via webhook Stripe em ' . date('d/m/Y H:i') . ']';
    $existingNotes = trim((string) ($payment['notes'] ?? ''));
    $updatedNotes = $existingNotes !== '' ? ($existingNotes . "\n" . $noteLine) : $noteLine;

    $db->transaction(static function (Database $db) use (
        $crmPaymentId,
        $payment,
        $today,
        $amount,
        $exchangeRate,
        $exchangeRateSource,
        $amountBrl,
        $feeAmount,
        $feeBrl,
        $netBrl,
        $paymentIntentId,
        $chargeId,
        $sessionId,
        $stripeCustomerId,
        $updatedNotes
    ): void {
        $db->query(
            "UPDATE payments
             SET status = 'paid',
                 payment_date = ?,
                 settlement_date = ?,
                 payment_method = COALESCE(NULLIF(payment_method, ''), 'Stripe'),
                 stripe_payment_intent_id = COALESCE(NULLIF(?, ''), stripe_payment_intent_id),
                 stripe_charge_id = COALESCE(NULLIF(?, ''), stripe_charge_id),
                 stripe_checkout_session_id = COALESCE(NULLIF(?, ''), stripe_checkout_session_id),
                 amount = ?,
                 exchange_rate = ?,
                 exchange_rate_source = ?,
                 amount_brl = ?,
                 fee_amount = ?,
                 fee_brl = ?,
                 net_brl = ?,
                 notes = ?
             WHERE id = ?",
            [
                $today,
                $today,
                $paymentIntentId,
                $chargeId,
                $sessionId,
                $amount,
                $exchangeRate,
                $exchangeRateSource,
                $amountBrl,
                $feeAmount,
                $feeBrl,
                $netBrl,
                $updatedNotes,
                $crmPaymentId,
            ]
        );

        if ($stripeCustomerId !== '') {
            $db->query(
                "UPDATE clients
                 SET stripe_customer_id = ?
                 WHERE id = ? AND (stripe_customer_id IS NULL OR stripe_customer_id = '')",
                [$stripeCustomerId, (int) $payment['client_id']]
            );
        }
    });

    return true;
}

function fetchOneOffPaymentIntentFee(StripeService $stripe, string $paymentIntentId): ?array
{
    $paymentIntentId = trim($paymentIntentId);
    if ($paymentIntentId === '' || !function_exists('curl_init')) {
        return null;
    }

    $settings = $stripe->getSettings(false);
    $secretKey = trim((string) ($settings['stripe_secret_key'] ?? ''));
    if ($secretKey === '') {
        return null;
    }

    $url = 'https://api.stripe.com/v1/payment_intents/' . rawurlencode($paymentIntentId)
        . '?expand[]=latest_charge.balance_transaction';

    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $secretKey,
            'Stripe-Version: 2024-06-20',
            'Accept: application/json',
        ],
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 30,
    ]);

    $body = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);

    if ($body === false || $status < 200 || $status >= 300) {
        return null;
    }

    $pi = json_decode((string) $body, true);
    if (!is_array($pi)) {
        return null;
    }

    $latestCharge = $pi['latest_charge'] ?? null;
    if (is_string($latestCharge) && $latestCharge !== '') {
        return $stripe->fetchChargeFee($latestCharge);
    }

    if (!is_array($latestCharge)) {
        return null;
    }

    $chargeId = trim((string) ($latestCharge['id'] ?? ''));
    $bt = $latestCharge['balance_transaction'] ?? null;
    if (is_array($bt)) {
        $feeCents = (int) ($bt['fee'] ?? 0);
        return [
            'charge_id' => $chargeId,
            'fee_cents' => $feeCents,
            'fee_amount' => round($feeCents / 100, 2),
            'currency' => strtoupper((string) ($bt['currency'] ?? 'BRL')),
        ];
    }

    if ($chargeId !== '') {
        return $stripe->fetchChargeFee($chargeId);
    }

    return null;
}

function handleInvoicePaid(Database $db, StripeService $stripe, array $invoice): bool
{
    $invoiceId = trim((string) ($invoice['id'] ?? ''));
    if ($invoiceId !== '' && $db->value('SELECT id FROM payments WHERE stripe_invoice_id = ?', [$invoiceId])) {
        return true;
    }

    $stripeSubId = trim((string) ($invoice['subscription'] ?? ''));
    $crmSubId = (int) (
        $invoice['subscription_details']['metadata']['crm_subscription_id']
        ?? $invoice['lines']['data'][0]['metadata']['crm_subscription_id']
        ?? $invoice['metadata']['crm_subscription_id']
        ?? 0
    );

    $sub = findSubscriptionForWebhook($db, $crmSubId, $stripeSubId);
    if (!$sub) {
        return false;
    }

    $currency = strtoupper(trim((string) ($invoice['currency'] ?? $sub['currency'] ?? 'BRL')));
    if (!in_array($currency, ['BRL', 'USD'], true)) {
        $currency = (string) ($sub['currency'] ?? 'BRL');
    }

    $amountPaidCents = (int) ($invoice['amount_paid'] ?? 0);
    $amount = round($amountPaidCents / 100, 2);

    $paidTs = (int) ($invoice['status_transitions']['paid_at'] ?? $invoice['created'] ?? time());
    $paymentDate = date('Y-m-d', $paidTs > 0 ? $paidTs : time());

    if ($currency === 'USD') {
        $rates = new ExchangeRateService($db);
        $quote = $rates->forDate($paymentDate, false, 'USD', 'BRL');
        $exchangeRate = (float) ($quote['usd_to_brl'] ?? $quote['bid'] ?? 1.0);
        if ($exchangeRate <= 0) {
            $exchangeRate = 1.0;
        }
        $exchangeRateSource = (string) ($quote['source'] ?? 'Frankfurter');
        $amountBrl = round($amount * $exchangeRate, 2);
    } else {
        $exchangeRate = 1.0;
        $exchangeRateSource = 'BRL';
        $amountBrl = $amount;
    }

    $paymentIntentId = trim((string) ($invoice['payment_intent'] ?? ''));
    $chargeId = trim((string) ($invoice['charge'] ?? ''));

    $feeAmount = 0.0;
    $feeBrl = 0.0;
    if ($chargeId !== '') {
        try {
            $chargeFee = $stripe->fetchChargeFee($chargeId);
            if ($chargeFee !== null) {
                $btCurrency = strtoupper((string) ($chargeFee['currency'] ?? 'BRL'));
                $btFee = (float) ($chargeFee['fee_amount'] ?? 0.0);
                if ($btCurrency === 'BRL') {
                    $feeBrl = $btFee;
                    $feeAmount = ($currency === 'USD' && $exchangeRate > 0)
                        ? round($feeBrl / $exchangeRate, 2)
                        : $feeBrl;
                } else {
                    $feeAmount = $btFee;
                    $feeBrl = $btCurrency === 'USD'
                        ? round($feeAmount * $exchangeRate, 2)
                        : $feeAmount;
                }
            }
        } catch (Throwable $exception) {
            error_log('[Nexo Stripe webhook] Falha ao consultar taxa do charge ' . $chargeId . ': ' . $exception->getMessage());
        }
    }

    $netBrl = round(max(0.0, $amountBrl - $feeBrl), 2);

    $currentDue = trim((string) ($sub['next_billing_date'] ?? ''));
    $anchorDate = ($currentDue !== '' && $currentDue >= $paymentDate) ? $currentDue : $paymentDate;
    $cycleMonths = match ((string) ($sub['billing_cycle'] ?? 'monthly')) {
        'quarterly' => 3,
        'semiannual' => 6,
        'annual' => 12,
        default => 1,
    };
    $anchorDt = new DateTimeImmutable($anchorDate);
    $anchorDay = (int) $anchorDt->format('d');
    $targetMonth = $anchorDt->modify('first day of this month')->modify('+' . $cycleMonths . ' months');
    $lastDayOfTargetMonth = (int) $targetMonth->format('t');
    $nextBillingDate = $targetMonth->setDate(
        (int) $targetMonth->format('Y'),
        (int) $targetMonth->format('m'),
        min($anchorDay, $lastDayOfTargetMonth)
    )->format('Y-m-d');

    $renewalStartDate = $currentDue !== '' ? $currentDue : $paymentDate;
    $renewalEndDate = $nextBillingDate;

    $description = 'Assinatura Stripe: ' . (string) ($sub['product_name'] ?? ('#' . $sub['id']));

    $db->transaction(static function (Database $db) use (
        $sub,
        $description,
        $amount,
        $currency,
        $exchangeRate,
        $exchangeRateSource,
        $amountBrl,
        $feeAmount,
        $feeBrl,
        $netBrl,
        $paymentDate,
        $renewalStartDate,
        $renewalEndDate,
        $nextBillingDate,
        $invoiceId,
        $paymentIntentId,
        $chargeId,
        $stripeSubId
    ): void {
        $paymentId = $db->insert(
            "INSERT INTO payments (
                business_unit_id, subscription_id, client_id, category_id, description,
                amount, base_amount, currency, exchange_rate, exchange_rate_source,
                amount_brl, fee_amount, fee_brl, net_brl, status,
                due_date, payment_date, settlement_date, payment_method, external_reference,
                stripe_invoice_id, stripe_payment_intent_id, stripe_charge_id,
                renewal_start_date, renewal_end_date, notes
             ) VALUES (
                ?, ?, ?, ?, ?,
                ?, ?, ?, ?, ?,
                ?, ?, ?, ?, 'paid',
                ?, ?, ?, 'Stripe', ?,
                ?, ?, ?,
                ?, ?, ?
             )",
            [
                $sub['business_unit_id'] ?: null,
                (int) $sub['id'],
                (int) $sub['client_id'],
                $sub['category_id'] ?: null,
                mb_substr($description, 0, 190),
                $amount,
                $amount,
                $currency,
                $exchangeRate,
                mb_substr($exchangeRateSource, 0, 80),
                $amountBrl,
                $feeAmount,
                $feeBrl,
                $netBrl,
                $paymentDate,
                $paymentDate,
                $paymentDate,
                $invoiceId !== '' ? $invoiceId : null,
                $invoiceId !== '' ? $invoiceId : null,
                $paymentIntentId !== '' ? $paymentIntentId : null,
                $chargeId !== '' ? $chargeId : null,
                $renewalStartDate,
                $renewalEndDate,
                'Pagamento confirmado automaticamente via webhook Stripe.',
            ]
        );

        $db->query(
            "UPDATE subscriptions
             SET status = 'active',
                 next_billing_date = ?,
                 canceled_at = NULL,
                 stripe_subscription_id = COALESCE(NULLIF(stripe_subscription_id, ''), ?)
             WHERE id = ?",
            [$nextBillingDate, $stripeSubId, (int) $sub['id']]
        );

        $db->insert(
            'INSERT INTO subscription_events (subscription_id, payment_id, user_id, event_type, event_date, summary, details) VALUES (?, ?, NULL, ?, ?, ?, ?)',
            [
                (int) $sub['id'],
                $paymentId,
                'stripe_invoice_paid',
                $paymentDate,
                'Fatura Stripe paga e registrada automaticamente.',
                json_encode([
                    'stripe_invoice_id' => $invoiceId,
                    'stripe_payment_intent_id' => $paymentIntentId,
                    'stripe_charge_id' => $chargeId,
                    'amount' => $amount,
                    'currency' => $currency,
                    'amount_brl' => $amountBrl,
                    'fee_brl' => $feeBrl,
                    'net_brl' => $netBrl,
                    'next_billing_date' => $nextBillingDate,
                ], JSON_UNESCAPED_UNICODE),
            ]
        );
    });

    return true;
}

function handleInvoicePaymentFailed(Database $db, array $invoice): bool
{
    $stripeSubId = trim((string) ($invoice['subscription'] ?? ''));
    $crmSubId = (int) (
        $invoice['subscription_details']['metadata']['crm_subscription_id']
        ?? $invoice['lines']['data'][0]['metadata']['crm_subscription_id']
        ?? $invoice['metadata']['crm_subscription_id']
        ?? 0
    );

    $sub = findSubscriptionForWebhook($db, $crmSubId, $stripeSubId);
    if (!$sub) {
        return false;
    }

    $invoiceId = trim((string) ($invoice['id'] ?? ''));

    $db->transaction(static function (Database $db) use ($sub, $invoiceId, $stripeSubId): void {
        $db->query(
            "UPDATE subscriptions SET status = 'past_due' WHERE id = ?",
            [(int) $sub['id']]
        );

        $db->insert(
            'INSERT INTO subscription_events (subscription_id, user_id, event_type, event_date, summary, details) VALUES (?, NULL, ?, ?, ?, ?)',
            [
                (int) $sub['id'],
                'stripe_payment_failed',
                date('Y-m-d'),
                'Falha no pagamento da fatura Stripe; assinatura marcada como atrasada.',
                json_encode([
                    'stripe_invoice_id' => $invoiceId,
                    'stripe_subscription_id' => $stripeSubId,
                ], JSON_UNESCAPED_UNICODE),
            ]
        );
    });

    return true;
}

function handleChargeRefunded(Database $db, array $charge): bool
{
    $chargeId = trim((string) ($charge['id'] ?? ''));
    $paymentIntentId = trim((string) ($charge['payment_intent'] ?? ''));
    if ($chargeId === '' && $paymentIntentId === '') {
        return false;
    }

    $payment = $db->fetch(
        "SELECT id, business_unit_id, subscription_id, client_id, category_id, description,
                status, amount, base_amount, currency, exchange_rate, exchange_rate_source,
                amount_brl, net_brl, payment_method, renewal_start_date, renewal_end_date, notes
         FROM payments
         WHERE status = 'paid'
           AND ((stripe_charge_id = ? AND ? <> '') OR (stripe_payment_intent_id = ? AND ? <> ''))
         ORDER BY id DESC LIMIT 1",
        [$chargeId, $chargeId, $paymentIntentId, $paymentIntentId]
    );
    if (!$payment || str_contains((string) ($payment['notes'] ?? ''), '[Estornado')) {
        return true;
    }

    $noteLine = '[Estornado via webhook Stripe em ' . date('d/m/Y H:i') . ']';
    $existingNotes = trim((string) ($payment['notes'] ?? ''));
    $updatedNotes = $existingNotes !== '' ? ($existingNotes . "\n" . $noteLine) : $noteLine;
    $today = date('Y-m-d');
    $origDesc = trim((string) ($payment['description'] ?? 'Pagamento Stripe'));
    $refundDesc = mb_substr('Estorno: ' . $origDesc, 0, 190);

    $db->transaction(static function (Database $db) use ($payment, $updatedNotes, $chargeId, $paymentIntentId, $today, $refundDesc): void {
        $db->query(
            'UPDATE payments SET notes = ? WHERE id = ?',
            [$updatedNotes, (int) $payment['id']]
        );

        $refundPaymentId = $db->insert(
            "INSERT INTO payments (
                business_unit_id, subscription_id, client_id, category_id, description,
                amount, base_amount, currency, exchange_rate, exchange_rate_source,
                amount_brl, fee_amount, fee_brl, net_brl, status,
                due_date, payment_date, settlement_date, payment_method, external_reference,
                stripe_invoice_id, stripe_payment_intent_id, stripe_charge_id, notes
             ) VALUES (
                ?, ?, ?, ?, ?,
                ?, ?, ?, ?, ?,
                ?, 0.00, 0.00, ?, 'refunded',
                ?, ?, ?, ?, ?,
                NULL, ?, ?, ?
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
                $chargeId !== '' ? $chargeId : $paymentIntentId,
                $paymentIntentId !== '' ? $paymentIntentId : null,
                $chargeId !== '' ? $chargeId : null,
                'Estorno do pagamento #' . (int) $payment['id'] . ' confirmado via webhook Stripe.',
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
                    [$subId, (int) $payment['id']]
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
                    'Estorno confirmado via webhook Stripe',
                    json_encode([
                        'stripe_charge_id' => $chargeId,
                        'original_payment_id' => (int) $payment['id'],
                        'amount' => (float) $payment['amount'],
                        'currency' => (string) $payment['currency'],
                        'reverted_next_billing_date' => $prevBillingDate !== '' ? $prevBillingDate : null,
                    ], JSON_UNESCAPED_UNICODE),
                ]
            );
        }
    });

    return true;
}

function handleSubscriptionSyncEvent(Database $db, string $eventType, array $stripeSub): bool
{
    $stripeSubId = trim((string) ($stripeSub['id'] ?? ''));
    $crmSubId = (int) ($stripeSub['metadata']['crm_subscription_id'] ?? 0);

    $sub = findSubscriptionForWebhook($db, $crmSubId, $stripeSubId);
    if (!$sub) {
        return false;
    }

    $stripeStatus = (string) ($stripeSub['status'] ?? '');
    $crmStatus = $eventType === 'customer.subscription.deleted'
        ? 'canceled'
        : match ($stripeStatus) {
            'trialing' => 'trial',
            'active' => 'active',
            'past_due', 'unpaid' => 'past_due',
            'paused' => 'paused',
            'canceled', 'incomplete_expired' => 'canceled',
            default => 'active',
        };

    $nextBillingDate = $sub['next_billing_date'];
    if (!empty($stripeSub['current_period_end'])) {
        $nextBillingDate = date('Y-m-d', (int) $stripeSub['current_period_end']);
    }

    $canceledAt = $sub['canceled_at'];
    if ($crmStatus === 'canceled') {
        if (empty($canceledAt)) {
            $canceledAt = !empty($stripeSub['canceled_at'])
                ? date('Y-m-d', (int) $stripeSub['canceled_at'])
                : date('Y-m-d');
        }
    } else {
        $canceledAt = null;
    }

    $db->transaction(static function (Database $db) use ($sub, $crmStatus, $nextBillingDate, $canceledAt, $stripeSubId, $eventType, $stripeStatus): void {
        $db->query(
            "UPDATE subscriptions
             SET status = ?,
                 next_billing_date = ?,
                 canceled_at = ?,
                 stripe_subscription_id = COALESCE(NULLIF(stripe_subscription_id, ''), ?)
             WHERE id = ?",
            [$crmStatus, $nextBillingDate, $canceledAt, $stripeSubId, (int) $sub['id']]
        );

        $db->insert(
            'INSERT INTO subscription_events (subscription_id, user_id, event_type, event_date, summary, details) VALUES (?, NULL, ?, ?, ?, ?)',
            [
                (int) $sub['id'],
                $eventType === 'customer.subscription.deleted' ? 'stripe_subscription_deleted' : 'stripe_subscription_updated',
                date('Y-m-d'),
                $eventType === 'customer.subscription.deleted'
                    ? 'Assinatura cancelada na Stripe.'
                    : 'Status da assinatura atualizado pela Stripe (' . $stripeStatus . ').',
                json_encode([
                    'stripe_subscription_id' => $stripeSubId,
                    'stripe_status' => $stripeStatus,
                    'crm_status' => $crmStatus,
                    'next_billing_date' => $nextBillingDate,
                    'canceled_at' => $canceledAt,
                ], JSON_UNESCAPED_UNICODE),
            ]
        );
    });

    return true;
}

function findSubscriptionForWebhook(Database $db, int $crmSubId, string $stripeSubId): ?array
{
    $sql = 'SELECT s.*, p.name AS product_name, p.billing_cycle, p.business_unit_id, p.category_id
            FROM subscriptions s
            INNER JOIN products p ON p.id = s.product_id
            WHERE ';

    if ($crmSubId > 0) {
        $sub = $db->fetch($sql . 's.id = ?', [$crmSubId]);
        if ($sub) {
            return $sub;
        }
    }

    if ($stripeSubId !== '') {
        return $db->fetch($sql . 's.stripe_subscription_id = ?', [$stripeSubId]);
    }

    return null;
}
