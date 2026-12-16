<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use RuntimeException;
use Throwable;

/**
 * Notificações detalhadas de pagamentos via Telegram Bot API (cURL puro).
 * Nenhum método de notificação lança exceção: falhas no Telegram nunca podem
 * quebrar o processamento de pagamentos/webhooks.
 */
final class TelegramService
{
    private const API_BASE = 'https://api.telegram.org/bot';

    private const DEFAULTS = [
        'telegram_enabled' => '0',
        'telegram_bot_token' => '',
        'telegram_chat_id' => '',
        'telegram_notify_success' => '1',
        'telegram_notify_failure' => '1',
        'telegram_notify_refund' => '1',
        'telegram_notify_subscription' => '1',
        'telegram_notify_other' => '1',
    ];

    public function __construct(private readonly Database $db)
    {
    }

    // ------------------------------------------------------------------
    // Configurações
    // ------------------------------------------------------------------

    public function getSettings(): array
    {
        $rows = $this->db->fetchAll("SELECT setting_key, setting_value FROM settings WHERE setting_key LIKE 'telegram_%'");
        $settings = self::DEFAULTS;
        foreach ($rows as $row) {
            $key = (string) ($row['setting_key'] ?? '');
            if (array_key_exists($key, $settings)) {
                $settings[$key] = (string) ($row['setting_value'] ?? '');
            }
        }

        return $settings;
    }

    public function saveSettings(array $input): void
    {
        $current = $this->getSettings();
        $updated = $current;

        foreach (['telegram_enabled', 'telegram_notify_success', 'telegram_notify_failure', 'telegram_notify_refund', 'telegram_notify_subscription', 'telegram_notify_other'] as $flag) {
            $updated[$flag] = isset($input[$flag]) && (string) $input[$flag] === '1' ? '1' : '0';
        }

        $token = trim((string) ($input['telegram_bot_token'] ?? ''));
        if ($token !== '' && !str_contains($token, '••••')) {
            if (!preg_match('/^\d{6,}:[A-Za-z0-9_-]{30,}$/', $token)) {
                throw new RuntimeException('Token do bot inválido. Use o formato fornecido pelo @BotFather (ex.: 123456789:AAxxxxxxxx...).');
            }
            $updated['telegram_bot_token'] = $token;
        }

        if (array_key_exists('telegram_chat_id', $input)) {
            $chatId = trim((string) $input['telegram_chat_id']);
            if ($chatId !== '' && !preg_match('/^(-?\d{5,20}|@[A-Za-z0-9_]{5,64})$/', $chatId)) {
                throw new RuntimeException('Chat ID inválido. Use o número do chat (ex.: 123456789 ou -1001234567890) ou @canal.');
            }
            $updated['telegram_chat_id'] = $chatId;
        }

        foreach ($updated as $key => $value) {
            $this->db->query(
                'INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)',
                [$key, $value]
            );
        }
    }

    public function setChatId(string $chatId): void
    {
        $this->db->query(
            "INSERT INTO settings (setting_key, setting_value) VALUES ('telegram_chat_id', ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)",
            [trim($chatId)]
        );
    }

    public function isConfigured(?array $settings = null): bool
    {
        $s = $settings ?? $this->getSettings();

        return $s['telegram_enabled'] === '1'
            && trim($s['telegram_bot_token']) !== ''
            && trim($s['telegram_chat_id']) !== '';
    }

    // ------------------------------------------------------------------
    // Bot API
    // ------------------------------------------------------------------

    /** Valida o token (getMe) e devolve os dados do bot. */
    public function testBot(): array
    {
        $me = $this->api('getMe', []);

        return [
            'id' => (int) ($me['id'] ?? 0),
            'username' => (string) ($me['username'] ?? ''),
            'name' => (string) ($me['first_name'] ?? ''),
        ];
    }

