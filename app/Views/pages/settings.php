<?php
$currentRate=$rates->current();$history=$rates->history(10);$users=$db->fetchAll('SELECT id,name,email,role,active,last_login_at FROM users ORDER BY created_at');$logs=$db->fetchAll('SELECT a.*,u.name user_name FROM audit_logs a LEFT JOIN users u ON u.id=a.user_id ORDER BY a.created_at DESC LIMIT 12');$user=$auth->user();
?>
<div class="settings-layout"><nav class="settings-nav"><a href="#company">Empresa</a><a href="#exchange">Câmbio</a><a href="#automation">Automações</a><?php if($auth->isAdmin()): ?><a href="#stripe">Stripe</a><a href="#telegram">Telegram</a><?php endif; ?><a href="#profile">Meu perfil</a><?php if($auth->isAdmin()): ?><a href="#users">Usuários</a><a href="#audit">Auditoria</a><?php endif; ?></nav><div class="settings-content">
<section class="card settings-card" id="company"><div class="settings-heading"><span class="settings-icon">⌂</span><div><p class="eyebrow">ORGANIZAÇÃO</p><h2>Empresa e caixa</h2><p>Informações básicas usadas nos relatórios.</p></div></div><?php if($auth->isAdmin()): ?><form method="post" class="form-grid"><?= csrf_field() ?><input type="hidden" name="action" value="save_settings"><label class="span-2">Nome da empresa<input name="company_name" required value="<?= h(setting($db,'company_name','Minha Empresa')) ?>"></label><label>Saldo inicial em BRL<input name="initial_balance_brl" type="number" step="0.01" value="<?= decimal_input(setting($db,'initial_balance_brl',0)) ?>"><small>Saldo anterior ao primeiro lançamento.</small></label><label>Intervalo do cache (minutos)<input name="exchange_cache_minutes" type="number" min="60" max="1440" value="<?= (int)setting($db,'exchange_cache_minutes',720) ?>"><small>Recomendado: 720 minutos.</small></label><input type="hidden" name="manual_exchange_rate" value="<?= h(setting($db,'manual_exchange_rate',5.5)) ?>"><footer class="span-2"><button class="button primary">Salvar empresa</button></footer></form><?php else: ?><dl class="summary-list"><div><dt>Empresa</dt><dd><?= h(setting($db,'company_name')) ?></dd></div><div><dt>Saldo inicial</dt><dd><?= money(setting($db,'initial_balance_brl')) ?></dd></div></dl><?php endif; ?></section>
<section class="card settings-card" id="exchange"><div class="settings-heading"><span class="settings-icon">$</span><div><p class="eyebrow">USD → BRL</p><h2>Cotação diária do dólar</h2><p>Frankfurter open source, sem cadastro ou chave de API.</p></div><div class="current-rate"><small>ÚLTIMA COTAÇÃO DIÁRIA</small><b>US$ 1 = <?= money($currentRate['bid']) ?></b><span><?= date_br($currentRate['quoted_at']) ?></span></div></div><div class="provider-note"><b>Frankfurter</b><span>Fonte diária institucional · sem chave · histórico por data de resgate</span></div><?php if($auth->isAdmin()): ?><form method="post" class="form-grid"><?= csrf_field() ?><input type="hidden" name="action" value="save_settings"><input type="hidden" name="company_name" value="<?= h(setting($db,'company_name')) ?>"><input type="hidden" name="initial_balance_brl" value="<?= h(setting($db,'initial_balance_brl',0)) ?>"><input type="hidden" name="exchange_cache_minutes" value="<?= h(setting($db,'exchange_cache_minutes',720)) ?>"><label class="span-2">Taxa manual de segurança<input name="manual_exchange_rate" type="number" step="0.000001" min="0.01" value="<?= h(setting($db,'manual_exchange_rate',5.5)) ?>"><small>Usada somente se a fonte diária estiver indisponível e não existir cotação salva.</small></label><footer class="span-2"><button class="button primary">Salvar fallback</button></footer></form><form method="post" class="rate-refresh"><?= csrf_field() ?><input type="hidden" name="action" value="refresh_rate"><input type="hidden" name="_return" value="?page=settings#exchange"><button class="button secondary">↻ Atualizar cotação diária</button></form><?php endif; ?><details class="rate-history"><summary>Ver últimas cotações</summary><div class="table-wrap"><table><thead><tr><th>Data</th><th>Compra</th><th>Venda</th><th>Fonte</th></tr></thead><tbody><?php foreach($history as $row): ?><tr><td><?= date_br($row['quoted_at']) ?></td><td><?= number_format($row['bid'],4,',','.') ?></td><td><?= number_format($row['ask'],4,',','.') ?></td><td><?= h($row['source']) ?></td></tr><?php endforeach; ?></tbody></table></div></details></section>
<section class="card settings-card" id="automation">
    <div class="settings-heading">
        <span class="settings-icon">⚡</span>
        <div>
            <p class="eyebrow">PROCESSAMENTO AUTOMÁTICO</p>
            <h2>Automações financeiras e rotinas cron</h2>
            <p>Execução diária de fechamento de faturas, identificação de parcelas vencidas e projeção de recorrências.</p>
        </div>
    </div>
    
    <?php
    $lastRun = setting($db, 'financial_automation_last_run_at', null);
    $lastSummaryRaw = setting($db, 'financial_automation_last_summary', null);
    $lastSummary = $lastSummaryRaw ? json_decode($lastSummaryRaw, true) : null;
    ?>

    <div class="summary-list" style="margin-bottom: 1.25rem;">
        <div>
            <dt>Última execução automática</dt>
            <dd><?= $lastRun ? datetime_br($lastRun) : 'Ainda não executada' ?></dd>
        </div>
        <div>
            <dt>Status dos processos</dt>
            <dd><span class="badge success">Ativo & Operacional</span></dd>
        </div>
        <?php if ($lastSummary): ?>
            <div>
                <dt>Faturas fechadas</dt>
                <dd><b><?= (int) ($lastSummary['closed_invoices'] ?? 0) ?></b></dd>
            </div>
            <div>
                <dt>Parcelas vencidas marcadas</dt>
                <dd><b><?= (int) ($lastSummary['overdue_installments'] ?? 0) ?></b></dd>
            </div>
            <div>
                <dt>Novas parcelas contínuas</dt>
                <dd><b><?= (int) ($lastSummary['generated_installments'] ?? 0) ?></b></dd>
            </div>
        <?php endif; ?>
    </div>

    <div style="background: rgba(255,255,255,0.03); border: 1px solid rgba(255,255,255,0.08); border-radius: 6px; padding: 1rem; margin-bottom: 1.25rem;">
        <h3 style="font-size: 0.95rem; margin-top: 0; margin-bottom: 0.5rem;">Rotinas executadas automaticamente:</h3>
        <ul style="margin: 0; padding-left: 1.2rem; font-size: 0.85rem; color: var(--text-muted, #8b9bb4); display: flex; flex-direction: column; gap: 0.35rem;">
            <li><b>Fechamento de Faturas:</b> Detecta cartões cujo dia de fechamento passou e consolida o total da fatura.</li>
            <li><b>Atualização de Status:</b> Identifica parcelas vencidas e marca status como em atraso.</li>
            <li><b>Geração Contínua:</b> Mantém sempre 6 meses de parcelas futuras para despesas fixas contínuas (luz, água, internet).</li>
            <li><b>Monitoramento de Tetos:</b> Compara despesas realizadas contra limitadores e alerta estouros de orçamento.</li>
        </ul>
    </div>

    <div style="display: flex; gap: 1rem; align-items: center; flex-wrap: wrap;">
        <form method="post" style="margin: 0;">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="run_financial_automation">
            <button class="button primary">⚡ Executar automação agora</button>
        </form>
        <span class="muted" style="font-size: 0.8rem;">Comando cron: <code>php cron/financial_automation.php</code></span>
    </div>
