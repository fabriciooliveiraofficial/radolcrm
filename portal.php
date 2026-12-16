<?php

declare(strict_types=1);

use App\Core\Csrf;
use App\Services\StripeService;

require __DIR__ . '/app/bootstrap.php';

header('Content-Type: text/html; charset=UTF-8');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');

$ptToken = trim((string) ($_POST['pt'] ?? $_GET['pt'] ?? ''));
$subToken = trim((string) ($_POST['token'] ?? $_GET['token'] ?? ''));
$isOneOff = $ptToken !== '';
$token = $isOneOff ? $ptToken : $subToken;

$renderNotFound = static function (): never {
    http_response_code(404);
    ?><!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>Portal de Pagamento</title>
    <style>
        :root { color-scheme: dark; }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            min-height: 100vh;
            display: grid;
            place-items: center;
            padding: 24px;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Inter, sans-serif;
            background: radial-gradient(circle at top, #122429 0%, #090d11 65%);
            color: #e5eef0;
        }
        .card {
            width: 100%;
            max-width: 440px;
            background: rgba(17, 24, 31, 0.92);
            border: 1px solid rgba(148, 163, 184, 0.16);
            border-radius: 18px;
            padding: 32px 28px;
            text-align: center;
            box-shadow: 0 24px 60px rgba(0, 0, 0, 0.45);
        }
        .icon {
            width: 48px;
            height: 48px;
            margin: 0 auto 16px;
            border-radius: 12px;
            display: grid;
            place-items: center;
            background: rgba(239, 68, 68, 0.14);
            color: #f87171;
            font-size: 22px;
        }
        h1 { margin: 0 0 8px; font-size: 20px; font-weight: 700; color: #f8fafc; }
        p { margin: 0; font-size: 14px; line-height: 1.55; color: #94a3b8; }
    </style>
</head>
<body>
    <main class="card">
        <div class="icon" aria-hidden="true">!</div>
        <h1>Link inválido ou indisponível</h1>
        <p>Este link de pagamento não é válido, expirou ou foi revogado. Solicite um novo link ao responsável pela cobrança.</p>
    </main>
</body>
</html>
<?php
    exit;
};

if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
    $renderNotFound();
}

$sub = null;
$oneOffPayment = null;

if ($isOneOff) {
    $oneOffPayment = $db->fetch(
        'SELECT p.id, p.client_id, p.description, p.base_amount, p.amount, p.currency,
                p.stripe_fee_passthrough, p.status, p.due_date, p.payment_date, p.payment_method, p.portal_token,
                c.name AS client_name, c.company AS client_company
         FROM payments p
         INNER JOIN clients c ON c.id = p.client_id
         WHERE p.portal_token = ? AND c.deleted_at IS NULL
         LIMIT 1',
        [$token]
    );
    if (!$oneOffPayment) {
        $renderNotFound();
    }
} else {
    $sub = $db->fetch(
        'SELECT s.id, s.client_id, s.product_id, s.quantity, s.currency, s.unit_price, s.discount,
                s.stripe_fee_passthrough, s.status, s.start_date, s.next_billing_date, s.canceled_at,
                s.stripe_subscription_id, s.stripe_checkout_session_id, s.portal_token,
                c.name AS client_name, c.company AS client_company, c.stripe_customer_id,
                p.name AS product_name, p.billing_cycle
         FROM subscriptions s
         INNER JOIN clients c ON c.id = s.client_id
         INNER JOIN products p ON p.id = s.product_id
         WHERE s.portal_token = ? AND c.deleted_at IS NULL
         LIMIT 1',
        [$token]
    );
    if (!$sub) {
        $renderNotFound();
    }
}

$stripeService = new StripeService($db);

$appUrl = rtrim((string) ($GLOBALS['config']['app']['url'] ?? ''), '/');
if ($appUrl === '') {
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $basePath = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/portal.php'))), '/');
    $appUrl = $scheme . '://' . $host . ($basePath !== '' && $basePath !== '.' ? $basePath : '');
}
$portalUrl = $appUrl . '/portal.php?' . ($isOneOff ? 'pt=' : 'token=') . urlencode($token);

$portalError = null;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $csrfToken = $_POST['_token'] ?? $_POST['_csrf'] ?? null;
    if (!Csrf::validate(is_string($csrfToken) ? $csrfToken : null)) {
        http_response_code(419);
        $portalError = 'Sessão expirada. Atualize a página e tente novamente.';
    } else {
        $action = trim((string) ($_POST['action'] ?? ''));
        try {
            if ($isOneOff && $action === 'start_oneoff_checkout') {
                if ((string) ($oneOffPayment['status'] ?? '') !== 'pending') {
                    throw new RuntimeException('Esta cobrança não está mais pendente de pagamento.');
                }
                $session = $stripeService->createOneOffCheckout((int) $oneOffPayment['id'], $appUrl, $portalUrl);
                if (empty($session['url'])) {
                    throw new RuntimeException('Não foi possível iniciar o checkout no momento.');
                }
                redirect((string) $session['url']);
            } elseif (!$isOneOff && $action === 'start_checkout') {
                $session = $stripeService->createSubscriptionCheckout((int) $sub['id'], $appUrl, $portalUrl);
                if (empty($session['url'])) {
                    throw new RuntimeException('Não foi possível iniciar o checkout no momento.');
                }
                redirect((string) $session['url']);
            } elseif (!$isOneOff && $action === 'open_billing_portal') {
                if (empty($sub['stripe_customer_id'])) {
                    throw new RuntimeException('Portal de faturamento ainda não disponível para esta assinatura.');
                }
                $portal = $stripeService->createBillingPortalSession((int) $sub['client_id'], $portalUrl);
                if (empty($portal['url'])) {
                    throw new RuntimeException('Não foi possível abrir o portal de faturamento.');
                }
                redirect((string) $portal['url']);
            }
        } catch (Throwable $exception) {
            $portalError = $exception->getMessage();
        }
    }
}

