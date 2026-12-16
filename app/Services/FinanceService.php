<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use DateTimeImmutable;

final class FinanceService
{
    public function __construct(private readonly Database $db)
    {
    }

    public function getCardReset(string $cardKey, ?int $businessUnitId = null): ?array
    {
        $key = 'dashboard_reset_' . $cardKey;
        if ($businessUnitId) {
            $buVal = $this->db->value("SELECT setting_value FROM settings WHERE setting_key = ?", [$key . '_bu_' . $businessUnitId]);
            if ($buVal) {
                $decoded = json_decode((string)$buVal, true);
                if (is_array($decoded) && !empty($decoded['date'])) {
                    return $decoded;
                }
            }
        }
        $val = $this->db->value("SELECT setting_value FROM settings WHERE setting_key = ?", [$key]);
        if ($val) {
            $decoded = json_decode((string)$val, true);
            if (is_array($decoded) && !empty($decoded['date'])) {
                return $decoded;
            }
        }
        return null;
    }

    public function setCardReset(string $cardKey, string $date, float $initialAmount = 0.0, ?int $businessUnitId = null): void
    {
        $key = 'dashboard_reset_' . $cardKey . ($businessUnitId ? '_bu_' . $businessUnitId : '');
        $data = json_encode([
            'date' => $date,
            'initial_amount' => $initialAmount,
            'set_at' => date('Y-m-d H:i:s'),
        ], JSON_UNESCAPED_UNICODE);

        $this->db->query(
            "INSERT INTO settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)",
            [$key, $data]
        );
    }

    public function clearCardReset(string $cardKey, ?int $businessUnitId = null): void
    {
        $key = 'dashboard_reset_' . $cardKey;
        if ($businessUnitId) {
            $this->db->query("DELETE FROM settings WHERE setting_key = ?", [$key . '_bu_' . $businessUnitId]);
        }
        $this->db->query("DELETE FROM settings WHERE setting_key = ?", [$key]);
    }

    public function allCardResets(?int $businessUnitId = null): array
    {
        return [
            'revenue' => $this->getCardReset('revenue', $businessUnitId),
            'profit' => $this->getCardReset('profit', $businessUnitId),
            'mrr' => $this->getCardReset('mrr', $businessUnitId),
            'cash' => $this->getCardReset('cash', $businessUnitId),
        ];
    }

    public function dashboard(string $from, string $to, float $usdRate, ?int $businessUnitId = null): array
    {
        $buWherePay = $businessUnitId ? ' AND business_unit_id = ' . (int) $businessUnitId : '';
        $buWhereExp = $businessUnitId ? ' AND business_unit_id = ' . (int) $businessUnitId : '';
        $buWhereCash = $businessUnitId ? ' AND business_unit_id = ' . (int) $businessUnitId : '';
        $buWhereSub = $businessUnitId ? ' AND c.business_unit_id = ' . (int) $businessUnitId : '';

        $resets = $this->allCardResets($businessUnitId);
        $revReset = $resets['revenue'];
        $profitReset = $resets['profit'];
        $mrrReset = $resets['mrr'];

        // Faturamento Bruto (Revenue)
        $payments = [
            'gross' => 0.0,
            'fees' => 0.0,
            'net' => 0.0,
            'usd' => 0.0,
            'brl' => 0.0,
            'payment_count' => 0,
        ];
        $effRevFrom = $from;
        $hasRev = true;
        $revDateCondition = '';
        if ($revReset && !empty($revReset['date'])) {
            $rDate = $revReset['date'];
            if ($to < $rDate) {
                $hasRev = false;
            } else {
                $effRevFrom = max($from, $rDate);
                $revDateCondition = " AND (CASE WHEN currency='USD' THEN COALESCE(settlement_date,payment_date) ELSE payment_date END) >= '{$rDate}' AND DATE(created_at) >= '{$rDate}'";
            }
        }

        if ($hasRev) {
            $fetchedPay = $this->db->fetch(
                "SELECT COALESCE(SUM(amount_brl),0) gross, COALESCE(SUM(fee_brl),0) fees, COALESCE(SUM(net_brl),0) net,
                        COALESCE(SUM(CASE WHEN currency='USD' THEN amount ELSE 0 END),0) usd,
                        COALESCE(SUM(CASE WHEN currency='BRL' THEN amount ELSE 0 END),0) brl,
                        COUNT(*) payment_count
                 FROM payments WHERE status = 'paid'{$buWherePay}{$revDateCondition}
                 AND (
                     (CASE WHEN currency='USD' THEN COALESCE(settlement_date,payment_date) ELSE payment_date END) BETWEEN ? AND ?
                     OR DATE(created_at) BETWEEN ? AND ?
                 )",
                [$effRevFrom, $to, $effRevFrom, $to]
            );
            if ($fetchedPay) {
                $payments = $fetchedPay;
            }
        }

        // Custos e Lucro Líquido (Profit)
        $effProfitFrom = $from;
        $hasProfit = true;
        $profitDateCondition = '';
        if ($profitReset && !empty($profitReset['date'])) {
            $pDate = $profitReset['date'];
            if ($to < $pDate) {
                $hasProfit = false;
            } else {
                $effProfitFrom = max($from, $pDate);
                $profitDateCondition = " AND (CASE WHEN currency='USD' THEN COALESCE(settlement_date,payment_date) ELSE payment_date END) >= '{$pDate}' AND DATE(created_at) >= '{$pDate}'";
            }
        }

        $expenses = 0.0;
        $investments = 0.0;
        $profitNet = 0.0;
        if ($hasProfit) {
            $costs = $this->db->fetch(
                "SELECT COALESCE(SUM(CASE WHEN type='expense' THEN amount_brl ELSE 0 END),0) expenses,
                        COALESCE(SUM(CASE WHEN type='investment' THEN amount_brl ELSE 0 END),0) investments
                 FROM expenses WHERE status = 'paid'{$buWhereExp} AND payment_date BETWEEN ? AND ?",
                [$effProfitFrom, $to]
            );
            if ($costs) {
                $expenses = (float) $costs['expenses'];
                $investments = (float) $costs['investments'];
            }

            if ($effProfitFrom === $effRevFrom && $hasRev) {
                $profitNet = (float) $payments['net'];
            } else {
                $profitNet = (float) $this->db->value(
                    "SELECT COALESCE(SUM(net_brl),0)
                     FROM payments WHERE status = 'paid'{$buWherePay}{$profitDateCondition}
                     AND (
                         (CASE WHEN currency='USD' THEN COALESCE(settlement_date,payment_date) ELSE payment_date END) BETWEEN ? AND ?
                         OR DATE(created_at) BETWEEN ? AND ?
                     )",
                    [$effProfitFrom, $to, $effProfitFrom, $to]
                );
            }
        }

        $cash = $this->db->fetch(
            "SELECT COALESCE(SUM(CASE WHEN direction='in' THEN amount_brl ELSE 0 END),0) cash_in,
                    COALESCE(SUM(CASE WHEN direction='out' THEN amount_brl ELSE 0 END),0) cash_out
             FROM cash_entries WHERE entry_date BETWEEN ? AND ?{$buWhereCash}",
            [$from, $to]
        );

        // Assinaturas e MRR
        $mrrWhereReset = '';
        if ($mrrReset && !empty($mrrReset['date'])) {
            $mrrDate = $mrrReset['date'];
            $mrrWhereReset = " AND (s.start_date >= '{$mrrDate}' OR DATE(s.created_at) >= '{$mrrDate}')";
        }

        $activeClients = (int) $this->db->value(
            "SELECT COUNT(DISTINCT s.client_id) FROM subscriptions s JOIN clients c ON c.id = s.client_id WHERE s.status IN ('active','trial','past_due') AND c.deleted_at IS NULL{$buWhereSub}"
        );
        $activeSubscriptions = (int) $this->db->value(
            "SELECT COUNT(*) FROM subscriptions s JOIN clients c ON c.id = s.client_id WHERE s.status = 'active' AND c.deleted_at IS NULL{$buWhereSub}{$mrrWhereReset}"
        );
        $mrrRows = $this->db->fetchAll(
            "SELECT s.currency, s.quantity, s.unit_price, s.discount, p.billing_cycle
             FROM subscriptions s JOIN clients c ON c.id = s.client_id JOIN products p ON p.id = s.product_id WHERE s.status = 'active' AND c.deleted_at IS NULL{$buWhereSub}{$mrrWhereReset}"
        );
        $mrr = 0.0;
        foreach ($mrrRows as $row) {
            $factor = ['monthly' => 1, 'quarterly' => 3, 'semiannual' => 6, 'annual' => 12][$row['billing_cycle']] ?? 1;
            $value = max(0, ((float) $row['unit_price'] * (int) $row['quantity']) - (float) $row['discount']);
            $mrr += ($value / $factor) * ($row['currency'] === 'USD' ? $usdRate : 1);
        }

        $gross = (float) $payments['gross'];
        $fees = (float) $payments['fees'];
        $net = (float) $payments['net'];
        $cashIn = (float) ($cash['cash_in'] ?? 0);
        $cashOut = (float) ($cash['cash_out'] ?? 0);
        $profit = $profitNet - $expenses - $investments;
        $margin = $gross > 0 ? ($profit / $gross) * 100 : 0;

        return compact('gross', 'fees', 'net', 'expenses', 'investments', 'cashIn', 'cashOut', 'profit', 'margin', 'mrr', 'activeClients', 'activeSubscriptions') + [
            'revenueUsd' => (float) $payments['usd'],
            'revenueBrl' => (float) $payments['brl'],
            'paymentCount' => (int) $payments['payment_count'],
        ];
    }