</section>
<?php if ($auth->isAdmin()):
    $stripeEnabled = setting($db, 'stripe_enabled', '0') === '1';
    $stripeMode = setting($db, 'stripe_mode', 'test') === 'live' ? 'live' : 'test';
    $stripePublishableKey = (string) setting($db, 'stripe_publishable_key', '');
    $hasStripeSecretKey = trim((string) setting($db, 'stripe_secret_key', '')) !== '';
    $hasStripeWebhookSecret = trim((string) setting($db, 'stripe_webhook_secret', '')) !== '';
    $stripeFeePassthroughEnabled = setting($db, 'stripe_fee_passthrough_enabled', '0') === '1';
    $stripeFeeBrlPct = (string) setting($db, 'stripe_fee_brl_pct', '3.99');
    $stripeFeeBrlFixed = (string) setting($db, 'stripe_fee_brl_fixed', '0.39');
    $stripeFeeUsdPct = (string) setting($db, 'stripe_fee_usd_pct', '4.90');
    $stripeFeeUsdFixed = (string) setting($db, 'stripe_fee_usd_fixed', '0.30');

    $configuredAppUrl = app_url('stripe_webhook.php');
    if (str_starts_with($configuredAppUrl, 'http://') || str_starts_with($configuredAppUrl, 'https://')) {
        $stripeWebhookUrl = $configuredAppUrl;
    } else {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
        $stripeWebhookUrl = $scheme . '://' . $host . '/stripe_webhook.php';
    }