    /** Descobre o chat que enviou a mensagem mais recente ao bot (após /start). */
    public function detectChatId(): array
    {
        $updates = $this->api('getUpdates', ['limit' => 100, 'allowed_updates' => json_encode(['message', 'channel_post', 'my_chat_member'])]);
        $found = null;
        foreach (array_reverse((array) $updates) as $update) {
            $chat = $update['message']['chat']
                ?? $update['channel_post']['chat']
                ?? $update['my_chat_member']['chat']
                ?? null;
            if (is_array($chat) && isset($chat['id'])) {
                $found = $chat;
                break;
            }
        }
        if ($found === null) {
            throw new RuntimeException('Nenhuma conversa encontrada. Abra o seu bot no Telegram, envie /start (ou adicione-o ao grupo/canal e envie uma mensagem) e tente novamente.');
        }

        return [
            'id' => (string) $found['id'],
            'title' => (string) ($found['title'] ?? trim(($found['first_name'] ?? '') . ' ' . ($found['last_name'] ?? '')) ?: ($found['username'] ?? 'Chat')),
            'type' => (string) ($found['type'] ?? 'private'),
        ];
    }

    /** Envia (lança exceção em falha) — usado pelo botão de teste. */
    public function sendOrFail(string $html): void
    {
        $s = $this->getSettings();
        $token = trim($s['telegram_bot_token']);
        $chatId = trim($s['telegram_chat_id']);
        if ($token === '' || $chatId === '') {
            throw new RuntimeException('Informe o token do bot e o Chat ID antes de enviar.');
        }
        $this->api('sendMessage', [
            'chat_id' => $chatId,
            'text' => $html,
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => 'true',
        ], $token);
    }

    public function sendTest(): void
    {
        $this->sendOrFail($this->compose('🔔', 'Teste de notificação', [
            'Status' => 'Integração Telegram ativa ✅',
            'Sistema' => 'Nexo Gestão',
        ], null));
    }

    // ------------------------------------------------------------------
    // Notificações (nunca lançam)
    // ------------------------------------------------------------------

    /** @param string $category success|failure|refund|subscription|other */
    public function notify(string $category, string $html): bool
    {
        try {
            $s = $this->getSettings();
            if (!$this->isConfigured($s)) {
                return false;
            }
            if (($s['telegram_notify_' . $category] ?? '1') !== '1') {
                return false;
            }
            $this->api('sendMessage', [
                'chat_id' => trim($s['telegram_chat_id']),
                'text' => $html,
                'parse_mode' => 'HTML',
                'disable_web_page_preview' => 'true',
            ], trim($s['telegram_bot_token']));

            return true;
        } catch (Throwable $exception) {
            error_log('[Nexo Telegram] ' . $exception->getMessage());

            return false;
        }
    }

    /** Notificação para pagamentos lançados/alterados manualmente no CRM. */
    public function notifyCrmPayment(int $paymentId, string $origin = 'CRM'): void
    {
        try {
            if (!$this->isConfigured()) {
                return;
            }
            $p = $this->loadPayment('pay.id = ?', [$paymentId]);
            if (!$p) {
                return;
            }
            $status = (string) $p['status'];
            [$emoji, $title, $category] = match ($status) {
                'paid' => ['✅', 'Pagamento recebido', 'success'],
                'failed' => ['❌', 'Pagamento falhou', 'failure'],
                'refunded' => ['↩️', 'Pagamento estornado', 'refund'],
                default => ['🕒', 'Pagamento pendente', 'other'],
            };
            $lines = $this->paymentLines($p);
            $lines['Origem'] = $origin . ' (lançamento manual)';
            $this->notify($category, $this->compose($emoji, $title, $lines, null));
        } catch (Throwable $exception) {
            error_log('[Nexo Telegram] ' . $exception->getMessage());
        }
    }

