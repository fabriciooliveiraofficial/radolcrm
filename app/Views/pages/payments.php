<?php
$search=trim((string)($_GET['q']??'')); $status=(string)($_GET['status']??''); $currency=(string)($_GET['currency']??'');
$from=trim((string)($_GET['from']??'')); $to=trim((string)($_GET['to']??''));
$where=' WHERE 1=1'; $params=[];
if($buFilter!==null){ 
    $where.=' AND (p.business_unit_id=? OR (p.business_unit_id IS NULL AND ? = 1))'; 
    $params[]=$buFilter; 
    $params[]=$buFilter; 
}
if($search!==''){ $where.=" AND CONCAT_WS(' ',p.id,c.name,c.company,c.email,p.description,p.amount,REPLACE(p.amount,'.',','),p.base_amount,p.discount_amount,p.surcharge_amount,p.manual_adjustment_amount,p.renewal_months,p.renewal_days,p.renewal_end_date,DATE_FORMAT(p.renewal_end_date,'%d/%m/%Y'),p.currency,p.exchange_rate,p.exchange_rate_source,p.amount_brl,REPLACE(p.amount_brl,'.',','),p.fee_amount,p.fee_brl,p.net_brl,REPLACE(p.net_brl,'.',','),p.status,CASE p.status WHEN 'pending' THEN 'Pendente' WHEN 'paid' THEN 'Pago' WHEN 'failed' THEN 'Falhou' WHEN 'refunded' THEN 'Estornado' END,p.due_date,DATE_FORMAT(p.due_date,'%d/%m/%Y'),p.payment_date,DATE_FORMAT(p.payment_date,'%d/%m/%Y'),p.settlement_date,DATE_FORMAT(p.settlement_date,'%d/%m/%Y'),p.payment_method,p.external_reference,p.notes) LIKE ?"; $params[]='%'.$search.'%'; }
if(in_array($status,['pending','paid','failed','refunded'],true)){ $where.=' AND p.status=?';$params[]=$status; }
if(in_array($currency,['BRL','USD'],true)){ $where.=' AND p.currency=?';$params[]=$currency; }
$dateExpr="COALESCE(CASE WHEN p.currency='USD' THEN COALESCE(p.settlement_date,p.payment_date) ELSE p.payment_date END,p.due_date,DATE(p.created_at))";
if($from!==''){ $where.=" AND {$dateExpr} >= ?"; $params[]=$from; }
if($to!==''){ $where.=" AND {$dateExpr} <= ?"; $params[]=$to; }
$pagination=pagination($db,'SELECT COUNT(*) FROM payments p JOIN clients c ON c.id=p.client_id LEFT JOIN categories cat ON cat.id=p.category_id'.$where,'SELECT p.*,c.name client,c.deleted_at client_deleted_at,cat.name category_name,cat.icon category_icon,cat.color category_color FROM payments p JOIN clients c ON c.id=p.client_id LEFT JOIN categories cat ON cat.id=p.category_id'.$where." ORDER BY {$dateExpr} DESC, p.created_at DESC, p.id DESC",$params);
$edit=isset($_GET['edit'])?$db->fetch('SELECT * FROM payments WHERE id=?',[(int)$_GET['edit']]):null; $showForm=isset($_GET['new'])||$edit;
$showOneoff = isset($_GET['oneoff']) && $auth->canWrite();
$needFormLists = $showForm || $showOneoff;
$incomeCategories=$needFormLists?$db->fetchAll("SELECT id, name, icon, color, business_unit_id FROM categories WHERE active = 1 AND type IN ('income', 'both') ORDER BY sort_order ASC, name ASC"):[];
$clientsQuery="SELECT id,name,preferred_currency FROM clients WHERE (status!='inactive' OR id=?) AND (deleted_at IS NULL OR id=?)";
$clientsParams=[(int)($edit['client_id']??0), (int)($edit['client_id']??0)];
if ($buFilter !== null && !$edit) {
    $clientsQuery .= " AND (business_unit_id=? OR (business_unit_id IS NULL AND ? = 1))";
    $clientsParams[] = $buFilter;
    $clientsParams[] = $buFilter;
}
$clientsQuery .= " ORDER BY name";
$clients=$needFormLists?$db->fetchAll($clientsQuery, $clientsParams):[];