?>
<section class="card settings-card" id="stripe">
    <div class="settings-heading">
        <span class="settings-icon">💳</span>
        <div>
            <p class="eyebrow">PAGAMENTOS RECORRENTES BRL / USD</p>
            <h2>Stripe (Pagamentos Recorrentes BRL / USD)</h2>
            <p>Integração direta via API REST para assinaturas em Real (BRL) e Dólar (USD) com repasse configurável de taxa.</p>
        </div>
        <span class="badge <?= $stripeEnabled ? 'success' : 'muted' ?>"><?= $stripeEnabled ? ($stripeMode === 'live' ? 'Ativo · Produção' : 'Ativo · Teste') : 'Desativado' ?></span>
    </div>

    <div style="background: rgba(16, 185, 129, 0.08); border: 1px solid rgba(16, 185, 129, 0.28); border-radius: 8px; padding: 0.9rem 1rem; margin-bottom: 1.25rem; font-size: 0.86rem; line-height: 1.45;">
        <strong style="display: block; margin-bottom: 0.35rem;">🇧🇷 Guia para Conta Stripe Brasileira (BRL &amp; USD)</strong>
        <ul style="margin: 0; padding-left: 1.2rem; display: flex; flex-direction: column; gap: 0.25rem;">
            <li><b>Recebimento em BRL:</b> Contas Stripe do Brasil liquidam repasses exclusivamente em <b>BRL</b> na sua conta bancária brasileira (recomendado CNPJ).</li>
            <li><b>Cobrança em BRL ou USD:</b> Você pode cobrar em <b>BRL</b> ou <b>USD</b>. Em USD, o Stripe converte automaticamente para BRL no repasse (câmbio Stripe + taxa de conversão); cartões brasileiros em USD sofrem IOF/spread do emissor.</li>
            <li><b>Recorrência via cartão (1x):</b> PIX e Boleto não suportam renovação automática em assinaturas no Stripe. O checkout solicita o <b>cartão uma única vez</b> e renova automaticamente nos ciclos seguintes.</li>
        </ul>
    </div>

    <form method="post" class="form-grid" id="stripe-settings-form">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save_stripe_settings">
        <input type="hidden" name="_return" value="?page=settings#stripe">

        <label style="display: flex; align-items: center; gap: 0.6rem; cursor: pointer;">
            <input type="checkbox" name="stripe_enabled" value="1" <?= $stripeEnabled ? 'checked' : '' ?> style="width: auto;">
            <span><b>Ativar Stripe</b><small style="display: block;">Habilita botões de checkout, portal do cliente e sincronização nas assinaturas.</small></span>
        </label>

        <label>
            Modo de operação
            <select name="stripe_mode">
                <option value="test" <?= $stripeMode === 'test' ? 'selected' : '' ?>>Teste (Sandbox)</option>
                <option value="live" <?= $stripeMode === 'live' ? 'selected' : '' ?>>Produção (Live)</option>
            </select>
        </label>

        <label class="span-2">
            Publishable Key
            <input name="stripe_publishable_key" value="<?= h($stripePublishableKey) ?>" autocomplete="off" placeholder="pk_test_... ou pk_live_...">
        </label>

        <label>
            Secret Key
            <input name="stripe_secret_key" type="password" value="" autocomplete="new-password" placeholder="<?= $hasStripeSecretKey ? 'Configurada — deixe em branco para manter' : 'sk_test_... ou sk_live_...' ?>">
            <small>Armazenada no servidor; nunca exibida após salva.</small>
        </label>

        <label>
            Webhook Secret
            <input name="stripe_webhook_secret" type="password" value="" autocomplete="new-password" placeholder="<?= $hasStripeWebhookSecret ? 'Configurado — deixe em branco para manter' : 'whsec_...' ?>">
            <small>Usado para validar a assinatura HMAC-SHA256 dos eventos.</small>
        </label>

        <div class="span-2">
            <label style="display: block; margin-bottom: 0.35rem;">URL do Webhook (somente leitura)</label>
            <div style="display: flex; gap: 0.5rem; align-items: center;">
                <input type="text" id="stripe-webhook-url" readonly value="<?= h($stripeWebhookUrl) ?>" style="flex: 1; font-family: monospace; font-size: 0.85rem;">
                <button type="button" class="button secondary" id="copy-stripe-webhook-url">Copiar URL</button>
            </div>
            <small>Cadastre esta URL no Stripe Dashboard → Developers → Webhooks (eventos: <code>checkout.session.completed</code>, <code>invoice.paid</code>, <code>invoice.payment_failed</code>, <code>customer.subscription.updated</code>, <code>customer.subscription.deleted</code>).</small>
        </div>

        <div class="span-2" style="border-top: 1px solid rgba(255,255,255,0.08); padding-top: 1rem; margin-top: 0.25rem;">
            <p class="eyebrow" style="margin-bottom: 0.25rem;">REPASSE DE TAXAS (GROSS-UP)</p>
            <h3 style="margin: 0 0 0.5rem 0; font-size: 1rem;">Repasse da Taxa Stripe (Stripe Fee)</h3>
            <label style="display: flex; align-items: center; gap: 0.6rem; cursor: pointer; margin-bottom: 0.75rem;">
                <input type="checkbox" name="stripe_fee_passthrough_enabled" value="1" <?= $stripeFeePassthroughEnabled ? 'checked' : '' ?> style="width: auto;">
                <span><b>Ativar repasse global da taxa Stripe</b><small style="display: block;">Quando ativo (ou forçado na assinatura), o valor cobrado inclui a taxa via fórmula gross-up para preservar o valor líquido.</small></span>
            </label>
        </div>

        <label>
            Taxa BRL (%)
            <input name="stripe_fee_brl_pct" id="stripe-fee-brl-pct" type="number" step="0.01" min="0" max="99.99" value="<?= decimal_input($stripeFeeBrlPct) ?>">
            <small>Padrão Brasil: 3,99%</small>
        </label>

        <label>
            Taxa fixa BRL (R$)
            <input name="stripe_fee_brl_fixed" id="stripe-fee-brl-fixed" type="number" step="0.01" min="0" value="<?= decimal_input($stripeFeeBrlFixed) ?>">
            <small>Padrão Brasil: R$ 0,39</small>
        </label>

        <label>
            Taxa USD (%)
            <input name="stripe_fee_usd_pct" id="stripe-fee-usd-pct" type="number" step="0.01" min="0" max="99.99" value="<?= decimal_input($stripeFeeUsdPct) ?>">
            <small>Padrão internacional/USD: 4,90%</small>
        </label>

        <label>
            Taxa fixa USD ($)
            <input name="stripe_fee_usd_fixed" id="stripe-fee-usd-fixed" type="number" step="0.01" min="0" value="<?= decimal_input($stripeFeeUsdFixed) ?>">
            <small>Padrão USD: $ 0,30</small>
        </label>

        <div class="span-2" style="background: rgba(255,255,255,0.03); border: 1px solid rgba(255,255,255,0.09); border-radius: 8px; padding: 0.9rem 1rem;" id="stripe-fee-calculator">
            <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.5rem; margin-bottom: 0.75rem;">
                <b style="font-size: 0.9rem;">Simulador de Gross-up em tempo real</b>
                <small class="muted">Fórmula: <code>Total = (Líquido + Fixo) / (1 - %)</code></small>
            </div>
            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 0.75rem; align-items: end;">
                <label style="margin: 0;">
                    Moeda de simulação
                    <select id="stripe-calc-currency">
                        <option value="BRL">BRL (R$)</option>
                        <option value="USD">USD (US$)</option>
                    </select>
                </label>
                <label style="margin: 0;">
                    Valor líquido desejado
                    <input type="number" id="stripe-calc-net" step="0.01" min="0" value="100.00">
                </label>
                <div>
                    <small class="muted" style="display: block;">Taxa Stripe estimada</small>
                    <strong id="stripe-calc-fee">R$ 0,00</strong>
                </div>
                <div>
                    <small class="muted" style="display: block;">Total cobrado do cliente</small>
                    <strong id="stripe-calc-gross" style="color: #10b981;">R$ 0,00</strong>
                </div>
            </div>
        </div>

        <footer class="span-2" style="display: flex; gap: 0.75rem; flex-wrap: wrap; align-items: center;">
            <button class="button primary">Salvar configurações Stripe</button>
        </footer>
    </form>

    <form method="post" style="margin-top: 0.75rem; display: inline-block;">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="test_stripe_connection">
        <input type="hidden" name="_return" value="?page=settings#stripe">
        <button class="button secondary">🔌 Testar Conexão Stripe</button>
    </form>