    /** Converte um evento do Stripe em notificação detalhada. */
    public function notifyStripeEvent(array $event, StripeService $stripe): void
    {
        try {
            if (!$this->isConfigured()) {
                return;
            }
            $type = (string) ($event['type'] ?? '');
            $obj = is_array($event['data']['object'] ?? null) ? $event['data']['object'] : [];
            $live = (bool) ($event['livemode'] ?? false);
            $env = $live ? 'Produção' : 'Teste (Sandbox)';

            $built = match ($type) {
                'invoice.paid' => $this->buildInvoicePaid($obj),
                'checkout.session.completed' => $this->buildCheckoutCompleted($obj),
                'invoice.payment_failed' => $this->buildInvoiceFailed($obj, $stripe),
                'payment_intent.payment_failed' => $this->buildPaymentIntentFailed($obj),
                'invoice.payment_action_required' => $this->buildActionRequired($obj),
                'charge.refunded' => $this->buildRefunded($obj),
                'charge.dispute.created' => $this->buildDispute($obj),
                'customer.subscription.updated' => $this->buildSubscriptionUpdated($event, $obj),
                'customer.subscription.deleted' => $this->buildSubscriptionDeleted($obj),
                'checkout.session.expired' => $this->buildCheckoutExpired($obj),
                default => null,
            };
            if ($built === null) {
                return;
            }

            [$category, $emoji, $title, $lines] = $built;
            $this->notify($category, $this->compose($emoji, $title, $lines, $env, (string) ($event['id'] ?? '')));
        } catch (Throwable $exception) {
            error_log('[Nexo Telegram] evento ' . (string) ($event['type'] ?? '?') . ': ' . $exception->getMessage());
        }
    }

    // ------------------------------------------------------------------
    // Construtores de mensagem por evento
    // ------------------------------------------------------------------

    private function buildInvoicePaid(array $invoice): ?array
    {
        $invoiceId = (string) ($invoice['id'] ?? '');
        $p = $invoiceId !== ''
            ? $this->loadPayment("pay.stripe_invoice_id = ? AND pay.status = 'paid'", [$invoiceId])
            : null;

        $reason = (string) ($invoice['billing_reason'] ?? '');
        $title = match ($reason) {
            'subscription_create' => 'Nova assinatura paga',
            'subscription_cycle' => 'Renovação de assinatura paga',
            'subscription_update' => 'Ajuste de assinatura pago',
            default => 'Pagamento aprovado',
        };

        if ($p) {
            $lines = $this->paymentLines($p);
        } else {
            $cur = strtoupper((string) ($invoice['currency'] ?? 'BRL'));
            $lines = [
                'Cliente' => trim((string) ($invoice['customer_name'] ?? '') . ' ' . (string) ($invoice['customer_email'] ?? '')) ?: '—',
                'Valor' => $this->money(((int) ($invoice['amount_paid'] ?? 0)) / 100, $cur),
            ];
        }
        $lines['Fatura'] = $invoiceId ?: '—';

        return ['success', '✅', $title, $lines];
    }

    private function buildCheckoutCompleted(array $session): ?array
    {
        if ((string) ($session['mode'] ?? '') !== 'payment') {
            return null; // assinaturas são notificadas via invoice.paid
        }
        $crmPaymentId = (int) ($session['metadata']['crm_payment_id'] ?? 0);
        $p = $crmPaymentId > 0 ? $this->loadPayment('pay.id = ?', [$crmPaymentId]) : null;
        if ($p) {
            $lines = $this->paymentLines($p);
        } else {
            $cur = strtoupper((string) ($session['currency'] ?? 'BRL'));
            $lines = [
                'Cliente' => (string) ($session['customer_details']['name'] ?? $session['customer_details']['email'] ?? '—'),
                'Valor' => $this->money(((int) ($session['amount_total'] ?? 0)) / 100, $cur),
            ];
        }
        $lines['Checkout'] = (string) ($session['id'] ?? '—');

        return ['success', '✅', 'Cobrança única paga', $lines];
    }

    private function buildInvoiceFailed(array $invoice, StripeService $stripe): ?array
    {
        $sub = $this->findSubscription(
            (int) ($invoice['subscription_details']['metadata']['crm_subscription_id'] ?? $invoice['lines']['data'][0]['metadata']['crm_subscription_id'] ?? $invoice['metadata']['crm_subscription_id'] ?? 0),
            (string) ($invoice['subscription'] ?? '')
        );
        $cur = strtoupper((string) ($invoice['currency'] ?? ($sub['currency'] ?? 'BRL')));
        $lines = $this->subscriptionLines($sub);
        $lines['Valor da cobrança'] = $this->money(((int) ($invoice['amount_due'] ?? 0)) / 100, $cur);
        $lines['Tentativa'] = (string) ((int) ($invoice['attempt_count'] ?? 1)) . 'ª';
        $next = (int) ($invoice['next_payment_attempt'] ?? 0);
        $lines['Nova tentativa'] = $next > 0 ? $this->dt($next) : 'Nenhuma agendada (assinatura ficará em atraso)';

        $pi = trim((string) ($invoice['payment_intent'] ?? ''));
        if ($pi !== '') {
            try {
                $fail = $stripe->fetchPaymentFailureDetails($pi);
                if ($fail) {
                    $lines = array_merge($lines, $this->failureLines($fail));
                }
            } catch (Throwable) {
                // detalhes extras são opcionais
            }
        }
        $lines['Fatura'] = (string) ($invoice['id'] ?? '—');

        return ['failure', '❌', 'Falha no pagamento da assinatura', $lines];
    }