$companyName = trim((string) ($db->value("SELECT setting_value FROM settings WHERE setting_key = 'company_name'") ?: ''));
if ($companyName === '') {
    $companyName = (string) ($GLOBALS['config']['app']['name'] ?? 'Portal de Pagamento');
}

$record = $isOneOff ? $oneOffPayment : $sub;
$clientDisplayName = trim((string) ($record['client_company'] ?? '')) !== ''
    ? trim((string) ($record['client_company'] ?? '')) . ' (' . trim((string) ($record['client_name'] ?? '')) . ')'
    : trim((string) ($record['client_name'] ?? ''));

$todayDate = date('Y-m-d');
$isOverdue = false;
$subDueDate = '';
$projectedNextBilling = null;
$currency = strtoupper((string) ($record['currency'] ?? 'BRL')) === 'USD' ? 'USD' : 'BRL';
if ($isOneOff) {
    $netAmount = max(0.0, (float) ($oneOffPayment['base_amount'] ?? $oneOffPayment['amount'] ?? 0));
    $override = $oneOffPayment['stripe_fee_passthrough'] === null ? null : ((int) $oneOffPayment['stripe_fee_passthrough'] === 1);
    $feeCalc = $stripeService->calculateFeePassthrough($netAmount, $currency, $override);
    $payments = [];
    $status = (string) ($oneOffPayment['status'] ?? 'pending');
    $canCheckout = $status === 'pending' && $netAmount > 0;
    $hasBillingPortal = false;
    $productTitle = trim((string) ($oneOffPayment['description'] ?? '')) ?: 'Cobrança Única';
} else {
    $quantity = max(1, (int) ($sub['quantity'] ?? 1));
    $unitPrice = (float) ($sub['unit_price'] ?? 0);
    $discount = max(0.0, (float) ($sub['discount'] ?? 0));
    $netAmount = max(0.0, ($unitPrice * $quantity) - $discount);
    $override = $sub['stripe_fee_passthrough'] === null ? null : ((int) $sub['stripe_fee_passthrough'] === 1);
    $feeCalc = $stripeService->calculateFeePassthrough($netAmount, $currency, $override);

    $payments = $db->fetchAll(
        'SELECT id, amount, currency, status, payment_date, due_date, payment_method
         FROM payments
         WHERE subscription_id = ?
         ORDER BY COALESCE(payment_date, due_date, DATE(created_at)) DESC, id DESC
         LIMIT 5',
        [(int) $sub['id']]
    );

    $status = (string) ($sub['status'] ?? 'active');
    $subDueDate = trim((string) ($sub['next_billing_date'] ?? ''));
    $isOverdue = $status !== 'canceled' && $subDueDate !== '' && $subDueDate < $todayDate;
    if ($isOverdue) {
        $cycleMonths = match ((string) ($sub['billing_cycle'] ?? 'monthly')) {
            'quarterly' => 3,
            'semiannual' => 6,
            'annual' => 12,
            default => 1,
        };
        $anchorDt = new DateTimeImmutable($todayDate);
        $anchorDay = (int) $anchorDt->format('d');
        $targetMonth = $anchorDt->modify('first day of this month')->modify('+' . $cycleMonths . ' months');
        $lastDay = (int) $targetMonth->format('t');
        $projectedNextBilling = $targetMonth->setDate(
            (int) $targetMonth->format('Y'),
            (int) $targetMonth->format('m'),
            min($anchorDay, $lastDay)
        )->format('Y-m-d');
    }
    $canCheckout = empty($sub['stripe_subscription_id']) && $status !== 'canceled' && $netAmount > 0;
    $hasBillingPortal = !empty($sub['stripe_customer_id']);
    $productTitle = (string) ($sub['product_name'] ?? 'Assinatura') . ($quantity > 1 ? ' (x' . $quantity . ')' : '');
}