$subscriptionsQuery="SELECT s.id,s.client_id,s.currency,s.unit_price,s.quantity,s.discount,c.name client,p.name product,p.category_id product_category_id FROM subscriptions s JOIN clients c ON c.id=s.client_id JOIN products p ON p.id=s.product_id WHERE (s.status!='canceled' OR s.id=?) AND (c.deleted_at IS NULL OR s.id=?)";
$subscriptionsParams=[(int)($edit['subscription_id']??0), (int)($edit['subscription_id']??0)];
if ($buFilter !== null && !$edit) {
    $subscriptionsQuery .= " AND (c.business_unit_id=? OR (c.business_unit_id IS NULL AND ? = 1))";
    $subscriptionsParams[] = $buFilter;
    $subscriptionsParams[] = $buFilter;
}
$subscriptionsQuery .= " ORDER BY c.name,p.name";
$subscriptions=$showForm?$db->fetchAll($subscriptionsQuery, $subscriptionsParams):[];
[$rangeFrom,$rangeTo]=period_dates();
$statFrom=$from!==''?$from:$rangeFrom;
$statTo=$to!==''?$to:$rangeTo;
$statLabel=($from!==''||$to!=='')?'no período':'no mês';
$totalsWhere = "COALESCE(CASE WHEN currency='USD' THEN COALESCE(settlement_date,payment_date) ELSE payment_date END,payment_date,due_date,DATE(created_at)) BETWEEN ? AND ?";
$totalsParams = [$statFrom,$statTo];
if ($buFilter !== null) {
    $totalsWhere .= " AND (business_unit_id = ? OR (business_unit_id IS NULL AND ? = 1))";
    $totalsParams[] = $buFilter;
    $totalsParams[] = $buFilter;
}
$paymentTotals=$db->fetch("SELECT COALESCE(SUM(CASE WHEN status='paid' THEN amount_brl ELSE 0 END),0) paid,COALESCE(SUM(CASE WHEN status='pending' THEN amount_brl ELSE 0 END),0) pending,COALESCE(SUM(CASE WHEN status='paid' THEN fee_brl ELSE 0 END),0) fees FROM payments WHERE " . $totalsWhere, $totalsParams);
$pageHasPending=count(array_filter($pagination['rows'],static fn(array $row):bool=>$row['status']==='pending'))>0;
?>
<section class="mini-stats money-stats" data-live-results><div><span class="dot green"></span><span><small>Recebido <?= $statLabel ?></small><b><?= money($paymentTotals['paid']) ?></b></span></div><div><span class="dot gold"></span><span><small>Pendente <?= $statLabel ?></small><b><?= money($paymentTotals['pending']) ?></b></span></div><div><span class="dot red"></span><span><small>Taxas <?= $statLabel ?></small><b><?= money($paymentTotals['fees']) ?></b></span></div></section>
<section class="toolbar list-toolbar"><form class="search-filters" method="get" data-live-filter><input type="hidden" name="page" value="payments"><label class="search-box">⌕<input name="q" autocomplete="off" placeholder="Buscar qualquer informação" value="<?= h($search) ?>"></label><select name="currency"><option value="">BRL + USD</option><option value="BRL" <?= $currency==='BRL'?'selected':'' ?>>BRL</option><option value="USD" <?= $currency==='USD'?'selected':'' ?>>USD</option></select><select name="status"><option value="">Todos os status</option><option value="paid" <?= $status==='paid'?'selected':'' ?>>Pagos</option><option value="pending" <?= $status==='pending'?'selected':'' ?>>Pendentes</option><option value="failed" <?= $status==='failed'?'selected':'' ?>>Falhos</option><option value="refunded" <?= $status==='refunded'?'selected':'' ?>>Estornados</option></select><label>De<input type="date" name="from" value="<?= h($from) ?>"></label><label>Até<input type="date" name="to" value="<?= h($to) ?>"></label><span class="live-filter-indicator" data-live-filter-indicator aria-live="polite">Busca automática</span></form><div><?php if($auth->canWrite()): ?><label class="bulk-date">Recebidos em<input form="bulk-payments" name="settlement_date" type="date" max="<?= date('Y-m-d') ?>" value="<?= date('Y-m-d') ?>" required></label><button form="bulk-payments" class="button receive-button" data-bulk-submit disabled>✓ Confirmar selecionados</button><?php endif; ?><a class="button ghost" href="?page=export&type=payments<?= $buFilter ? '&bu=' . (int)$buFilter : '' ?>">⇩ Exportar</a><?php if($auth->canWrite()): ?><a class="button ghost" href="?page=payments&oneoff=1<?= $buFilter ? '&bu=' . (int)$buFilter : '' ?>">💳 Cobrança Única Stripe</a><a class="button primary" href="?page=payments&new=1<?= $buFilter ? '&bu=' . (int)$buFilter : '' ?>">＋ Novo pagamento</a><?php endif; ?></div></section>
<div data-live-results>
<form id="bulk-payments" method="post" data-confirm="Confirmar os pagamentos selecionados como recebidos na data informada?"><?= csrf_field() ?><input type="hidden" name="action" value="mark_payments_paid"><section class="card table-card"><div class="table-meta"><span><b><?= $pagination['total'] ?></b> pagamentos</span><?php if($pageHasPending): ?><small>Selecione os pendentes para confirmar em lote.</small><?php endif; ?></div><div class="table-wrap"><table><thead><tr><th class="check-column"><?php if($pageHasPending): ?><input type="checkbox" data-check-all aria-label="Selecionar pendentes desta página"><?php endif; ?></th><th>Pagamento</th><th>Pagamento / Resgate</th><th>Valor original</th><th>Cotação usada</th><th>Líquido em BRL</th><th>Status</th><th></th></tr></thead><tbody>
<?php if(!$pagination['rows']): ?><tr><td colspan="8" class="empty-cell">Nenhum pagamento encontrado.</td></tr><?php endif; ?>
<?php foreach($pagination['rows'] as $item): ?><tr><td class="check-column"><?php if($item['status']==='pending'&&$auth->canWrite()): ?><input type="checkbox" name="payment_ids[]" value="<?= (int)$item['id'] ?>" data-payment-check aria-label="Selecionar pagamento de <?= h($item['client']) ?>"><?php endif; ?></td><td><div class="entity"><span class="avatar-sm"><?= h(mb_strtoupper(mb_substr($item['client'],0,1))) ?></span><span><b><?= h($item['client']) ?></b><?php if(!empty($item['client_deleted_at'])): ?><span class="badge muted" style="font-size: 9.5px; font-weight: 700; padding: 1px 6px; margin-left: 5px; vertical-align: middle; border: 1px solid rgba(105, 117, 114, 0.25); color: #52605d; background: #eef2f1;" title="Cliente excluído da carteira de clientes">Excluído da carteira</span><?php endif; ?><small><?= h($item['description']?:$item['external_reference']?:'Pagamento') ?></small><?php if($item['renewal_months']!==null): ?><small class="payment-coverage"><?= renewal_period_label($item['renewal_months'],$item['renewal_days']) ?> · próxima <?= date_br($item['renewal_end_date']) ?></small><?php endif; ?><?php if(!empty($item['category_name'])): ?><div style="margin-top:0.2rem;"><span class="badge" style="background:<?= h($item['category_color']?:'#10b981') ?>22;color:<?= h($item['category_color']?:'#10b981') ?>;border:1px solid <?= h($item['category_color']?:'#10b981') ?>55;font-size:0.72rem;padding:0.12rem 0.4rem;display:inline-flex;align-items:center;gap:0.25rem;"><?= h($item['category_icon']?:'💎') ?> <?= h($item['category_name']) ?></span></div><?php endif; ?></span></div></td><td><b><?= date_br($item['payment_date']?:$item['due_date']) ?></b><?php if($item['currency']==='USD'): ?><small class="block">Resgate: <?= date_br($item['settlement_date']) ?></small><?php endif; ?></td><td><b><?= money($item['amount'],$item['currency']) ?></b><?php if($item['base_amount']!==null): ?><small class="block">Base <?= money($item['base_amount'],$item['currency']) ?> · desconto <?= money($item['discount_amount'],$item['currency']) ?> · acréscimo <?= money($item['surcharge_amount'],$item['currency']) ?></small><?php endif; ?><?php if(abs((float)$item['manual_adjustment_amount'])>0.009): ?><small class="block">Ajuste manual: <?= money($item['manual_adjustment_amount'],$item['currency']) ?></small><?php endif; ?><?php if($item['fee_amount']>0): ?><small class="block">Taxa: <?= money($item['fee_amount'],$item['currency']) ?></small><?php endif; ?></td><td><?= $item['currency']==='USD'?'R$ '.number_format($item['exchange_rate'],4,',','.'):'—' ?><?php if($item['currency']==='USD'): ?><small class="block"><?= h($item['exchange_rate_source']?:'Estimativa') ?></small><?php endif; ?></td><td><b><?= money($item['net_brl']) ?></b></td><td><span class="badge <?= status_class($item['status']) ?>"><?= status_label($item['status']) ?></span></td><td><div class="row-actions"><?php if($item['status']==='pending' && !empty($item['portal_token'])): ?><button type="button" class="text-button" data-copy-oneoff-url="<?= h(app_url('portal.php?pt=' . urlencode($item['portal_token']))) ?>" title="Copiar URL do Portal de Pagamento (Cartão)" aria-label="Copiar URL do Portal de Pagamento" style="display:inline-flex;align-items:center;gap:4px;"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="5" width="20" height="14" rx="2"/><line x1="2" y1="10" x2="22" y2="10"/></svg></button><?php endif; ?><?php if($auth->canWrite() && $item['status']==='paid' && !str_contains((string)($item['notes'] ?? ''), '[Estornado') && (!empty($item['stripe_payment_intent_id']) || !empty($item['stripe_charge_id']) || !empty($item['stripe_invoice_id']))): ?><button type="submit" form="refund-payment-<?= (int)$item['id'] ?>" class="text-button" title="Estornar pagamento na Stripe">↩ Estornar</button><?php endif; ?><a class="row-action" href="?page=payments&edit=<?= (int)$item['id'] ?><?= $buFilter ? '&bu=' . (int)$buFilter : '' ?>">•••</a></div></td></tr><?php endforeach; ?>
</tbody></table></div><?= render_pagination($pagination) ?></section></form>
<?php if($auth->canWrite()): foreach($pagination['rows'] as $item): if($item['status']==='paid' && !str_contains((string)($item['notes'] ?? ''), '[Estornado') && (!empty($item['stripe_payment_intent_id']) || !empty($item['stripe_charge_id']) || !empty($item['stripe_invoice_id']))): ?><form id="refund-payment-<?= (int)$item['id'] ?>" method="post" style="display:none;" data-confirm="Confirmar estorno total deste pagamento na Stripe? O valor será devolvido ao cliente."><?= csrf_field() ?><input type="hidden" name="action" value="refund_stripe_payment"><input type="hidden" name="id" value="<?= (int)$item['id'] ?>"><input type="hidden" name="_return" value="<?= h($_SERVER['REQUEST_URI']) ?>"></form><?php endif; endforeach; endif; ?>
</div>
<?php if($showForm): ?><div class="modal open"><a class="modal-backdrop" href="?page=payments<?= $buFilter ? '&bu=' . (int)$buFilter : '' ?>"></a><section class="modal-panel wide"><header><div><p class="eyebrow">RECEBIMENTOS</p><h2><?= $edit?'Editar pagamento':'Novo pagamento' ?></h2></div><a href="?page=payments<?= $buFilter ? '&bu=' . (int)$buFilter : '' ?>" class="modal-close">×</a></header><form method="post" class="form-grid" data-money-form data-daily-rate="1" data-new-record="<?= $edit?'0':'1' ?>"><?= csrf_field() ?><input type="hidden" name="action" value="save_payment"><input type="hidden" name="id" value="<?= (int)($edit['id']??0) ?>"><input type="hidden" name="_return" value="<?= h($_SERVER['REQUEST_URI']) ?>"><input type="hidden" name="exchange_rate_source" data-rate-source value="<?= h($edit['exchange_rate_source']??'') ?>"><input type="hidden" name="business_unit_id" value="<?= (int)($edit ? ($edit['business_unit_id']??0) : ($buFilter ?: 1)) ?>">
<?php if ($buFilter && !$edit): 
    $activeBuPay = null;
    foreach ($allBusinesses as $b) {
        if ((int)$b['id'] === $buFilter) { $activeBuPay = $b; break; }
    }