    private function buildPaymentIntentFailed(array $pi): ?array
    {
        if (!empty($pi['invoice'])) {
            return null; // já coberto por invoice.payment_failed
        }
        $crmPaymentId = (int) ($pi['metadata']['crm_payment_id'] ?? 0);
        $p = $crmPaymentId > 0 ? $this->loadPayment('pay.id = ?', [$crmPaymentId]) : null;
        $lines = $p ? $this->paymentLines($p) : [
            'Valor' => $this->money(((int) ($pi['amount'] ?? 0)) / 100, strtoupper((string) ($pi['currency'] ?? 'BRL'))),
        ];
        $lines = array_merge($lines, $this->failureLines($this->normalizeError($pi['last_payment_error'] ?? [])));
        $lines['Payment Intent'] = (string) ($pi['id'] ?? '—');

        return ['failure', '❌', 'Tentativa de pagamento falhou', $lines];
    }

    private function buildActionRequired(array $invoice): ?array
    {
        $sub = $this->findSubscription(
            (int) ($invoice['subscription_details']['metadata']['crm_subscription_id'] ?? $invoice['metadata']['crm_subscription_id'] ?? 0),
            (string) ($invoice['subscription'] ?? '')
        );
        $lines = $this->subscriptionLines($sub);
        $lines['Valor'] = $this->money(((int) ($invoice['amount_due'] ?? 0)) / 100, strtoupper((string) ($invoice['currency'] ?? 'BRL')));
        $lines['Situação'] = 'O cliente precisa autenticar o cartão (3D Secure) para concluir.';
        if (!empty($invoice['hosted_invoice_url'])) {
            $lines['Link da fatura'] = (string) $invoice['hosted_invoice_url'];
        }

        return ['failure', '🔐', 'Pagamento requer ação do cliente', $lines];
    }

    private function buildRefunded(array $charge): ?array
    {
        $chargeId = (string) ($charge['id'] ?? '');
        $p = $chargeId !== ''
            ? $this->loadPayment('pay.stripe_charge_id = ? ORDER BY pay.id ASC', [$chargeId])
            : null;
        $cur = strtoupper((string) ($charge['currency'] ?? 'BRL'));
        $lines = $p ? $this->paymentLines($p) : [];
        $lines['Valor estornado'] = $this->money(((int) ($charge['amount_refunded'] ?? 0)) / 100, $cur);
        $lines['Valor original'] = $this->money(((int) ($charge['amount'] ?? 0)) / 100, $cur);
        $lines['Cobrança'] = $chargeId ?: '—';

        return ['refund', '↩️', 'Estorno realizado', $lines];
    }

    private function buildDispute(array $dispute): ?array
    {
        $chargeId = (string) ($dispute['charge'] ?? '');
        $p = $chargeId !== '' ? $this->loadPayment('pay.stripe_charge_id = ? ORDER BY pay.id ASC', [$chargeId]) : null;
        $lines = $p ? $this->paymentLines($p) : [];
        $lines['Valor contestado'] = $this->money(((int) ($dispute['amount'] ?? 0)) / 100, strtoupper((string) ($dispute['currency'] ?? 'BRL')));
        $lines['Motivo'] = (string) ($dispute['reason'] ?? '—');
        $lines['Status'] = (string) ($dispute['status'] ?? '—');
        $due = (int) ($dispute['evidence_details']['due_by'] ?? 0);
        if ($due > 0) {
            $lines['Prazo para enviar evidências'] = $this->dt($due);
        }

        return ['other', '🚨', 'Contestação (chargeback) aberta', $lines];
    }