</section>
<script>
(() => {
    const copyBtn = document.getElementById('copy-stripe-webhook-url');
    const urlInput = document.getElementById('stripe-webhook-url');
    if (copyBtn && urlInput) {
        copyBtn.addEventListener('click', async () => {
            const val = urlInput.value;
            let copied = false;
            if (navigator.clipboard && window.isSecureContext) {
                try {
                    await navigator.clipboard.writeText(val);
                    copied = true;
                } catch (_) {}
            }
            if (!copied) {
                urlInput.select();
                urlInput.setSelectionRange(0, val.length);
                try { copied = document.execCommand('copy'); } catch (_) {}
            }
            const prev = copyBtn.textContent;
            copyBtn.textContent = copied ? '✓ Copiado!' : 'Selecione e copie';
            setTimeout(() => { copyBtn.textContent = prev; }, 2200);
        });
    }

    const currEl = document.getElementById('stripe-calc-currency');
    const netEl = document.getElementById('stripe-calc-net');
    const brlPctEl = document.getElementById('stripe-fee-brl-pct');
    const brlFixedEl = document.getElementById('stripe-fee-brl-fixed');
    const usdPctEl = document.getElementById('stripe-fee-usd-pct');
    const usdFixedEl = document.getElementById('stripe-fee-usd-fixed');
    const feeOut = document.getElementById('stripe-calc-fee');
    const grossOut = document.getElementById('stripe-calc-gross');

    const formatMoney = (val, cur) => {
        const prefix = cur === 'USD' ? 'US$ ' : 'R$ ';
        return prefix + val.toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    };

    const recalc = () => {
        if (!currEl || !netEl || !feeOut || !grossOut) return;
        const cur = currEl.value === 'USD' ? 'USD' : 'BRL';
        const net = Math.max(0, parseFloat(netEl.value || '0') || 0);
        const pctRaw = parseFloat((cur === 'USD' ? usdPctEl?.value : brlPctEl?.value) || '0') || 0;
        const fixed = Math.max(0, parseFloat((cur === 'USD' ? usdFixedEl?.value : brlFixedEl?.value) || '0') || 0);
        const pct = Math.min(0.9999, Math.max(0, pctRaw / 100));

        if (net <= 0) {
            feeOut.textContent = formatMoney(0, cur);
            grossOut.textContent = formatMoney(0, cur);
            return;
        }
        const netCents = Math.round(net * 100);
        const totalCents = Math.round(((net + fixed) / (1 - pct)) * 100);
        const feeCents = Math.max(0, totalCents - netCents);
        feeOut.textContent = formatMoney(feeCents / 100, cur);
        grossOut.textContent = formatMoney(totalCents / 100, cur);
    };

    [currEl, netEl, brlPctEl, brlFixedEl, usdPctEl, usdFixedEl].forEach((el) => {
        el?.addEventListener('input', recalc);
        el?.addEventListener('change', recalc);
    });
    recalc();
})();
</script>
<?php
    $tg = (new \App\Services\TelegramService($db))->getSettings();
    $tgHasToken = trim($tg['telegram_bot_token']) !== '';
    $tgEnabled = $tg['telegram_enabled'] === '1';
    $tgReady = $tgEnabled && $tgHasToken && trim($tg['telegram_chat_id']) !== '';