$stripeBanner = match ((string) ($_GET['stripe'] ?? '')) {
    'success' => [
        'type' => 'success',
        'title' => 'Pagamento processado',
        'message' => 'Seu checkout na Stripe foi concluído. Caso o status ainda esteja sendo sincronizado, ele será atualizado automaticamente em instantes.',
    ],
    'cancel' => [
        'type' => 'warning',
        'title' => 'Checkout cancelado',
        'message' => 'Nenhuma cobrança foi realizada. Você pode iniciar o pagamento novamente abaixo quando desejar.',
    ],
    default => null,
};
?><!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title><?= h($productTitle) ?> · <?= h($companyName) ?></title>
    <style>
        :root {
            color-scheme: dark;
            --bg: #080c10;
            --surface: #101720;
            --surface-2: #151f2b;
            --border: rgba(148, 163, 184, 0.16);
            --text: #f1f5f9;
            --muted: #94a3b8;
            --accent: #10b981;
            --accent-hover: #059669;
            --warning: #f59e0b;
            --danger: #ef4444;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            min-height: 100vh;
            padding: 32px 16px 48px;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Inter, sans-serif;
            background: radial-gradient(circle at top center, #112627 0%, var(--bg) 60%);
            color: var(--text);
            line-height: 1.5;
        }
        .container {
            max-width: 720px;
            margin: 0 auto;
            display: grid;
            gap: 18px;
        }
        .header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            flex-wrap: wrap;
        }
        .brand {
            display: flex;
            align-items: center;
            gap: 12px;
        }
        .brand-mark {
            width: 40px;
            height: 40px;
            border-radius: 12px;
            display: grid;
            place-items: center;
            background: linear-gradient(135deg, #10b981, #0d9488);
            color: #052e2b;
            font-weight: 800;
            font-size: 18px;
        }
        .brand-title { font-size: 16px; font-weight: 700; color: var(--text); }
        .brand-sub { font-size: 12px; color: var(--muted); }
        .badge {
            display: inline-flex;
            align-items: center;
            padding: 4px 11px;
            border-radius: 999px;
            font-size: 12px;
            font-weight: 600;
            border: 1px solid transparent;
        }
        .badge.success { background: rgba(16, 185, 129, 0.14); color: #34d399; border-color: rgba(16, 185, 129, 0.3); }
        .badge.warning { background: rgba(245, 158, 11, 0.14); color: #fbbf24; border-color: rgba(245, 158, 11, 0.3); }
        .badge.danger { background: rgba(239, 68, 68, 0.14); color: #f87171; border-color: rgba(239, 68, 68, 0.3); }
        .badge.muted { background: rgba(148, 163, 184, 0.14); color: #cbd5e1; border-color: rgba(148, 163, 184, 0.25); }
        .banner {
            padding: 14px 18px;
            border-radius: 14px;
            border: 1px solid var(--border);
            font-size: 14px;
        }
        .banner strong { display: block; margin-bottom: 2px; }
        .banner.success { background: rgba(16, 185, 129, 0.12); border-color: rgba(16, 185, 129, 0.35); color: #a7f3d0; }
        .banner.warning { background: rgba(245, 158, 11, 0.12); border-color: rgba(245, 158, 11, 0.35); color: #fde68a; }
        .banner.danger { background: rgba(239, 68, 68, 0.12); border-color: rgba(239, 68, 68, 0.35); color: #fecaca; }
        .card {
            background: rgba(16, 23, 32, 0.92);
            border: 1px solid var(--border);
            border-radius: 18px;
            padding: 24px;
            box-shadow: 0 20px 50px rgba(0, 0, 0, 0.35);
        }
        .card-title {
            margin: 0 0 4px;
            font-size: 22px;
            font-weight: 700;
            letter-spacing: -0.01em;
        }
        .card-sub { margin: 0 0 20px; font-size: 14px; color: var(--muted); }
        .meta-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(170px, 1fr));
            gap: 12px;
            margin-bottom: 20px;
        }
        .meta-box {
            background: var(--surface-2);
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 12px 14px;
        }
        .meta-label { font-size: 11.5px; text-transform: uppercase; letter-spacing: 0.04em; color: var(--muted); margin-bottom: 4px; }
        .meta-value { font-size: 15px; font-weight: 600; color: var(--text); }
        .breakdown {
            border-top: 1px solid var(--border);
            padding-top: 16px;
            display: grid;
            gap: 8px;
            margin-bottom: 22px;
        }
        .breakdown-row {
            display: flex;
            justify-content: space-between;
            font-size: 14px;
            color: var(--muted);
        }
        .breakdown-row.total {
            padding-top: 8px;
            border-top: 1px dashed var(--border);
            font-size: 17px;
            font-weight: 700;
            color: var(--text);
        }
        .actions {
            display: flex;
            flex-wrap: wrap;
            gap: 12px;
        }
        .btn {
            appearance: none;
            border: 1px solid transparent;
            border-radius: 12px;
            padding: 12px 20px;
            font-size: 14px;
            font-weight: 600;
            cursor: pointer;
            transition: background 0.15s ease, border-color 0.15s ease, transform 0.1s ease;
        }
        .btn:active { transform: translateY(1px); }
        .btn-primary {
            background: var(--accent);
            color: #052e2b;
        }
        .btn-primary:hover { background: var(--accent-hover); color: #ecfdf5; }
        .btn-secondary {
            background: var(--surface-2);
            color: var(--text);
            border-color: var(--border);
        }
        .btn-secondary:hover { border-color: rgba(148, 163, 184, 0.4); }
        .section-heading {
            margin: 0 0 14px;
            font-size: 15px;
            font-weight: 700;
            color: var(--text);
        }
        table {
            width: 100%;
            border-collapse: collapse;
            font-size: 13.5px;
        }
        th, td {
            padding: 10px 8px;
            text-align: left;
            border-bottom: 1px solid var(--border);
        }
        th { color: var(--muted); font-weight: 600; font-size: 12px; text-transform: uppercase; letter-spacing: 0.03em; }
        tr:last-child td { border-bottom: none; }
        .empty { margin: 0; font-size: 13.5px; color: var(--muted); }
        .footer {
            text-align: center;
            font-size: 12px;
            color: var(--muted);
        }
    </style>
</head>
<body>
    <div class="container">
        <header class="header">
            <div class="brand">
                <div class="brand-mark" aria-hidden="true"><?= h(mb_strtoupper(mb_substr($companyName, 0, 1))) ?></div>
                <div>
                    <div class="brand-title"><?= h($companyName) ?></div>
                    <div class="brand-sub"><?= $isOneOff ? 'Portal de Pagamento' : 'Portal de Pagamento da Assinatura' ?></div>
                </div>
            </div>
            <?php if (!$isOneOff && $isOverdue): ?>
                <span class="badge danger">Vencida</span>
            <?php else: ?>
                <span class="badge <?= h(status_class($status)) ?>"><?= h(status_label($status)) ?></span>
            <?php endif; ?>
        </header>

        <?php if ($stripeBanner): ?>
            <div class="banner <?= h($stripeBanner['type']) ?>" role="status">
                <strong><?= h($stripeBanner['title']) ?></strong>
                <?= h($stripeBanner['message']) ?>
            </div>
        <?php elseif (!$isOneOff && $isOverdue): ?>
            <div class="banner warning" role="status">
                <strong>Assinatura vencida em <?= h(date_br($subDueDate)) ?></strong>
                Realizando o pagamento hoje (<b><?= h(date_br($todayDate)) ?></b>), sua assinatura será renovada a partir da data atual e a próxima cobrança será em <b><?= h(date_br($projectedNextBilling)) ?></b>.
            </div>
        <?php endif; ?>

        <?php if ($portalError !== null): ?>
            <div class="banner danger" role="alert">
                <strong>Não foi possível concluir a ação</strong>
                <?= h($portalError) ?>
            </div>
        <?php endif; ?>

        <section class="card">
            <h1 class="card-title"><?= h($productTitle) ?></h1>
            <p class="card-sub">Cliente: <?= h($clientDisplayName) ?></p>

            <div class="meta-grid">
                <?php if ($isOneOff): ?>
                    <div class="meta-box">
                        <div class="meta-label">Tipo</div>
                        <div class="meta-value">Pagamento Único</div>
                    </div>
                    <div class="meta-box">
                        <div class="meta-label">Moeda</div>
                        <div class="meta-value"><?= h($currency) ?></div>
                    </div>
                    <div class="meta-box">
                        <div class="meta-label"><?= $status === 'paid' && !empty($oneOffPayment['payment_date']) ? 'Pago em' : 'Vencimento' ?></div>
                        <div class="meta-value"><?= h(date_br($status === 'paid' && !empty($oneOffPayment['payment_date']) ? $oneOffPayment['payment_date'] : ($oneOffPayment['due_date'] ?? null))) ?></div>
                    </div>
                <?php else: ?>
                    <div class="meta-box">
                        <div class="meta-label">Ciclo</div>
                        <div class="meta-value"><?= h(cycle_label((string) ($sub['billing_cycle'] ?? 'monthly'))) ?></div>
                    </div>
                    <div class="meta-box">
                        <div class="meta-label">Moeda</div>
                        <div class="meta-value"><?= h($currency) ?></div>
                    </div>
                    <?php if ($isOverdue): ?>
                        <div class="meta-box">
                            <div class="meta-label">Data Atual</div>
                            <div class="meta-value"><?= h(date_br($todayDate)) ?></div>
                        </div>
                        <div class="meta-box">
                            <div class="meta-label">Próxima Cobrança (Pagando Hoje)</div>
                            <div class="meta-value" style="color: var(--accent);"><?= h(date_br($projectedNextBilling)) ?></div>
                        </div>
                    <?php else: ?>
                        <div class="meta-box">
                            <div class="meta-label">Próxima Cobrança</div>
                            <div class="meta-value"><?= h(date_br($sub['next_billing_date'] ?? null)) ?></div>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>
            </div>

            <div class="breakdown">
                <div class="breakdown-row">
                    <span><?= $isOneOff ? 'Valor do produto / serviço' : 'Valor do plano' ?></span>
                    <span><?= h(money($feeCalc['net_amount'], $currency)) ?></span>
                </div>
                <?php if ($feeCalc['enabled'] && $feeCalc['fee_amount'] > 0): ?>
                    <div class="breakdown-row">
                        <span>Taxa de processamento Stripe</span>
                        <span><?= h(money($feeCalc['fee_amount'], $currency)) ?></span>
                    </div>
                <?php endif; ?>
                <div class="breakdown-row total">
                    <span>Total da cobrança</span>
                    <span><?= h(money($feeCalc['gross_amount'], $currency)) ?></span>
                </div>
            </div>

            <div class="actions">
                <?php if ($canCheckout): ?>
                    <form method="post" action="portal.php">
                        <?= csrf_field() ?>
                        <?php if ($isOneOff): ?>
                            <input type="hidden" name="pt" value="<?= h($token) ?>">
                            <input type="hidden" name="action" value="start_oneoff_checkout">
                            <button type="submit" class="btn btn-primary">Pagar Agora</button>
                        <?php else: ?>
                            <input type="hidden" name="token" value="<?= h($token) ?>">
                            <input type="hidden" name="action" value="start_checkout">
                            <button type="submit" class="btn btn-primary">
                                <?= empty($sub['stripe_subscription_id']) ? 'Assinar/Pagar' : 'Gerar Novo Checkout Stripe' ?>
                            </button>
                        <?php endif; ?>
                    </form>
                <?php endif; ?>

                <?php if ($hasBillingPortal): ?>
                    <form method="post" action="portal.php">
                        <?= csrf_field() ?>
                        <input type="hidden" name="token" value="<?= h($token) ?>">
                        <input type="hidden" name="action" value="open_billing_portal">
                        <button type="submit" class="btn btn-secondary">Gerenciar Cartão e Faturas</button>
                    </form>
                <?php endif; ?>
            </div>
        </section>

        <?php if (!$isOneOff): ?>
        <section class="card">
            <h2 class="section-heading">Últimos Pagamentos</h2>
            <?php if ($payments): ?>
                <table>
                    <thead>
                        <tr>
                            <th>Data</th>
                            <th>Método</th>
                            <th>Valor</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($payments as $payment): ?>
                            <?php $pCurrency = (string) ($payment['currency'] ?? $currency); ?>
                            <tr>
                                <td><?= h(date_br($payment['payment_date'] ?: ($payment['due_date'] ?? null))) ?></td>
                                <td><?= h($payment['payment_method'] ?: '—') ?></td>
                                <td><?= h(money($payment['amount'] ?? 0, $pCurrency)) ?></td>
                                <td><span class="badge <?= h(status_class((string) ($payment['status'] ?? 'pending'))) ?>"><?= h(status_label((string) ($payment['status'] ?? 'pending'))) ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php else: ?>
                <p class="empty">Nenhum pagamento registrado para esta assinatura até o momento.</p>
            <?php endif; ?>
        </section>
        <?php endif; ?>

        <footer class="footer">
            Ambiente seguro · Pagamentos processados via Stripe
        </footer>
    </div>
</body>
</html>