?>
<div class="span-2" style="margin-bottom: 0.5rem;">
    <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 0.25rem;">
        <span style="font-size: 13px; font-weight: 600; color: var(--muted);">Unidade de Negócio</span>
        <span class="badge success" style="font-size: 10px; font-weight: 600;">🔒 Automático & Travado</span>
    </div>
    <div style="display: flex; align-items: center; gap: 8px; background: rgba(16, 185, 129, 0.08); border: 1px solid rgba(16, 185, 129, 0.3); border-radius: 6px; padding: 0.5rem 0.8rem; font-size: 13px; font-weight: 600; color: var(--ink);">
        <span><?= h($activeBuPay['icon'] ?? '🏢') ?></span>
        <span><?= h($activeBuPay['name'] ?? 'Unidade selecionada') ?></span>
        <small style="margin-left: auto; color: var(--muted); font-size: 11px; font-weight: normal;">Isolado nesta página</small>
    </div>
</div>
<?php endif; ?>
<label>Cliente<select name="client_id" required data-payment-client><option value="">Selecione…</option><?php foreach($clients as $client): ?><option value="<?= (int)$client['id'] ?>" data-currency="<?= h($client['preferred_currency']) ?>" <?= (int)($edit['client_id']??0)===(int)$client['id']?'selected':'' ?>><?= h($client['name']) ?></option><?php endforeach; ?></select></label><label>Assinatura (opcional)<select name="subscription_id" data-payment-sub><option value="">Pagamento avulso</option><?php foreach($subscriptions as $sub): $subValue=max(0,$sub['unit_price']*$sub['quantity']-$sub['discount']); ?><option value="<?= (int)$sub['id'] ?>" data-client="<?= (int)$sub['client_id'] ?>" data-currency="<?= h($sub['currency']) ?>" data-amount="<?= h($subValue) ?>" data-category="<?= (int)($sub['product_category_id']??0) ?>" <?= (int)($edit['subscription_id']??0)===(int)$sub['id']?'selected':'' ?>><?= h($sub['client'].' · '.$sub['product']) ?></option><?php endforeach; ?></select></label><label class="span-2">Categoria de Receita<select name="category_id" data-payment-category><option value="">-- Categoria Geral / Padrão --</option><?php foreach($incomeCategories as $cat): ?><option value="<?= (int)$cat['id'] ?>" <?= (int)($edit['category_id']??0)===(int)$cat['id']?'selected':'' ?>><?= h($cat['icon']?:'💎') ?> <?= h($cat['name']) ?></option><?php endforeach; ?></select></label><label class="span-2">Descrição<input name="description" value="<?= h($edit['description']??'') ?>" placeholder="Ex.: Mensalidade de julho"></label><label>Moeda<select name="currency" data-money-currency><option value="BRL" <?= ($edit['currency']??'BRL')==='BRL'?'selected':'' ?>>BRL — Real</option><option value="USD" <?= ($edit['currency']??'')==='USD'?'selected':'' ?>>USD — Dólar</option></select></label><label>Valor recebido<input name="amount" type="number" step="0.01" min="0.01" required data-money-amount value="<?= decimal_input($edit['amount']??0) ?>"></label><label>Taxa da plataforma (na mesma moeda)<input name="fee_amount" type="number" step="0.01" min="0" data-money-fee value="<?= decimal_input($edit['fee_amount']??0) ?>"></label><label><span data-rate-title><?= ($edit['currency'] ?? 'BRL') === 'USD' ? 'Cotação USD → BRL' : 'Cotação BRL → USD' ?></span><input name="exchange_rate" type="number" step="0.000001" min="0" data-money-rate value="<?= h($edit['exchange_rate']??'') ?>" placeholder="Preenchida pela data do resgate"><small data-rate-help><?= $edit?'Cotação salva neste pagamento':'Aguardando a data do resgate' ?></small></label><label>Data do resgate em BRL<input name="settlement_date" type="date" data-rate-date value="<?= h($edit ? ($edit['settlement_date']??'') : date('Y-m-d')) ?>"><small>Dia em que o saldo em dólar foi convertido ou retirado.</small></label><div class="conversion-preview span-2"><span data-preview-label><?= ($edit['currency'] ?? 'BRL') === 'USD' ? 'Valor líquido convertido em BRL' : 'Valor líquido convertido em USD' ?></span><strong data-money-preview><?= ($edit['currency'] ?? 'BRL') === 'USD' ? 'R$ 0,00' : 'US$ 0,00' ?></strong><small>A cotação diária ficará registrada e não mudará depois.</small></div><label>Status<select name="status"><option value="paid" <?= ($edit['status']??'paid')==='paid'?'selected':'' ?>>Pago</option><option value="pending" <?= ($edit['status']??'')==='pending'?'selected':'' ?>>Pendente</option><option value="failed" <?= ($edit['status']??'')==='failed'?'selected':'' ?>>Falhou</option><option value="refunded" <?= ($edit['status']??'')==='refunded'?'selected':'' ?>>Estornado</option></select></label><label>Forma de pagamento<input name="payment_method" value="<?= h($edit['payment_method']??'') ?>" placeholder="Stripe, PIX, cartão…"></label><label>Vencimento<input name="due_date" type="date" value="<?= h($edit['due_date']??date('Y-m-d')) ?>"></label><label>Data do pagamento<input name="payment_date" type="date" value="<?= h($edit['payment_date']??date('Y-m-d')) ?>"></label><label class="span-2">Referência externa<input name="external_reference" value="<?= h($edit['external_reference']??'') ?>" placeholder="ID do Stripe, banco ou nota fiscal"></label><label class="span-2">Observações<textarea name="notes" rows="3"><?= h($edit['notes']??'') ?></textarea></label><footer class="span-2"><a class="button ghost" href="?page=payments<?= $buFilter ? '&bu=' . (int)$buFilter : '' ?>">Cancelar</a><button class="button primary">Salvar pagamento</button></footer></form><?php if($edit&&$auth->canWrite()): ?><?php if($edit['status']==='paid' && !str_contains((string)($edit['notes'] ?? ''), '[Estornado') && (!empty($edit['stripe_payment_intent_id']) || !empty($edit['stripe_charge_id']) || !empty($edit['stripe_invoice_id']))): ?><form method="post" class="danger-zone" style="margin-bottom:0.5rem;" data-confirm="Confirmar estorno total deste pagamento na Stripe? O valor será devolvido ao cliente."><?= csrf_field() ?><input type="hidden" name="action" value="refund_stripe_payment"><input type="hidden" name="id" value="<?= (int)$edit['id'] ?>"><input type="hidden" name="_return" value="?page=payments<?= $buFilter ? '&bu=' . (int)$buFilter : '' ?>"><button type="submit">↩ Estornar pagamento na Stripe</button></form><?php endif; ?><form method="post" class="danger-zone" data-confirm="Excluir este pagamento? O dashboard será recalculado."><?= csrf_field() ?><input type="hidden" name="action" value="delete_payment"><input type="hidden" name="id" value="<?= (int)$item['id'] ?>"><button>Excluir pagamento</button></form><?php endif; ?></section></div><?php endif; ?>
<?php if ($showOneoff):
    $stripeFeeGlobalEnabled = setting($db, 'stripe_fee_passthrough_enabled', '0') === '1';
    $stripeFeeBrlPct = (float) setting($db, 'stripe_fee_brl_pct', '3.99');
    $stripeFeeBrlFixed = (float) setting($db, 'stripe_fee_brl_fixed', '0.39');
    $stripeFeeUsdPct = (float) setting($db, 'stripe_fee_usd_pct', '4.90');
    $stripeFeeUsdFixed = (float) setting($db, 'stripe_fee_usd_fixed', '0.30');
    $defaultBuId = (int) ($buFilter ?: 1);
    $oneoffBusinesses = $db->fetchAll('SELECT id, name, icon FROM business_units WHERE active = 1 ORDER BY sort_order ASC, id ASC');