    public function businessIntelligence(float $usdRate, ?int $businessUnitId = null): array
    {
        $rate = $usdRate > 0 ? $usdRate : 1.0;
        $buWhereClient = $businessUnitId ? ' AND business_unit_id = ' . (int) $businessUnitId : '';
        $buWhereSub = $businessUnitId ? ' AND c.business_unit_id = ' . (int) $businessUnitId : '';
        $buWherePay = $businessUnitId ? ' AND p.business_unit_id = ' . (int) $businessUnitId : '';
        $buWhereProd = $businessUnitId ? ' AND p.business_unit_id = ' . (int) $businessUnitId : '';

        $clients = $this->db->fetch(
            "SELECT COUNT(*) total,
                    COALESCE(SUM(CASE WHEN status='active' THEN 1 ELSE 0 END),0) active,
                    COALESCE(SUM(CASE WHEN status='inactive' THEN 1 ELSE 0 END),0) inactive,
                    COALESCE(SUM(CASE WHEN status='lead' THEN 1 ELSE 0 END),0) leads,
                    COALESCE(SUM(CASE WHEN country='BR' THEN 1 ELSE 0 END),0) brazil,
                    COALESCE(SUM(CASE WHEN country='US' THEN 1 ELSE 0 END),0) usa
             FROM clients WHERE deleted_at IS NULL{$buWhereClient}"
        ) ?? [];
        $subscriptions = $this->db->fetch(
            "SELECT COUNT(*) total,
                    COALESCE(SUM(CASE WHEN s.status='active' THEN 1 ELSE 0 END),0) active,
                    COALESCE(SUM(CASE WHEN s.status='trial' THEN 1 ELSE 0 END),0) trial,
                    COALESCE(SUM(CASE WHEN s.status='past_due' THEN 1 ELSE 0 END),0) past_due,
                    COALESCE(SUM(CASE WHEN s.status='paused' THEN 1 ELSE 0 END),0) paused,
                    COALESCE(SUM(CASE WHEN s.status='canceled' THEN 1 ELSE 0 END),0) canceled,
                    COUNT(DISTINCT CASE WHEN s.status IN ('active','trial','past_due') THEN s.client_id END) recurring_clients,
                    COUNT(DISTINCT CASE WHEN s.status='past_due' OR (s.status IN ('active','trial') AND s.next_billing_date < CURDATE()) THEN s.client_id END) overdue_clients
             FROM subscriptions s JOIN clients c ON c.id = s.client_id WHERE c.deleted_at IS NULL{$buWhereSub}"
        ) ?? [];
        $renewals = $this->db->fetch(
            "SELECT COALESCE(SUM(CASE WHEN s.next_billing_date < CURDATE() THEN 1 ELSE 0 END),0) overdue_count,
                    COALESCE(SUM(CASE WHEN s.next_billing_date = CURDATE() THEN 1 ELSE 0 END),0) due_today,
                    COALESCE(SUM(CASE WHEN s.next_billing_date BETWEEN DATE_ADD(CURDATE(),INTERVAL 1 DAY) AND DATE_ADD(CURDATE(),INTERVAL 7 DAY) THEN 1 ELSE 0 END),0) next_7,
                    COALESCE(SUM(CASE WHEN s.next_billing_date BETWEEN DATE_ADD(CURDATE(),INTERVAL 1 DAY) AND DATE_ADD(CURDATE(),INTERVAL 30 DAY) THEN 1 ELSE 0 END),0) next_30,
                    COALESCE(SUM(CASE WHEN s.next_billing_date < CURDATE() THEN GREATEST(0,(s.unit_price * s.quantity)-s.discount) * CASE WHEN s.currency='USD' THEN ? ELSE 1 END ELSE 0 END),0) overdue_value,
                    COALESCE(SUM(CASE WHEN s.next_billing_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(),INTERVAL 30 DAY) THEN GREATEST(0,(s.unit_price * s.quantity)-s.discount) * CASE WHEN s.currency='USD' THEN ? ELSE 1 END ELSE 0 END),0) next_30_value
             FROM subscriptions s JOIN clients c ON c.id = s.client_id WHERE s.status IN ('active','trial','past_due') AND c.deleted_at IS NULL AND s.next_billing_date IS NOT NULL{$buWhereSub}",
            [$rate, $rate]
        ) ?? [];
        $collections = $this->db->fetch(
            "SELECT COALESCE(SUM(CASE WHEN p.status='paid' THEN 1 ELSE 0 END),0) paid,
                    COALESCE(SUM(CASE WHEN p.status='failed' THEN 1 ELSE 0 END),0) failed,
                    COALESCE(SUM(CASE WHEN p.status='pending' THEN 1 ELSE 0 END),0) pending,
                    COALESCE(SUM(CASE WHEN p.status='pending' AND p.due_date < CURDATE() THEN 1 ELSE 0 END),0) pending_overdue,
                    COALESCE(AVG(CASE WHEN p.status='paid' THEN p.amount_brl END),0) average_ticket
             FROM payments p
             WHERE p.status IN ('paid','failed','pending'){$buWherePay}
               AND COALESCE(p.due_date,p.payment_date,DATE(p.created_at))
                   BETWEEN DATE_SUB(CURDATE(),INTERVAL 90 DAY) AND DATE_ADD(CURDATE(),INTERVAL 90 DAY)"
        ) ?? [];
        $topProducts = $this->db->fetchAll(
            "SELECT p.id,p.name,COUNT(*) subscriptions,COUNT(DISTINCT s.client_id) clients,
                    SUM(GREATEST(0,(s.unit_price * s.quantity)-s.discount)
                        / CASE p.billing_cycle WHEN 'quarterly' THEN 3 WHEN 'semiannual' THEN 6 WHEN 'annual' THEN 12 ELSE 1 END
                        * CASE WHEN s.currency='USD' THEN ? ELSE 1 END) mrr
             FROM subscriptions s JOIN clients c ON c.id=s.client_id JOIN products p ON p.id=s.product_id
             WHERE s.status='active'{$buWhereSub}
             GROUP BY p.id,p.name ORDER BY mrr DESC LIMIT 5",
            [$rate]
        );
        $countries = $this->db->fetchAll(
            "SELECT c.country,COUNT(DISTINCT s.client_id) clients,COUNT(*) subscriptions,
                    SUM(GREATEST(0,(s.unit_price * s.quantity)-s.discount)
                        / CASE p.billing_cycle WHEN 'quarterly' THEN 3 WHEN 'semiannual' THEN 6 WHEN 'annual' THEN 12 ELSE 1 END
                        * CASE WHEN s.currency='USD' THEN ? ELSE 1 END) mrr
             FROM subscriptions s
             JOIN clients c ON c.id=s.client_id
             JOIN products p ON p.id=s.product_id
             WHERE s.status='active'{$buWhereSub}
             GROUP BY c.country ORDER BY mrr DESC",
            [$rate]
        );