    private function buildSubscriptionUpdated(array $event, array $sub): ?array
    {
        $prev = is_array($event['data']['previous_attributes'] ?? null) ? $event['data']['previous_attributes'] : [];
        $status = (string) ($sub['status'] ?? '');
        $statusChanged = array_key_exists('status', $prev) && in_array($status, ['past_due', 'unpaid', 'canceled', 'paused', 'incomplete_expired'], true);
        $cancelFlagged = array_key_exists('cancel_at_period_end', $prev) && !empty($sub['cancel_at_period_end']);
        if (!$statusChanged && !$cancelFlagged) {
            return null;
        }

        $crm = $this->findSubscription((int) ($sub['metadata']['crm_subscription_id'] ?? 0), (string) ($sub['id'] ?? ''));
        $lines = $this->subscriptionLines($crm);
        if ($statusChanged) {
            $lines['Status Stripe'] = (string) ($prev['status'] ?? '?') . ' → ' . $status;
        }
        if ($cancelFlagged) {
            $end = (int) ($sub['current_period_end'] ?? 0);
            $lines['Situação'] = 'Cancelamento agendado' . ($end > 0 ? ' para ' . $this->dt($end) : '');
        }

        return ['subscription', '⚠️', 'Assinatura alterada', $lines];
    }

    private function buildSubscriptionDeleted(array $sub): ?array
    {
        $crm = $this->findSubscription((int) ($sub['metadata']['crm_subscription_id'] ?? 0), (string) ($sub['id'] ?? ''));
        $lines = $this->subscriptionLines($crm);
        $reason = (string) ($sub['cancellation_details']['reason'] ?? '');
        if ($reason !== '') {
            $lines['Motivo'] = $reason;
        }
        $lines['Stripe'] = (string) ($sub['id'] ?? '—');

        return ['subscription', '🚫', 'Assinatura cancelada', $lines];
    }

    private function buildCheckoutExpired(array $session): ?array
    {
        $crmPaymentId = (int) ($session['metadata']['crm_payment_id'] ?? 0);
        $crmSubId = (int) ($session['client_reference_id'] ?? $session['metadata']['crm_subscription_id'] ?? 0);
        if ($crmPaymentId > 0) {
            $p = $this->loadPayment('pay.id = ?', [$crmPaymentId]);
            $lines = $p ? $this->paymentLines($p) : [];
        } else {
            $lines = $this->subscriptionLines($this->findSubscription($crmSubId, ''));
        }
        $lines['Situação'] = 'O link de checkout expirou sem pagamento.';

        return ['other', '⌛', 'Checkout expirado', $lines];
    }

    // ------------------------------------------------------------------
    // Consultas e formatação
    // ------------------------------------------------------------------

    private function loadPayment(string $where, array $params): ?array
    {
        $row = $this->db->fetch(
            "SELECT pay.*, c.name client_name, c.company client_company, c.email client_email,
                    s.next_billing_date sub_next_billing, s.id sub_id, pr.name product_name, pr.billing_cycle,
                    bu.name bu_name
             FROM payments pay
             JOIN clients c ON c.id = pay.client_id
             LEFT JOIN subscriptions s ON s.id = pay.subscription_id
             LEFT JOIN products pr ON pr.id = s.product_id
             LEFT JOIN business_units bu ON bu.id = pay.business_unit_id
             WHERE {$where}
             " . (str_contains($where, 'ORDER BY') ? '' : 'ORDER BY pay.id DESC') . ' LIMIT 1',
            $params
        );

        return $row ?: null;
    }

    private function findSubscription(int $crmSubId, string $stripeSubId): ?array
    {
        $sql = 'SELECT s.*, c.name client_name, c.company client_company, c.email client_email,
                       pr.name product_name, pr.billing_cycle, bu.name bu_name
                FROM subscriptions s
                JOIN clients c ON c.id = s.client_id
                JOIN products pr ON pr.id = s.product_id
                LEFT JOIN business_units bu ON bu.id = pr.business_unit_id
                WHERE ';
        if ($crmSubId > 0) {
            $row = $this->db->fetch($sql . 's.id = ?', [$crmSubId]);
            if ($row) {
                return $row;
            }
        }
        if ($stripeSubId !== '') {
            $row = $this->db->fetch($sql . 's.stripe_subscription_id = ?', [$stripeSubId]);
            if ($row) {
                return $row;
            }
        }

        return null;
    }