?>
<div class="modal open">
    <a class="modal-backdrop" href="?page=payments<?= $buFilter ? '&bu=' . (int)$buFilter : '' ?>"></a>
    <section class="modal-panel wide">
        <header>
            <div>
                <p class="eyebrow">STRIPE · COBRANÇA AVULSA</p>
                <h2>💳 Nova Cobrança Única Stripe</h2>
            </div>
            <a href="?page=payments<?= $buFilter ? '&bu=' . (int)$buFilter : '' ?>" class="modal-close">×</a>
        </header>
        <form method="post" class="form-grid" data-oneoff-stripe-form>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="create_stripe_oneoff_payment">
            <input type="hidden" name="_return" value="?page=payments<?= $buFilter ? '&bu=' . (int)$buFilter : '' ?>">
            <label>
                Cliente
                <select name="client_id" required data-oneoff-client>
                    <option value="">Selecione…</option>
                    <?php foreach ($clients as $client): ?>
                        <option value="<?= (int)$client['id'] ?>" data-currency="<?= h($client['preferred_currency']) ?>"><?= h($client['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>
                Negócio
                <select name="business_unit_id" required>
                    <?php foreach ($oneoffBusinesses as $b): ?>
                        <option value="<?= (int)$b['id'] ?>" <?= (int)$b['id'] === $defaultBuId ? 'selected' : '' ?>><?= h(($b['icon'] ?? '🏢') . ' ' . $b['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="span-2">
                Categoria (opcional)
                <select name="category_id">
                    <option value="">-- Sem categoria --</option>
                    <?php foreach ($incomeCategories as $cat): ?>
                        <option value="<?= (int)$cat['id'] ?>"><?= h($cat['icon'] ?: '💎') ?> <?= h($cat['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="span-2">
                Nome do Produto / Serviço
                <input name="description" required maxlength="255" placeholder="Ex.: Consultoria, Setup inicial, Pacote avulso…">
            </label>
            <label>
                Moeda
                <select name="currency" data-oneoff-currency>
                    <option value="BRL">BRL — Real</option>
                    <option value="USD">USD — Dólar</option>
                </select>
            </label>
            <label>
                Preço
                <input name="amount" type="number" step="0.01" min="0.01" required placeholder="0.00" data-oneoff-amount>
            </label>
            <label class="span-2">
                Repasse da Taxa Stripe
                <select name="stripe_fee_passthrough" data-oneoff-stripe-passthrough>
                    <option value="">Padrão global (<?= $stripeFeeGlobalEnabled ? 'Repassar taxa' : 'Absorver taxa' ?>)</option>
                    <option value="1">Sim — cliente paga a taxa</option>
                    <option value="0">Não — absorver taxa</option>
                </select>
            </label>
            <div class="span-2" data-oneoff-stripe-preview data-global-enabled="<?= $stripeFeeGlobalEnabled ? '1' : '0' ?>" data-brl-pct="<?= h((string)$stripeFeeBrlPct) ?>" data-brl-fixed="<?= h((string)$stripeFeeBrlFixed) ?>" data-usd-pct="<?= h((string)$stripeFeeUsdPct) ?>" data-usd-fixed="<?= h((string)$stripeFeeUsdFixed) ?>" style="background: rgba(255,255,255,0.03); border: 1px solid rgba(255,255,255,0.09); border-radius: 8px; padding: 0.75rem 1rem; display: grid; grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); gap: 0.75rem;">
                <div><small class="muted" style="display: block;">Valor Líquido</small><strong data-oneoff-preview-net>R$ 0,00</strong></div>
                <div><small class="muted" style="display: block;">Taxa Stripe estimada</small><strong data-oneoff-preview-fee>R$ 0,00</strong></div>
                <div><small class="muted" style="display: block;">Total Cobrado do Cliente</small><strong data-oneoff-preview-gross style="color: #10b981;">R$ 0,00</strong></div>
            </div>
            <footer class="span-2">
                <a class="button ghost" href="?page=payments<?= $buFilter ? '&bu=' . (int)$buFilter : '' ?>">Cancelar</a>
                <button type="submit" class="button primary">Gerar Cobrança Stripe</button>
            </footer>
        </form>
        <script>
        (() => {
            const form = document.querySelector('[data-oneoff-stripe-form]');
            const preview = form?.querySelector('[data-oneoff-stripe-preview]');
            if (!form || !preview) return;

            const clientSelect = form.querySelector('[data-oneoff-client]');
            const currencySelect = form.querySelector('[data-oneoff-currency]');
            const netOut = preview.querySelector('[data-oneoff-preview-net]');
            const feeOut = preview.querySelector('[data-oneoff-preview-fee]');
            const grossOut = preview.querySelector('[data-oneoff-preview-gross]');
            const globalEnabled = preview.dataset.globalEnabled === '1';
            const brlPct = parseFloat(preview.dataset.brlPct || '3.99') || 0;
            const brlFixed = parseFloat(preview.dataset.brlFixed || '0.39') || 0;
            const usdPct = parseFloat(preview.dataset.usdPct || '4.90') || 0;
            const usdFixed = parseFloat(preview.dataset.usdFixed || '0.30') || 0;

            const fmt = (val, cur) => {
                const prefix = cur === 'USD' ? 'US$ ' : 'R$ ';
                return prefix + val.toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
            };

            const updatePreview = () => {
                const cur = currencySelect?.value === 'USD' ? 'USD' : 'BRL';
                const net = Math.max(0, parseFloat(form.querySelector('[data-oneoff-amount]')?.value || '0') || 0);
                const override = form.querySelector('[data-oneoff-stripe-passthrough]')?.value ?? '';

                const active = override === '1' || (override === '' && globalEnabled);
                const pct = Math.min(0.9999, Math.max(0, (cur === 'USD' ? usdPct : brlPct) / 100));
                const fixed = Math.max(0, cur === 'USD' ? usdFixed : brlFixed);

                let fee = 0;
                let gross = net;
                if (active && net > 0) {
                    const netCents = Math.round(net * 100);
                    const totalCents = Math.round(((net + fixed) / (1 - pct)) * 100);
                    fee = Math.max(0, totalCents - netCents) / 100;
                    gross = totalCents / 100;
                }
                if (netOut) netOut.textContent = fmt(net, cur);
                if (feeOut) feeOut.textContent = fmt(fee, cur);
                if (grossOut) grossOut.textContent = fmt(gross, cur);
            };

            clientSelect?.addEventListener('change', () => {
                const selectedOpt = clientSelect.options[clientSelect.selectedIndex];
                const prefCur = selectedOpt?.getAttribute('data-currency');
                if (currencySelect && (prefCur === 'BRL' || prefCur === 'USD')) {
                    currencySelect.value = prefCur;
                }
                updatePreview();
            });

            form.querySelectorAll('input, select').forEach((el) => {
                el.addEventListener('input', updatePreview);
                el.addEventListener('change', () => setTimeout(updatePreview, 0));
            });
            updatePreview();
        })();
        </script>
    </section>
</div>
<?php endif; ?>
<script>
(() => {
    const copyText = async (text) => {
        if (navigator.clipboard && window.isSecureContext) {
            try {
                await navigator.clipboard.writeText(text);
                return true;
            } catch (_) {}
        }
        const ta = document.createElement('textarea');
        ta.value = text;
        ta.setAttribute('readonly', '');
        ta.style.position = 'fixed';
        ta.style.opacity = '0';
        document.body.appendChild(ta);
        ta.select();
        let ok = false;
        try { ok = document.execCommand('copy'); } catch (_) {}
        document.body.removeChild(ta);
        return ok;
    };

    document.addEventListener('click', async (event) => {
        const btn = event.target.closest('[data-copy-oneoff-url]');
        if (!btn) return;
        const url = btn.getAttribute('data-copy-oneoff-url') || '';
        if (!url) return;
        const ok = await copyText(url);
        if (!btn.dataset.originalHtml) btn.dataset.originalHtml = btn.innerHTML;
        btn.textContent = ok ? '✓' : 'Erro';
        clearTimeout(btn._copyTimer);
        btn._copyTimer = setTimeout(() => {
            btn.innerHTML = btn.dataset.originalHtml;
        }, 2000);
    });
})();
</script>