        $collectionBase = (int) ($collections['paid'] ?? 0) + (int) ($collections['failed'] ?? 0) + (int) ($collections['pending'] ?? 0);
        $collectionRate = $collectionBase > 0 ? ((int) ($collections['paid'] ?? 0) / $collectionBase) * 100 : 0.0;
        $operatingSubscriptions = (int) ($subscriptions['active'] ?? 0) + (int) ($subscriptions['trial'] ?? 0)
            + (int) ($subscriptions['past_due'] ?? 0) + (int) ($subscriptions['paused'] ?? 0);
        $portfolioHealth = $operatingSubscriptions > 0
            ? (((int) ($subscriptions['active'] ?? 0) + (int) ($subscriptions['trial'] ?? 0)) / $operatingSubscriptions) * 100
            : 0.0;

        return [
            'clients' => array_map('intval', $clients),
            'subscriptions' => array_map('intval', $subscriptions),
            'renewals' => [
                'overdueCount' => (int) ($renewals['overdue_count'] ?? 0),
                'dueToday' => (int) ($renewals['due_today'] ?? 0),
                'next7' => (int) ($renewals['next_7'] ?? 0),
                'next30' => (int) ($renewals['next_30'] ?? 0),
                'overdueValue' => (float) ($renewals['overdue_value'] ?? 0),
                'next30Value' => (float) ($renewals['next_30_value'] ?? 0),
            ],
            'collections' => [
                'paid' => (int) ($collections['paid'] ?? 0),
                'failed' => (int) ($collections['failed'] ?? 0),
                'pending' => (int) ($collections['pending'] ?? 0),
                'pendingOverdue' => (int) ($collections['pending_overdue'] ?? 0),
                'averageTicket' => (float) ($collections['average_ticket'] ?? 0),
                'rate' => $collectionRate,
                'base' => $collectionBase,
            ],
            'portfolioHealth' => $portfolioHealth,
            'topProducts' => $topProducts,
            'countries' => $countries,
        ];
    }

    public function monthlySeries(int $months = 6, ?int $businessUnitId = null): array
    {
        $start = (new DateTimeImmutable('first day of this month'))->modify('-' . ($months - 1) . ' months');
        $buWherePay = $businessUnitId ? ' AND business_unit_id = ' . (int) $businessUnitId : '';
        $buWhereExp = $businessUnitId ? ' AND business_unit_id = ' . (int) $businessUnitId : '';
        $buWhereCash = $businessUnitId ? ' AND business_unit_id = ' . (int) $businessUnitId : '';

        $rows = $this->db->fetchAll(
            "SELECT month_key, SUM(revenue) revenue, SUM(cost) cost FROM (
                SELECT DATE_FORMAT(CASE WHEN currency='USD' THEN COALESCE(settlement_date,payment_date) ELSE payment_date END, '%Y-%m') month_key, SUM(net_brl) revenue, 0 cost
                FROM payments WHERE status='paid'{$buWherePay} AND (CASE WHEN currency='USD' THEN COALESCE(settlement_date,payment_date) ELSE payment_date END) >= ?
                GROUP BY DATE_FORMAT(CASE WHEN currency='USD' THEN COALESCE(settlement_date,payment_date) ELSE payment_date END, '%Y-%m')
                UNION ALL
                SELECT DATE_FORMAT(payment_date, '%Y-%m') month_key, 0 revenue, SUM(amount_brl) cost
                FROM expenses WHERE status='paid'{$buWhereExp} AND payment_date >= ? GROUP BY DATE_FORMAT(payment_date, '%Y-%m')
                UNION ALL
                SELECT DATE_FORMAT(entry_date, '%Y-%m') month_key,
                       SUM(CASE WHEN direction='in' THEN amount_brl ELSE 0 END) revenue,
                       SUM(CASE WHEN direction='out' THEN amount_brl ELSE 0 END) cost
                FROM cash_entries WHERE entry_date >= ?{$buWhereCash} GROUP BY DATE_FORMAT(entry_date, '%Y-%m')
            ) flow GROUP BY month_key ORDER BY month_key",
            [$start->format('Y-m-d'), $start->format('Y-m-d'), $start->format('Y-m-d')]
        );
        $indexed = [];
        foreach ($rows as $row) {
            $indexed[$row['month_key']] = $row;
        }
        $series = [];
        for ($i = 0; $i < $months; $i++) {
            $date = $start->modify('+' . $i . ' months');
            $key = $date->format('Y-m');
            $series[] = [
                'label' => ['Jan','Fev','Mar','Abr','Mai','Jun','Jul','Ago','Set','Out','Nov','Dez'][(int) $date->format('n') - 1],
                'revenue' => (float) ($indexed[$key]['revenue'] ?? 0),
                'cost' => (float) ($indexed[$key]['cost'] ?? 0),
            ];
        }

        return $series;
    }

    public function balanceBefore(string $date, ?int $businessUnitId = null): float
    {
        $initial = $businessUnitId ? 0 : (float) ($this->db->value("SELECT setting_value FROM settings WHERE setting_key='initial_balance_brl'") ?: 0);
        $buWherePay = $businessUnitId ? ' AND business_unit_id = ' . (int) $businessUnitId : '';
        $buWhereExp = $businessUnitId ? ' AND business_unit_id = ' . (int) $businessUnitId : '';
        $buWhereCash = $businessUnitId ? ' AND business_unit_id = ' . (int) $businessUnitId : '';
        
        $payments = (float) $this->db->value(
            "SELECT COALESCE(SUM(CASE WHEN status='paid' THEN net_brl WHEN status='refunded' THEN -net_brl ELSE 0 END),0) FROM payments WHERE status IN ('paid','refunded'){$buWherePay} AND (CASE WHEN currency='USD' THEN COALESCE(settlement_date,payment_date) ELSE payment_date END) < ?",
            [$date]
        );
        $expenses = (float) $this->db->value(
            "SELECT COALESCE(SUM(amount_brl),0) FROM expenses WHERE status='paid'{$buWhereExp} AND payment_date < ?",
            [$date]
        );
        $cashIn = (float) $this->db->value(
            "SELECT COALESCE(SUM(amount_brl),0) FROM cash_entries WHERE direction='in'{$buWhereCash} AND entry_date < ?",
            [$date]
        );
        $cashOut = (float) $this->db->value(
            "SELECT COALESCE(SUM(amount_brl),0) FROM cash_entries WHERE direction='out'{$buWhereCash} AND entry_date < ?",
            [$date]
        );

        return $initial + $payments + $cashIn - $expenses - $cashOut;
    }

    public function cashBalance(?int $businessUnitId = null): float
    {
        $cashReset = $this->getCardReset('cash', $businessUnitId);
        $buWherePay = $businessUnitId ? ' AND business_unit_id = ' . (int) $businessUnitId : '';
        $buWhereExp = $businessUnitId ? ' AND business_unit_id = ' . (int) $businessUnitId : '';
        $buWhereCash = $businessUnitId ? ' AND business_unit_id = ' . (int) $businessUnitId : '';

        if ($cashReset && !empty($cashReset['date'])) {
            $resetDate = $cashReset['date'];
            $initial = (float) ($cashReset['initial_amount'] ?? 0.0);

            $payments = (float) $this->db->value(
                "SELECT COALESCE(SUM(CASE WHEN status='paid' THEN net_brl WHEN status='refunded' THEN -net_brl ELSE 0 END),0) FROM payments WHERE status IN ('paid','refunded'){$buWherePay} AND (CASE WHEN currency='USD' THEN COALESCE(settlement_date,payment_date) ELSE payment_date END) >= ?",
                [$resetDate]
            );
            $expenses = (float) $this->db->value(
                "SELECT COALESCE(SUM(amount_brl),0) FROM expenses WHERE status='paid'{$buWhereExp} AND payment_date >= ?",
                [$resetDate]
            );
            $cashIn = (float) $this->db->value(
                "SELECT COALESCE(SUM(amount_brl),0) FROM cash_entries WHERE direction='in'{$buWhereCash} AND entry_date >= ?",
                [$resetDate]
            );
            $cashOut = (float) $this->db->value(
                "SELECT COALESCE(SUM(amount_brl),0) FROM cash_entries WHERE direction='out'{$buWhereCash} AND entry_date >= ?",
                [$resetDate]
            );

            return $initial + $payments + $cashIn - $expenses - $cashOut;
        }

        $initial = $businessUnitId ? 0 : (float) ($this->db->value("SELECT setting_value FROM settings WHERE setting_key='initial_balance_brl'") ?: 0);
        $payments = (float) $this->db->value("SELECT COALESCE(SUM(CASE WHEN status='paid' THEN net_brl WHEN status='refunded' THEN -net_brl ELSE 0 END),0) FROM payments WHERE status IN ('paid','refunded'){$buWherePay}");
        $expenses = (float) $this->db->value("SELECT COALESCE(SUM(amount_brl),0) FROM expenses WHERE status='paid'{$buWhereExp}");
        $cashIn = (float) $this->db->value("SELECT COALESCE(SUM(amount_brl),0) FROM cash_entries WHERE direction='in'{$buWhereCash}");
        $cashOut = (float) $this->db->value("SELECT COALESCE(SUM(amount_brl),0) FROM cash_entries WHERE direction='out'{$buWhereCash}");

        return $initial + $payments + $cashIn - $expenses - $cashOut;
    }

    public function revenueParticipation(string $from, string $to): array
    {
        $totalRevenue = (float) $this->db->value(
            "SELECT COALESCE(SUM(net_brl), 0) FROM payments WHERE status = 'paid' AND (CASE WHEN currency='USD' THEN COALESCE(settlement_date, payment_date) ELSE payment_date END) BETWEEN ? AND ?",
            [$from, $to]
        );

        $buRows = $this->db->fetchAll(
            "SELECT bu.id, bu.name, bu.icon, bu.color, bu.is_personal,
                    COALESCE(SUM(p.net_brl), 0) revenue_brl,
                    COUNT(p.id) payments_count
             FROM business_units bu
             LEFT JOIN payments p ON p.business_unit_id = bu.id AND p.status = 'paid'
                  AND (CASE WHEN p.currency='USD' THEN COALESCE(p.settlement_date, p.payment_date) ELSE p.payment_date END) BETWEEN ? AND ?
             WHERE bu.active = 1
             GROUP BY bu.id, bu.name, bu.icon, bu.color, bu.is_personal
             ORDER BY revenue_brl DESC, bu.name ASC",
            [$from, $to]
        );

        $unassignedRevenue = (float) $this->db->value(
            "SELECT COALESCE(SUM(net_brl), 0) FROM payments WHERE business_unit_id IS NULL AND status = 'paid' AND (CASE WHEN currency='USD' THEN COALESCE(settlement_date, payment_date) ELSE payment_date END) BETWEEN ? AND ?",
            [$from, $to]
        );
        if ($unassignedRevenue > 0) {
            $buRows[] = [
                'id' => null,
                'name' => 'Sem negócio atribuído',
                'icon' => '📁',
                'color' => '#64748b',
                'is_personal' => 0,
                'revenue_brl' => $unassignedRevenue,
                'payments_count' => (int) $this->db->value("SELECT COUNT(*) FROM payments WHERE business_unit_id IS NULL AND status = 'paid' AND (CASE WHEN currency='USD' THEN COALESCE(settlement_date, payment_date) ELSE payment_date END) BETWEEN ? AND ?", [$from, $to]),
            ];
        }

        $result = [];
        foreach ($buRows as $row) {
            $rev = (float) $row['revenue_brl'];
            $pct = $totalRevenue > 0 ? round(($rev / $totalRevenue) * 100, 2) : 0.0;
            $row['share_percent'] = $pct;
            $result[] = $row;
        }

        return [
            'total_revenue' => $totalRevenue,
            'units' => $result,
        ];
    }

    public function categoryExpenseIndices(string $from, string $to, ?int $businessUnitId = null): array
    {
        $buWhere = $businessUnitId ? ' AND c.business_unit_id = ' . $businessUnitId : '';
        $buWherePayment = $businessUnitId ? ' AND p.business_unit_id = ' . $businessUnitId : '';
        $buWhereExpense = $businessUnitId ? ' AND e.business_unit_id = ' . $businessUnitId : '';

        $grossRevenue = (float) $this->db->value(
            "SELECT COALESCE(SUM(p.net_brl), 0) FROM payments p WHERE p.status = 'paid'{$buWherePayment} AND (CASE WHEN p.currency='USD' THEN COALESCE(p.settlement_date, p.payment_date) ELSE p.payment_date END) BETWEEN ? AND ?",
            [$from, $to]
        );

        $totalExpenses = (float) $this->db->value(
            "SELECT COALESCE(SUM(e.amount_brl), 0) FROM expenses e WHERE e.status = 'paid'{$buWhereExpense} AND e.payment_date BETWEEN ? AND ?",
            [$from, $to]
        );

        $categories = $this->db->fetchAll(
            "SELECT c.id, c.name, c.icon, c.color, c.budget_limit_percent, c.budget_limit_amount,
                    c.parent_id, pcat.name parent_name, bu.name bu_name, bu.icon bu_icon,
                    COALESCE(SUM(e.amount_brl), 0) spent_brl,
                    COUNT(e.id) expense_count
             FROM categories c
             LEFT JOIN categories pcat ON pcat.id = c.parent_id
             LEFT JOIN business_units bu ON bu.id = c.business_unit_id
             LEFT JOIN expenses e ON e.category_id = c.id AND e.status = 'paid' AND e.payment_date BETWEEN ? AND ?
             WHERE c.active = 1 AND c.type IN ('expense', 'both') {$buWhere}
             GROUP BY c.id, c.name, c.icon, c.color, c.budget_limit_percent, c.budget_limit_amount, c.parent_id, pcat.name, bu.name, bu.icon
             ORDER BY spent_brl DESC, c.name ASC",
            [$from, $to]
        );

        $analyzedCategories = [];
        $alerts = [];

        foreach ($categories as $cat) {
            $spent = (float) $cat['spent_brl'];
            $pctOfRevenue = $grossRevenue > 0 ? round(($spent / $grossRevenue) * 100, 2) : 0.0;
            $pctOfExpenses = $totalExpenses > 0 ? round(($spent / $totalExpenses) * 100, 2) : 0.0;

            $limitPct = $cat['budget_limit_percent'] ? (float) $cat['budget_limit_percent'] : null;
            $limitAmount = $cat['budget_limit_amount'] ? (float) $cat['budget_limit_amount'] : null;

            $status = 'ok';
            $consumptionRatio = 0.0;

            if ($limitPct !== null && $grossRevenue > 0) {
                $maxAllowed = ($limitPct / 100) * $grossRevenue;
                $consumptionRatio = $maxAllowed > 0 ? ($spent / $maxAllowed) * 100 : 0;
            } elseif ($limitAmount !== null) {
                $consumptionRatio = $limitAmount > 0 ? ($spent / $limitAmount) * 100 : 0;
            }

            if ($consumptionRatio >= 100) {
                $status = 'danger';
                $alerts[] = [
                    'category' => $cat['name'],
                    'icon' => $cat['icon'],
                    'spent' => $spent,
                    'limit_pct' => $limitPct,
                    'limit_amount' => $limitAmount,
                    'pct_of_revenue' => $pctOfRevenue,
                    'consumption' => round($consumptionRatio, 1),
                    'message' => "A categoria {$cat['name']} atingiu " . round($consumptionRatio, 1) . "% do limite planejado.",
                ];
            } elseif ($consumptionRatio >= 80) {
                $status = 'warning';
            }

            $cat['spent_brl'] = $spent;
            $cat['pct_of_revenue'] = $pctOfRevenue;
            $cat['pct_of_expenses'] = $pctOfExpenses;
            $cat['consumption_ratio'] = round($consumptionRatio, 1);
            $cat['status'] = $status;
            $analyzedCategories[] = $cat;
        }

        return [
            'gross_revenue' => $grossRevenue,
            'total_expenses' => $totalExpenses,
            'expense_to_revenue_ratio' => $grossRevenue > 0 ? round(($totalExpenses / $grossRevenue) * 100, 2) : 0.0,
            'categories' => $analyzedCategories,
            'alerts' => $alerts,
        ];
    }

    public function categoryRevenueIndices(string $from, string $to, ?int $businessUnitId = null): array
    {
        $buWhere = $businessUnitId ? ' AND (c.business_unit_id = ' . (int) $businessUnitId . ' OR c.business_unit_id IS NULL)' : '';
        $buWherePay = $businessUnitId ? ' AND p.business_unit_id = ' . (int) $businessUnitId : '';

        $totalRevenue = (float) $this->db->value(
            "SELECT COALESCE(SUM(p.amount_brl), 0) FROM payments p WHERE p.status = 'paid'{$buWherePay}
             AND (CASE WHEN p.currency = 'USD' THEN COALESCE(p.settlement_date, p.payment_date) ELSE p.payment_date END) BETWEEN ? AND ?",
            [$from, $to]
        );

        $categories = $this->db->fetchAll(
            "SELECT c.id, c.name, c.icon, c.color, bu.name bu_name, bu.icon bu_icon,
                    COALESCE(SUM(p.amount_brl), 0) revenue_brl,
                    COALESCE(SUM(p.net_brl), 0) net_brl,
                    COUNT(p.id) payment_count
             FROM categories c
             LEFT JOIN business_units bu ON bu.id = c.business_unit_id
             LEFT JOIN payments p ON p.category_id = c.id AND p.status = 'paid'{$buWherePay}
                  AND (CASE WHEN p.currency = 'USD' THEN COALESCE(p.settlement_date, p.payment_date) ELSE p.payment_date END) BETWEEN ? AND ?
             WHERE c.active = 1 AND c.type IN ('income', 'both') {$buWhere}
             GROUP BY c.id, c.name, c.icon, c.color, bu.name, bu.icon
             HAVING revenue_brl > 0
             ORDER BY revenue_brl DESC, c.name ASC",
            [$from, $to]
        );

        $uncategorized = $this->db->fetch(
            "SELECT COALESCE(SUM(p.amount_brl), 0) revenue_brl,
                    COALESCE(SUM(p.net_brl), 0) net_brl,
                    COUNT(p.id) payment_count
             FROM payments p
             WHERE p.status = 'paid' AND (p.category_id IS NULL OR p.category_id = 0){$buWherePay}
             AND (CASE WHEN p.currency = 'USD' THEN COALESCE(p.settlement_date, p.payment_date) ELSE p.payment_date END) BETWEEN ? AND ?",
            [$from, $to]
        );

        if ((float) ($uncategorized['revenue_brl'] ?? 0) > 0) {
            $categories[] = [
                'id' => 0,
                'name' => 'Outras / Sem categoria',
                'icon' => '📁',
                'color' => '#64748b',
                'bu_name' => null,
                'bu_icon' => null,
                'revenue_brl' => (float) $uncategorized['revenue_brl'],
                'net_brl' => (float) $uncategorized['net_brl'],
                'payment_count' => (int) $uncategorized['payment_count'],
            ];
        }

        $analyzedCategories = [];
        foreach ($categories as $cat) {
            $rev = (float) $cat['revenue_brl'];
            $pct = $totalRevenue > 0 ? round(($rev / $totalRevenue) * 100, 2) : 0.0;
            $cat['revenue_brl'] = $rev;
            $cat['pct_of_revenue'] = $pct;
            $analyzedCategories[] = $cat;
        }

        return [
            'total_revenue' => $totalRevenue,
            'categories' => $analyzedCategories,
        ];
    }

    public function financialAgenda(string $from, string $to, ?int $businessUnitId = null, float $usdRate = 5.5, string $search = ''): array
    {
        $events = [];
        $buWhereSub = $businessUnitId ? ' AND c.business_unit_id = ' . $businessUnitId : '';
        $buWherePay = $businessUnitId ? ' AND p.business_unit_id = ' . $businessUnitId : '';
        $buWhereExp = $businessUnitId ? ' AND e.business_unit_id = ' . $businessUnitId : '';
        $buWhereInst = $businessUnitId ? ' AND i.business_unit_id = ' . $businessUnitId : '';
        $buWhereCard = $businessUnitId ? ' AND cc.business_unit_id = ' . $businessUnitId : '';

        // 1. Expected subscription renewals
        $subs = $this->db->fetchAll(
            "SELECT s.id, s.next_billing_date due_date, s.currency, s.unit_price, s.quantity, s.discount,
                    c.name client_name, pr.name product_name, bu.name bu_name, bu.icon bu_icon, bu.color bu_color
             FROM subscriptions s
             JOIN clients c ON c.id = s.client_id
             LEFT JOIN products pr ON pr.id = s.product_id
             LEFT JOIN business_units bu ON bu.id = c.business_unit_id
             WHERE s.status = 'active' AND s.next_billing_date BETWEEN ? AND ?{$buWhereSub}",
            [$from, $to]
        );
        foreach ($subs as $s) {
            $val = max(0, ((float) $s['unit_price'] * (int) $s['quantity']) - (float) $s['discount']);
            $valBrl = $s['currency'] === 'USD' ? round($val * $usdRate, 2) : $val;
            $events[] = [
                'id' => 'sub-' . $s['id'],
                'type' => 'subscription',
                'direction' => 'in',
                'date' => $s['due_date'],
                'title' => 'Renovação: ' . ($s['product_name'] ?: 'Assinatura'),
                'subtitle' => $s['client_name'],
                'amount' => $val,
                'currency' => $s['currency'],
                'amount_brl' => $valBrl,
                'status' => 'pending',
                'bu_name' => $s['bu_name'] ?? 'Geral',
                'bu_icon' => $s['bu_icon'] ?? '💼',
                'bu_color' => $s['bu_color'] ?? '#2b826b',
                'url' => '?page=subscriptions',
            ];
        }

        // 2. Pending Client Payments
        $payments = $this->db->fetchAll(
            "SELECT p.id, p.payment_date due_date, p.amount, p.currency, p.net_brl, p.description,
                    c.name client_name, bu.name bu_name, bu.icon bu_icon, bu.color bu_color
             FROM payments p
             JOIN clients c ON c.id = p.client_id
             LEFT JOIN business_units bu ON bu.id = p.business_unit_id
             WHERE p.status = 'pending' AND p.payment_date BETWEEN ? AND ?{$buWherePay}",
            [$from, $to]
        );
        foreach ($payments as $p) {
            $events[] = [
                'id' => 'payment-' . $p['id'],
                'type' => 'payment',
                'direction' => 'in',
                'date' => $p['due_date'],
                'title' => 'Recebimento: ' . ($p['description'] ?: 'Pagamento'),
                'subtitle' => $p['client_name'],
                'amount' => (float) $p['amount'],
                'currency' => $p['currency'],
                'amount_brl' => (float) $p['net_brl'],
                'status' => 'pending',
                'bu_name' => $p['bu_name'] ?? 'Geral',
                'bu_icon' => $p['bu_icon'] ?? '💼',
                'bu_color' => $p['bu_color'] ?? '#2b826b',
                'url' => '?page=payments',
            ];
        }

        // 3. Pending Expenses
        $expenses = $this->db->fetchAll(
            "SELECT e.id, e.payment_date due_date, e.amount, e.currency, e.amount_brl, e.description, e.supplier,
                    cat.name cat_name, bu.name bu_name, bu.icon bu_icon, bu.color bu_color
             FROM expenses e
             LEFT JOIN categories cat ON cat.id = e.category_id
             LEFT JOIN business_units bu ON bu.id = e.business_unit_id
             WHERE e.status = 'pending' AND e.payment_date BETWEEN ? AND ?{$buWhereExp}",
            [$from, $to]
        );
        foreach ($expenses as $e) {
            $events[] = [
                'id' => 'expense-' . $e['id'],
                'type' => 'expense',
                'direction' => 'out',
                'date' => $e['due_date'],
                'title' => $e['description'],
                'subtitle' => $e['supplier'] ?: ($e['cat_name'] ?: 'Despesa'),
                'amount' => (float) $e['amount'],
                'currency' => $e['currency'],
                'amount_brl' => (float) $e['amount_brl'],
                'status' => 'pending',
                'bu_name' => $e['bu_name'] ?? 'Geral',
                'bu_icon' => $e['bu_icon'] ?? '💼',
                'bu_color' => $e['bu_color'] ?? '#ef4444',
                'url' => '?page=expenses&edit=' . $e['id'],
            ];
        }

        // 4. Installments & Financing
        $installments = $this->db->fetchAll(
            "SELECT i.id, i.due_date, i.amount, i.currency, i.amount_brl, i.description, i.supplier, i.installment_number, i.total_installments,
                    cat.name cat_name, bu.name bu_name, bu.icon bu_icon, bu.color bu_color
             FROM installments i
             LEFT JOIN categories cat ON cat.id = i.category_id
             LEFT JOIN business_units bu ON bu.id = i.business_unit_id
             WHERE i.status = 'pending' AND i.due_date BETWEEN ? AND ?{$buWhereInst}",
            [$from, $to]
        );
        foreach ($installments as $i) {
            $events[] = [
                'id' => 'inst-' . $i['id'],
                'type' => 'installment',
                'direction' => 'out',
                'date' => $i['due_date'],
                'title' => $i['description'],
                'subtitle' => $i['supplier'] ?: ($i['cat_name'] ?: 'Parcela'),
                'amount' => (float) $i['amount'],
                'currency' => $i['currency'],
                'amount_brl' => (float) $i['amount_brl'],
                'status' => 'pending',
                'bu_name' => $i['bu_name'] ?? 'Geral',
                'bu_icon' => $i['bu_icon'] ?? '💼',
                'bu_color' => $i['bu_color'] ?? '#f59e0b',
                'url' => '?page=recurring&pay_inst=' . $i['id'],
            ];
        }

        // 5. Credit Card Invoices
        $cardInvoices = $this->db->fetchAll(
            "SELECT inv.id, inv.due_date, inv.total_amount, inv.reference_month,
                    cc.name card_name, cc.brand, cc.color card_color, bu.name bu_name, bu.icon bu_icon, bu.color bu_color
             FROM credit_card_invoices inv
             JOIN credit_cards cc ON cc.id = inv.card_id
             LEFT JOIN business_units bu ON bu.id = cc.business_unit_id
             WHERE inv.status != 'paid' AND inv.total_amount > 0 AND inv.due_date BETWEEN ? AND ?{$buWhereCard}",
            [$from, $to]
        );
        foreach ($cardInvoices as $inv) {
            $events[] = [
                'id' => 'card-inv-' . $inv['id'],
                'type' => 'card_invoice',
                'direction' => 'out',
                'date' => $inv['due_date'],
                'title' => 'Fatura Cartão: ' . $inv['card_name'],
                'subtitle' => 'Mês de Ref.: ' . $inv['reference_month'],
                'amount' => (float) $inv['total_amount'],
                'currency' => 'BRL',
                'amount_brl' => (float) $inv['total_amount'],
                'status' => 'pending',
                'bu_name' => $inv['bu_name'] ?? 'Geral',
                'bu_icon' => $inv['bu_icon'] ?? '💳',
                'bu_color' => $inv['card_color'] ?? '#8b5cf6',
                'url' => '?page=cards&invoice=' . $inv['id'],
            ];
        }

        if ($search !== '') {
            $searchLower = mb_strtolower(trim($search));
            $searchTerms = array_filter(explode(' ', $searchLower));

            if (!empty($searchTerms)) {
                $events = array_values(array_filter($events, static function (array $ev) use ($searchTerms): bool {
                    $searchableText = [
                        $ev['title'] ?? '',
                        $ev['subtitle'] ?? '',
                        $ev['date'] ?? '',
                        !empty($ev['date']) ? date('d/m/Y', strtotime($ev['date'])) : '',
                        (string) ($ev['amount'] ?? ''),
                        (string) ($ev['amount_brl'] ?? ''),
                        isset($ev['amount_brl']) ? number_format((float) $ev['amount_brl'], 2, ',', '.') : '',
                        $ev['bu_name'] ?? '',
                    ];

                    $haystack = mb_strtolower(implode(' ', array_filter($searchableText)));

                    foreach ($searchTerms as $term) {
                        if (!str_contains($haystack, $term)) {
                            return false;
                        }
                    }
                    return true;
                }));
            }
        }

        // Sort chronological ASC
        usort($events, static fn($a, $b) => strcmp($a['date'], $b['date']) ?: strcmp($a['title'], $b['title']));

        $expectedIn = 0.0;
        $expectedOut = 0.0;
        $byDate = [];

        foreach ($events as $ev) {
            if ($ev['direction'] === 'in') {
                $expectedIn += $ev['amount_brl'];
            } else {
                $expectedOut += $ev['amount_brl'];
            }
            $d = $ev['date'];
            if (!isset($byDate[$d])) {
                $byDate[$d] = [];
            }
            $byDate[$d][] = $ev;
        }

        return [
            'events' => $events,
            'by_date' => $byDate,
            'expected_in' => $expectedIn,
            'expected_out' => $expectedOut,
            'expected_net' => $expectedIn - $expectedOut,
            'total_count' => count($events),
        ];
    }

    public function detailedStatement(
        string $from,
        string $to,
        ?int $businessUnitId = null,
        string $typeFilter = '',
        string $search = '',
        ?int $categoryId = null
    ): array {
        $openingBalance = $this->balanceBefore($from, $businessUnitId);

        $buWherePay = $businessUnitId ? ' AND p.business_unit_id = ' . (int) $businessUnitId : '';
        $buWhereExp = $businessUnitId ? ' AND e.business_unit_id = ' . (int) $businessUnitId : '';
        $buWhereCash = $businessUnitId ? ' AND c.business_unit_id = ' . (int) $businessUnitId : '';
        $buWhereDaily = $businessUnitId ? ' AND (cat.business_unit_id = ' . (int) $businessUnitId . ' OR pcat.business_unit_id = ' . (int) $businessUnitId . ')' : '';

        $catWherePay = $categoryId ? ' AND p.category_id = ' . (int) $categoryId : '';
        $catWhereExp = $categoryId ? ' AND e.category_id = ' . (int) $categoryId : '';
        $catWhereCash = $categoryId ? ' AND c.category_id = ' . (int) $categoryId : '';
        $catWhereDaily = $categoryId ? ' AND t.category_id = ' . (int) $categoryId : '';

        $searchFilter = trim($search);

        $allTransactions = [];

        // A. Payments (Recebimentos / Faturamento)
        if ($typeFilter === '' || $typeFilter === 'in' || $typeFilter === 'income') {
            $payWhereSearch = '';
            $payParams = [$from, $to];
            if ($searchFilter !== '') {
                $payWhereSearch = ' AND (cl.name LIKE ? OR p.description LIKE ? OR p.external_reference LIKE ?)';
                $payParams[] = '%' . $searchFilter . '%';
                $payParams[] = '%' . $searchFilter . '%';
                $payParams[] = '%' . $searchFilter . '%';
            }
            $payments = $this->db->fetchAll(
                "SELECT p.id,
                        (CASE WHEN p.currency='USD' THEN COALESCE(p.settlement_date, p.payment_date) ELSE p.payment_date END) effective_date,
                        p.description, p.amount, p.net_brl, p.currency, p.status, p.payment_method,
                        cl.name client_name,
                        cat.name cat_name, cat.icon cat_icon, cat.color cat_color,
                        bu.name bu_name, bu.icon bu_icon, bu.color bu_color
                 FROM payments p
                 JOIN clients cl ON cl.id = p.client_id
                 LEFT JOIN categories cat ON cat.id = p.category_id
                 LEFT JOIN business_units bu ON bu.id = p.business_unit_id
                 WHERE (CASE WHEN p.currency='USD' THEN COALESCE(p.settlement_date, p.payment_date) ELSE p.payment_date END) BETWEEN ? AND ?
                   {$buWherePay} {$catWherePay} {$payWhereSearch}
                 ORDER BY effective_date ASC, p.id ASC",
                $payParams
            );
            foreach ($payments as $p) {
                $allTransactions[] = [
                    'uid' => 'pay-' . $p['id'],
                    'source_type' => 'payment',
                    'source_module' => 'Recebimento (CRM)',
                    'date' => $p['effective_date'] ?: date('Y-m-d'),
                    'entity' => $p['client_name'],
                    'description' => $p['description'] ?: 'Pagamento de cliente',
                    'category_name' => $p['cat_name'] ?: 'Receitas com Assinaturas',
                    'category_icon' => $p['cat_icon'] ?: '💎',
                    'category_color' => $p['cat_color'] ?: '#10b981',
                    'bu_name' => $p['bu_name'] ?: 'Geral',
                    'bu_icon' => $p['bu_icon'] ?: '💼',
                    'bu_color' => $p['bu_color'] ?: '#2b826b',
                    'payment_method' => strtoupper($p['payment_method'] ?: 'PIX') . ($p['currency'] === 'USD' ? ' ($)' : ''),
                    'direction' => 'in',
                    'amount_brl' => (float) $p['net_brl'],
                    'status' => $p['status'],
                    'raw_id' => (int) $p['id'],
                ];
            }
        }

        // B. Expenses (Gastos e Investimentos)
        if ($typeFilter === '' || $typeFilter === 'out' || $typeFilter === 'expense' || $typeFilter === 'investment') {
            $expTypeWhere = ($typeFilter === 'expense' || $typeFilter === 'investment') ? " AND e.type = '{$typeFilter}'" : "";
            $expWhereSearch = '';
            $expParams = [$from, $to];
            if ($searchFilter !== '') {
                $expWhereSearch = ' AND (e.description LIKE ? OR e.supplier LIKE ? OR e.notes LIKE ?)';
                $expParams[] = '%' . $searchFilter . '%';
                $expParams[] = '%' . $searchFilter . '%';
                $expParams[] = '%' . $searchFilter . '%';
            }
            $expenses = $this->db->fetchAll(
                "SELECT e.id, e.payment_date effective_date, e.type, e.description, e.supplier, e.amount_brl, e.currency, e.status,
                        cat.name cat_name, cat.icon cat_icon, cat.color cat_color,
                        bu.name bu_name, bu.icon bu_icon, bu.color bu_color
                 FROM expenses e
                 LEFT JOIN categories cat ON cat.id = e.category_id
                 LEFT JOIN business_units bu ON bu.id = e.business_unit_id
                 WHERE e.payment_date BETWEEN ? AND ? {$expTypeWhere} {$buWhereExp} {$catWhereExp} {$expWhereSearch}
                 ORDER BY effective_date ASC, e.id ASC",
                $expParams
            );
            foreach ($expenses as $e) {
                $allTransactions[] = [
                    'uid' => 'exp-' . $e['id'],
                    'source_type' => 'expense',
                    'source_module' => $e['type'] === 'investment' ? 'Investimento' : 'Gasto Operacional',
                    'date' => $e['effective_date'],
                    'entity' => $e['supplier'] ?: ($e['cat_name'] ?: 'Fornecedor'),
                    'description' => $e['description'],
                    'category_name' => $e['cat_name'] ?: 'Despesas Gerais',
                    'category_icon' => $e['cat_icon'] ?: '💸',
                    'category_color' => $e['cat_color'] ?: '#ef4444',
                    'bu_name' => $e['bu_name'] ?: 'Geral',
                    'bu_icon' => $e['bu_icon'] ?: '💼',
                    'bu_color' => $e['bu_color'] ?: '#2b826b',
                    'payment_method' => $e['currency'] === 'USD' ? 'USD ($)' : 'BRL (R$)',
                    'direction' => 'out',
                    'amount_brl' => (float) $e['amount_brl'],
                    'status' => $e['status'],
                    'raw_id' => (int) $e['id'],
                ];
            }
        }

        // C. Cash Entries (Fluxo de Caixa Avulso)
        $cashWhereSearch = '';
        $cashParams = [$from, $to];
        if ($searchFilter !== '') {
            $cashWhereSearch = ' AND (c.description LIKE ? OR c.category LIKE ? OR c.notes LIKE ?)';
            $cashParams[] = '%' . $searchFilter . '%';
            $cashParams[] = '%' . $searchFilter . '%';
            $cashParams[] = '%' . $searchFilter . '%';
        }
        $dirCashWhere = '';
        if ($typeFilter === 'in' || $typeFilter === 'income') {
            $dirCashWhere = " AND c.direction = 'in'";
        } elseif ($typeFilter === 'out' || $typeFilter === 'expense' || $typeFilter === 'investment') {
            $dirCashWhere = " AND c.direction = 'out'";
        }
        $cashEntries = $this->db->fetchAll(
            "SELECT c.id, c.entry_date effective_date, c.direction, c.description, c.amount_brl, c.currency,
                    cat.name cat_name, cat.icon cat_icon, cat.color cat_color,
                    bu.name bu_name, bu.icon bu_icon, bu.color bu_color
             FROM cash_entries c
             LEFT JOIN categories cat ON cat.id = c.category_id
             LEFT JOIN business_units bu ON bu.id = c.business_unit_id
             WHERE c.entry_date BETWEEN ? AND ? {$dirCashWhere} {$buWhereCash} {$catWhereCash} {$cashWhereSearch}
             ORDER BY effective_date ASC, c.id ASC",
            $cashParams
        );
        foreach ($cashEntries as $c) {
            $allTransactions[] = [
                'uid' => 'cash-' . $c['id'],
                'source_type' => 'cash',
                'source_module' => 'Caixa Avulso',
                'date' => $c['effective_date'],
                'entity' => $c['cat_name'] ?: 'Movimentação Manual',
                'description' => $c['description'],
                'category_name' => $c['cat_name'] ?: ($c['direction'] === 'in' ? 'Entradas Avulsas' : 'Saídas Avulsas'),
                'category_icon' => $c['cat_icon'] ?: ($c['direction'] === 'in' ? '💵' : '🧾'),
                'category_color' => $c['cat_color'] ?: ($c['direction'] === 'in' ? '#10b981' : '#f59e0b'),
                'bu_name' => $c['bu_name'] ?: 'Geral',
                'bu_icon' => $c['bu_icon'] ?: '💼',
                'bu_color' => $c['bu_color'] ?: '#2b826b',
                'payment_method' => 'Caixa / Transferência',
                'direction' => $c['direction'],
                'amount_brl' => (float) $c['amount_brl'],
                'status' => 'paid',
                'raw_id' => (int) $c['id'],
            ];
        }

        // D. Daily Transactions (Gestão Diária)
        $dailyWhereSearch = '';
        $dailyParams = [$from, $to];
        if ($searchFilter !== '') {
            $dailyWhereSearch = ' AND (t.payee_name LIKE ? OR t.description LIKE ? OR t.notes LIKE ?)';
            $dailyParams[] = '%' . $searchFilter . '%';
            $dailyParams[] = '%' . $searchFilter . '%';
            $dailyParams[] = '%' . $searchFilter . '%';
        }
        $dirDailyWhere = '';
        if ($typeFilter === 'in' || $typeFilter === 'income') {
            $dirDailyWhere = " AND t.type = 'income'";
        } elseif ($typeFilter === 'out' || $typeFilter === 'expense' || $typeFilter === 'investment') {
            $dirDailyWhere = " AND t.type = 'expense'";
        }
        $dailyTxs = $this->db->fetchAll(
            "SELECT t.id, COALESCE(inv.payment_date, inv.due_date, t.transaction_date) effective_date,
                    t.type, t.payee_name, t.description, t.amount, t.payment_method, t.status,
                    cat.name cat_name, cat.icon cat_icon, cat.color cat_color, pcat.name parent_cat_name
             FROM daily_transactions t
             LEFT JOIN daily_categories cat ON cat.id = t.category_id
             LEFT JOIN daily_categories pcat ON pcat.id = cat.parent_id
             LEFT JOIN daily_card_invoices inv ON inv.id = t.invoice_id
             WHERE COALESCE(inv.payment_date, inv.due_date, t.transaction_date) BETWEEN ? AND ? {$dirDailyWhere} {$buWhereDaily} {$catWhereDaily} {$dailyWhereSearch}
             ORDER BY effective_date ASC, t.id ASC",
            $dailyParams
        );
        foreach ($dailyTxs as $dt) {
            $isExp = $dt['type'] === 'expense';
            $allTransactions[] = [
                'uid' => 'daily-' . $dt['id'],
                'source_type' => 'daily',
                'source_module' => 'Gestão Diária',
                'date' => $dt['effective_date'],
                'entity' => $dt['payee_name'],
                'description' => $dt['description'],
                'category_name' => ($dt['parent_cat_name'] ? $dt['parent_cat_name'] . ' › ' : '') . ($dt['cat_name'] ?: 'Geral'),
                'category_icon' => $dt['cat_icon'] ?: ($isExp ? '💸' : '💰'),
                'category_color' => $dt['cat_color'] ?: ($isExp ? '#ef4444' : '#10b981'),
                'bu_name' => 'Pessoal / Gestão',
                'bu_icon' => '👤',
                'bu_color' => '#6366f1',
                'payment_method' => strtoupper($dt['payment_method']),
                'direction' => $isExp ? 'out' : 'in',
                'amount_brl' => (float) $dt['amount'],
                'status' => $dt['status'] === 'realized' ? 'paid' : 'pending',
                'raw_id' => (int) $dt['id'],
            ];
        }

        // Sort all transactions chronologically ASC for running balance calculation
        usort($allTransactions, static function ($a, $b) {
            $cmp = strcmp($a['date'], $b['date']);
            if ($cmp !== 0) {
                return $cmp;
            }
            return strcmp($a['uid'], $b['uid']);
        });

        // Compute running balance & Totals
        $currentBalance = $openingBalance;
        $totalIn = 0.0;
        $totalOut = 0.0;

        foreach ($allTransactions as &$tx) {
            if ($tx['direction'] === 'in') {
                $totalIn += $tx['amount_brl'];
                $currentBalance += $tx['amount_brl'];
            } else {
                $totalOut += $tx['amount_brl'];
                $currentBalance -= $tx['amount_brl'];
            }
            $tx['running_balance'] = $currentBalance;
        }
        unset($tx);

        $netPeriod = $totalIn - $totalOut;
        $closingBalance = $currentBalance;

        // Presentation in General Ledger style: chronologically DESC (most recent first)
        $presentationItems = array_reverse($allTransactions);

        return [
            'opening_balance' => $openingBalance,
            'total_in' => $totalIn,
            'total_out' => $totalOut,
            'net_period' => $netPeriod,
            'closing_balance' => $closingBalance,
            'count' => count($presentationItems),
            'items' => $presentationItems,
        ];
    }
}