?>
<section class="card settings-card" id="telegram">
    <div class="settings-heading">
        <span class="settings-icon">✈</span>
        <div>
            <p class="eyebrow">NOTIFICAÇÕES EM TEMPO REAL</p>
            <h2>Telegram · Alertas de pagamentos</h2>
            <p>Receba mensagens detalhadas a cada pagamento aprovado, falha, recusa, estorno, contestação ou mudança de assinatura.</p>
        </div>
        <span class="badge <?= $tgReady ? 'success' : 'muted' ?>"><?= $tgReady ? 'Ativo' : 'Desativado' ?></span>
    </div>

    <div style="background: rgba(14, 165, 233, 0.08); border: 1px solid rgba(14, 165, 233, 0.28); border-radius: 8px; padding: 0.9rem 1rem; margin-bottom: 1.25rem; font-size: 0.86rem; line-height: 1.45;">
        <strong style="display:block;margin-bottom:0.35rem;">Como configurar (2 minutos)</strong>
        <ol style="margin:0;padding-left:1.2rem;display:flex;flex-direction:column;gap:0.25rem;">
            <li>No Telegram, abra <b>@BotFather</b>, envie <code>/newbot</code> e copie o <b>token</b> do bot.</li>
            <li>Cole o token abaixo e clique em <b>Salvar</b>.</li>
            <li>Abra o seu bot no Telegram e envie <code>/start</code> (para grupo/canal: adicione o bot e envie uma mensagem).</li>
            <li>Clique em <b>Detectar Chat ID</b>, ative as notificações e envie uma <b>mensagem de teste</b>.</li>
        </ol>
    </div>

    <form method="post" class="form-grid">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save_telegram_settings">
        <input type="hidden" name="_return" value="?page=settings#telegram">

        <label style="display:flex;align-items:center;gap:0.6rem;cursor:pointer;" class="span-2">
            <input type="checkbox" name="telegram_enabled" value="1" <?= $tgEnabled ? 'checked' : '' ?> style="width:auto;">
            <span><b>Ativar notificações no Telegram</b><small style="display:block;">Quando desligado, nenhuma mensagem é enviada.</small></span>
        </label>

        <label>
            Token do Bot
            <input name="telegram_bot_token" type="password" value="" autocomplete="new-password" placeholder="<?= $tgHasToken ? 'Configurado — deixe em branco para manter' : '123456789:AAxxxxxxxxxxxxxxxx' ?>">
            <small>Armazenado no servidor; nunca exibido após salvo.</small>
        </label>

        <label>
            Chat ID (usuário, grupo ou canal)
            <input name="telegram_chat_id" value="<?= h($tg['telegram_chat_id']) ?>" autocomplete="off" placeholder="Ex.: 123456789 ou -1001234567890">
            <small>Use o botão “Detectar Chat ID” para preencher automaticamente.</small>
        </label>

        <div class="span-2" style="border-top:1px solid rgba(255,255,255,0.08);padding-top:1rem;">
            <p class="eyebrow" style="margin-bottom:0.5rem;">O QUE NOTIFICAR</p>
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:0.6rem;">
                <label style="display:flex;gap:0.55rem;align-items:flex-start;cursor:pointer;"><input type="checkbox" name="telegram_notify_success" value="1" <?= $tg['telegram_notify_success'] === '1' ? 'checked' : '' ?> style="width:auto;margin-top:3px;"><span>✅ <b>Pagamentos aprovados</b><small style="display:block;">Novas assinaturas, renovações, cobranças únicas e lançamentos manuais.</small></span></label>
                <label style="display:flex;gap:0.55rem;align-items:flex-start;cursor:pointer;"><input type="checkbox" name="telegram_notify_failure" value="1" <?= $tg['telegram_notify_failure'] === '1' ? 'checked' : '' ?> style="width:auto;margin-top:3px;"><span>❌ <b>Falhas e recusas</b><small style="display:block;">Cartão recusado, erro, 3D Secure pendente, motivo e nova tentativa.</small></span></label>
                <label style="display:flex;gap:0.55rem;align-items:flex-start;cursor:pointer;"><input type="checkbox" name="telegram_notify_refund" value="1" <?= $tg['telegram_notify_refund'] === '1' ? 'checked' : '' ?> style="width:auto;margin-top:3px;"><span>↩️ <b>Estornos</b><small style="display:block;">Reembolsos totais ou parciais.</small></span></label>
                <label style="display:flex;gap:0.55rem;align-items:flex-start;cursor:pointer;"><input type="checkbox" name="telegram_notify_subscription" value="1" <?= $tg['telegram_notify_subscription'] === '1' ? 'checked' : '' ?> style="width:auto;margin-top:3px;"><span>⚠️ <b>Assinaturas</b><small style="display:block;">Cancelamento, atraso, pausa ou cancelamento agendado.</small></span></label>
                <label style="display:flex;gap:0.55rem;align-items:flex-start;cursor:pointer;"><input type="checkbox" name="telegram_notify_other" value="1" <?= $tg['telegram_notify_other'] === '1' ? 'checked' : '' ?> style="width:auto;margin-top:3px;"><span>🚨 <b>Outros alertas</b><small style="display:block;">Contestações (chargeback), checkouts expirados e pendências.</small></span></label>
            </div>
        </div>

        <footer class="span-2" style="display:flex;gap:0.75rem;flex-wrap:wrap;align-items:center;">
            <button class="button primary">Salvar configurações Telegram</button>
        </footer>
    </form>

    <div style="display:flex;gap:0.6rem;flex-wrap:wrap;margin-top:0.75rem;">
        <form method="post" style="margin:0;"><?= csrf_field() ?><input type="hidden" name="action" value="test_telegram_bot"><input type="hidden" name="_return" value="?page=settings#telegram"><button class="button secondary">🔌 Testar Bot</button></form>
        <form method="post" style="margin:0;"><?= csrf_field() ?><input type="hidden" name="action" value="detect_telegram_chat"><input type="hidden" name="_return" value="?page=settings#telegram"><button class="button secondary">🔎 Detectar Chat ID</button></form>
        <form method="post" style="margin:0;"><?= csrf_field() ?><input type="hidden" name="action" value="send_telegram_test"><input type="hidden" name="_return" value="?page=settings#telegram"><button class="button secondary">📨 Enviar mensagem de teste</button></form>
    </div>