    private function paymentLines(array $p): array
    {
        $cur = strtoupper((string) $p['currency']);
        $lines = [
            'Cliente' => $this->clientLabel($p),
        ];
        if (!empty($p['product_name'])) {
            $lines['Produto'] = (string) $p['product_name'] . (!empty($p['billing_cycle']) ? ' · ' . $this->cycleLabel((string) $p['billing_cycle']) : '');
        } elseif (!empty($p['description'])) {
            $lines['Produto'] = (string) $p['description'];
        }
        $lines['Valor cobrado'] = $this->money((float) $p['amount'], $cur);
        if ((float) ($p['fee_amount'] ?? 0) > 0) {
            $lines['Taxa da plataforma'] = $this->money((float) $p['fee_amount'], $cur) . ($cur !== 'BRL' ? ' (' . $this->money((float) ($p['fee_brl'] ?? 0), 'BRL') . ')' : '');
        }
        if ((float) ($p['net_brl'] ?? 0) > 0) {
            $lines['Líquido em BRL'] = $this->money((float) $p['net_brl'], 'BRL');
        }
        if ($cur === 'USD' && (float) ($p['exchange_rate'] ?? 0) > 0) {
            $lines['Cotação USD→BRL'] = 'R$ ' . number_format((float) $p['exchange_rate'], 4, ',', '.');
        }
        $lines['Forma de pagamento'] = trim((string) ($p['payment_method'] ?? '')) ?: '—';
        if (!empty($p['bu_name'])) {
            $lines['Negócio'] = (string) $p['bu_name'];
        }
        $next = (string) ($p['sub_next_billing'] ?? '');
        if ($next !== '') {
            $lines['Próxima cobrança'] = $this->dateBr($next);
        }
        if (!empty($p['renewal_end_date']) && empty($next)) {
            $lines['Coberto até'] = $this->dateBr((string) $p['renewal_end_date']);
        }
        $lines['Pagamento no CRM'] = '#' . (int) $p['id'] . ' · ' . $this->statusLabel((string) $p['status']);

        return $lines;
    }

    private function subscriptionLines(?array $s): array
    {
        if (!$s) {
            return ['Cliente' => 'Não identificado no CRM'];
        }
        $cur = strtoupper((string) ($s['currency'] ?? 'BRL'));
        $net = max(0.0, ((float) $s['unit_price'] * (int) $s['quantity']) - (float) $s['discount']);
        $lines = [
            'Cliente' => $this->clientLabel($s),
            'Produto' => (string) ($s['product_name'] ?? '—') . (!empty($s['billing_cycle']) ? ' · ' . $this->cycleLabel((string) $s['billing_cycle']) : ''),
            'Valor do plano' => $this->money($net, $cur),
        ];
        if (!empty($s['next_billing_date'])) {
            $lines['Vencimento atual'] = $this->dateBr((string) $s['next_billing_date']);
        }
        if (!empty($s['bu_name'])) {
            $lines['Negócio'] = (string) $s['bu_name'];
        }
        $lines['Assinatura no CRM'] = '#' . (int) $s['id'];

        return $lines;
    }

    private function failureLines(array $f): array
    {
        $lines = [];
        $msg = trim((string) ($f['message'] ?? ''));
        if ($msg !== '') {
            $lines['Motivo'] = $msg;
        }
        $decline = trim((string) ($f['decline_code'] ?? ''));
        $code = trim((string) ($f['code'] ?? ''));
        if ($decline !== '' || $code !== '') {
            $lines['Código'] = trim($code . ($decline !== '' ? ' / ' . $decline : ''), ' /');
        }
        $brand = trim((string) ($f['brand'] ?? ''));
        $last4 = trim((string) ($f['last4'] ?? ''));
        if ($brand !== '' || $last4 !== '') {
            $lines['Cartão'] = strtoupper($brand) . ($last4 !== '' ? ' •••• ' . $last4 : '');
        }

        return $lines;
    }