<?php /* fim card telegram */ ?>
</section>
<?php endif; ?>
<section class="card settings-card" id="profile"><div class="settings-heading"><span class="settings-icon">♙</span><div><p class="eyebrow">CONTA</p><h2>Meu perfil</h2><p>Atualize seus dados de acesso.</p></div></div><form method="post" class="form-grid"><?= csrf_field() ?><input type="hidden" name="action" value="save_profile"><label>Nome<input name="name" required value="<?= h($user['name']) ?>"></label><label>E-mail<input name="email" type="email" required value="<?= h($user['email']) ?>"></label><label class="span-2">Nova senha<input name="password" type="password" minlength="8" placeholder="Deixe em branco para não alterar"></label><footer class="span-2"><button class="button primary">Atualizar perfil</button></footer></form></section>
<?php if($auth->isAdmin()): ?><section class="card settings-card" id="users"><div class="settings-heading"><span class="settings-icon">♙</span><div><p class="eyebrow">EQUIPE</p><h2>Usuários e permissões</h2><p>Admin configura tudo; gestor lança dados; visualizador apenas consulta.</p></div></div><div class="user-list"><?php foreach($users as $item): ?><div><span class="avatar-sm"><?= h(mb_strtoupper(mb_substr($item['name'],0,1))) ?></span><span><b><?= h($item['name']) ?></b><small><?= h($item['email']) ?> · Último acesso <?= datetime_br($item['last_login_at']) ?></small></span><span class="badge <?= $item['active']?'success':'muted' ?>"><?= h(['admin'=>'Administrador','manager'=>'Gestor','viewer'=>'Visualizador'][$item['role']]) ?></span><?php if((int)$item['id']!==(int)$user['id']): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="toggle_user"><input type="hidden" name="id" value="<?= (int)$item['id'] ?>"><button class="text-button"><?= $item['active']?'Desativar':'Ativar' ?></button></form><?php endif; ?></div><?php endforeach; ?></div><details class="add-user"><summary class="button secondary">＋ Adicionar usuário</summary><form method="post" class="form-grid"><?= csrf_field() ?><input type="hidden" name="action" value="save_user"><label>Nome<input name="name" required></label><label>E-mail<input name="email" type="email" required></label><label>Senha inicial<input name="password" type="password" minlength="8" required></label><label>Perfil<select name="role"><option value="manager">Gestor</option><option value="viewer">Visualizador</option><option value="admin">Administrador</option></select></label><footer class="span-2"><button class="button primary">Criar acesso</button></footer></form></details></section>
<section class="card settings-card" id="audit"><div class="settings-heading"><span class="settings-icon">⌁</span><div><p class="eyebrow">SEGURANÇA</p><h2>Atividade recente</h2><p>Trilha das últimas alterações realizadas.</p></div></div><div class="audit-list"><?php if(!$logs): ?><div class="empty-mini">Nenhuma atividade registrada.</div><?php endif; ?><?php foreach($logs as $log): ?><div><span><?= h(mb_strtoupper(mb_substr($log['user_name']?:'S',0,1))) ?></span><p><b><?= h($log['user_name']?:'Sistema') ?></b> · <?= h($log['action']) ?> em <?= h($log['entity_type']) ?><?= $log['entity_id']?' #'.(int)$log['entity_id']:'' ?><small><?= datetime_br($log['created_at']) ?> · <?= h($log['ip_address']) ?></small></p></div><?php endforeach; ?></div></section><?php endif; ?>
</div></div>
</div></div>