    private function normalizeError(mixed $err): array
    {
        if (!is_array($err)) {
            return [];
        }

        return [
            'message' => (string) ($err['message'] ?? ''),
            'code' => (string) ($err['code'] ?? ''),
            'decline_code' => (string) ($err['decline_code'] ?? ''),
            'brand' => (string) ($err['payment_method']['card']['brand'] ?? ''),
            'last4' => (string) ($err['payment_method']['card']['last4'] ?? ''),
        ];
    }

    private function clientLabel(array $row): string
    {
        $name = trim((string) ($row['client_name'] ?? ''));
        $company = trim((string) ($row['client_company'] ?? ''));
        $email = trim((string) ($row['client_email'] ?? ''));
        $label = $name !== '' ? $name : ($company !== '' ? $company : '—');
        if ($company !== '' && $company !== $name) {
            $label .= ' (' . $company . ')';
        }
        if ($email !== '') {
            $label .= ' · ' . $email;
        }

        return $label;
    }

    private function cycleLabel(string $cycle): string
    {
        return match ($cycle) {
            'monthly' => 'Mensal',
            'quarterly' => 'Trimestral',
            'semiannual' => 'Semestral',
            'annual' => 'Anual',
            default => $cycle,
        };
    }

    private function statusLabel(string $status): string
    {
        return ['paid' => 'Pago', 'pending' => 'Pendente', 'failed' => 'Falhou', 'refunded' => 'Estornado'][$status] ?? $status;
    }

    private function money(float $value, string $currency): string
    {
        return ($currency === 'USD' ? 'US$ ' : 'R$ ') . number_format($value, 2, ',', '.');
    }

    private function dateBr(string $date): string
    {
        $ts = strtotime($date);

        return $ts ? date('d/m/Y', $ts) : $date;
    }

    private function dt(int $timestamp): string
    {
        return (new \DateTimeImmutable('@' . $timestamp))
            ->setTimezone(new \DateTimeZone('America/Sao_Paulo'))
            ->format('d/m/Y H:i');
    }

    private function esc(string $text): string
    {
        return htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function compose(string $emoji, string $title, array $lines, ?string $env, string $ref = ''): string
    {
        $out = $emoji . ' <b>' . $this->esc($title) . '</b>';
        if ($env !== null) {
            $out .= "\n<i>Ambiente: " . $this->esc($env) . '</i>';
        }
        $out .= "\n";
        foreach ($lines as $label => $value) {
            $out .= "\n<b>" . $this->esc((string) $label) . ':</b> ' . $this->esc((string) $value);
        }
        $out .= "\n\n🕒 " . (new \DateTimeImmutable('now', new \DateTimeZone('America/Sao_Paulo')))->format('d/m/Y H:i:s');
        if ($ref !== '') {
            $out .= "\n<code>" . $this->esc($ref) . '</code>';
        }

        return mb_substr($out, 0, 4000);
    }

    // ------------------------------------------------------------------
    // HTTP
    // ------------------------------------------------------------------

    private function api(string $method, array $params, ?string $token = null): mixed
    {
        $token ??= trim($this->getSettings()['telegram_bot_token']);
        if ($token === '') {
            throw new RuntimeException('Token do bot do Telegram não configurado.');
        }

        $curl = curl_init(self::API_BASE . $token . '/' . $method);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($params, '', '&', PHP_QUERY_RFC3986),
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
        ]);
        $body = curl_exec($curl);
        $error = curl_error($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);

        if ($body === false) {
            throw new RuntimeException('Não foi possível conectar ao Telegram: ' . ($error ?: 'erro de rede.'));
        }
        $decoded = json_decode((string) $body, true);
        if (!is_array($decoded) || empty($decoded['ok'])) {
            $desc = is_array($decoded) ? (string) ($decoded['description'] ?? '') : '';
            throw new RuntimeException('Telegram recusou a solicitação (HTTP ' . $status . ')' . ($desc !== '' ? ': ' . $desc : '.'));
        }

        return $decoded['result'] ?? [];
    }
}
