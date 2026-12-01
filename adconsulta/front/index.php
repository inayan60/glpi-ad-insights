<?php
require __DIR__ . '/bootstrap.php';
if (!PluginAdconsultaService::canUse()) { http_response_code(403); exit('Seu perfil não tem acesso às consultas.'); }
if (empty($_SESSION['adconsulta_csrf'])) { $_SESSION['adconsulta_csrf'] = bin2hex(random_bytes(32)); }
Html::header('Consulta AD', $_SERVER['PHP_SELF'], 'tools', 'PluginAdconsultaMenu');
$root = method_exists('Plugin', 'getWebDir') ? rtrim(Plugin::getWebDir('adconsulta'), '/') : rtrim($CFG_GLPI['root_doc'], '/') . '/plugins/adconsulta';
$asset = version_compare(GLPI_VERSION, '11.0.0', '>=') ? '' : '/public';
$e = static function ($s) { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); };
?>
<link rel="stylesheet" href="<?= $e($root . $asset) ?>/css/consulta.css?v=0.3.1">
<main class="adconsulta" data-api="<?= $e($root) ?>/front/api.php" data-download="<?= $e($root) ?>/front/download.php" data-csrf="<?= $e($_SESSION['adconsulta_csrf']) ?>" data-ready="<?= PluginAdconsultaService::ready() ? '1' : '0' ?>">
    <header class="adc-heading">
        <div class="adc-title-row"><h1>Consulta AD</h1><?php if (PluginAdconsultaSettings::canConfigure()) { ?><a class="btn btn-outline-secondary" href="<?= $e($root) ?>/front/config.php">Configurações</a><?php } ?></div>
        <p class="text-muted">Consulte a situação da conta no AD ou gere um relatório de expiração.</p>
    </header>
    <?php if (!PluginAdconsultaService::ready()) { ?>
        <div class="alert alert-warning" role="status">Integração pendente. A TI precisa configurar o acesso ao Jenkins antes da primeira consulta.</div>
    <?php } ?>
    <nav class="nav nav-tabs adc-tabs" role="tablist" aria-label="Tipo de consulta">
        <button class="nav-link active" id="adc-tab-single" type="button" role="tab" aria-controls="adc-panel-single" aria-selected="true">Consultar usuário</button>
        <button class="nav-link" id="adc-tab-report" type="button" role="tab" aria-controls="adc-panel-report" aria-selected="false" tabindex="-1">Relatório de usuários</button>
    </nav>
    <div id="adc-status" class="adc-status" role="status" aria-live="polite" hidden></div>
    <div id="adc-panel-single" role="tabpanel" aria-labelledby="adc-tab-single">
    <form id="adc-form" class="adc-form" novalidate>
        <div class="adc-field">
            <label class="form-label" for="adc-username">Login do usuário</label>
            <input class="form-control" id="adc-username" name="username" placeholder="nome.sobrenome" maxlength="64" autocomplete="off" autocapitalize="none" spellcheck="false" aria-describedby="adc-help adc-validation" required <?= PluginAdconsultaService::ready() ? '' : 'disabled' ?>>
            <small id="adc-help" class="form-hint">Use o login do AD, sem domínio ou @. Não é necessário informar senha.</small>
            <span id="adc-validation" class="text-danger" role="alert"></span>
        </div>
        <button type="submit" class="btn btn-primary" id="adc-submit" <?= PluginAdconsultaService::ready() ? '' : 'disabled' ?>>Consultar conta</button>
    </form>
    <section id="adc-result" class="adc-result" aria-labelledby="adc-name" hidden>
        <header class="adc-result-heading"><div><h2 id="adc-name"></h2><span id="adc-login" class="text-muted"></span></div><span id="adc-enabled" class="badge"></span></header>
        <section class="adc-group" aria-labelledby="adc-account-title">
            <h3 id="adc-account-title">Situação da conta</h3>
            <dl class="adc-dates"><div><dt>Conta bloqueada</dt><dd id="adc-locked"></dd></div><div><dt>Expiração da senha</dt><dd id="adc-expiry"></dd></div></dl>
            <p id="adc-note" class="alert alert-info" hidden></p>
        </section>
        <section class="adc-group" aria-labelledby="adc-activity-title">
            <h3 id="adc-activity-title">Acesso recente</h3>
            <dl class="adc-dates"><div><dt>Último logon registrado no DC</dt><dd id="adc-logon"></dd></div><div><dt>Último erro de senha registrado no DC</dt><dd id="adc-bad-password"></dd></div></dl>
        </section>
        <section class="adc-group" aria-labelledby="adc-history-title">
            <h3 id="adc-history-title">Senha e bloqueio</h3>
            <dl class="adc-dates"><div><dt>Última alteração da senha</dt><dd id="adc-last"></dd></div><div id="adc-lockout-field" hidden><dt>Data de bloqueio retida no AD</dt><dd id="adc-lockout"></dd></div></dl>
            <p id="adc-lockout-note" class="form-hint" hidden>O AD pode limpar a data do bloqueio. Este campo não representa um histórico de eventos.</p>
        </section>
        <details class="adc-provenance"><summary>Origem e limites dos dados</summary><p id="adc-source" class="form-hint"></p></details>
        <footer class="adc-meta text-muted"><span id="adc-queried"></span><span id="adc-reference"></span></footer>
    </section>
    </div>
    <div id="adc-panel-report" role="tabpanel" aria-labelledby="adc-tab-report" hidden>
        <form id="adc-report-form" class="adc-report-form">
            <p>Usuários ativos com expiração de senha habilitada, ordenados pelo vencimento. Contas sem data aplicável aparecem no final.</p>
            <button class="btn btn-primary" id="adc-report-submit" type="submit" <?= PluginAdconsultaService::ready() ? '' : 'disabled' ?>>Gerar relatório</button>
        </form>
        <section id="adc-report" class="adc-result" aria-labelledby="adc-report-title" hidden>
            <header class="adc-title-row"><div><h2 id="adc-report-title">Relatório de expiração</h2><p id="adc-report-meta" class="text-muted"></p></div><button type="button" class="btn btn-outline-secondary" id="adc-csv">Exportar CSV</button></header>
            <label class="form-label" for="adc-filter">Filtrar por nome ou login</label>
            <input type="search" id="adc-filter" class="form-control adc-filter" autocomplete="off" placeholder="Digite para filtrar a lista">
            <div class="adc-table-wrap" tabindex="0" role="region" aria-label="Tabela do relatório; deslize horizontalmente em telas pequenas"><table class="table table-vcenter adc-table"><caption class="visually-hidden">Usuários ativos com expiração de senha habilitada</caption><thead><tr><th scope="col">Nome</th><th scope="col">Login</th><th scope="col">Última alteração</th><th scope="col">Expiração</th><th scope="col">Situação</th></tr></thead><tbody id="adc-rows"></tbody></table></div>
            <nav class="adc-pagination" aria-label="Páginas do relatório"><button type="button" class="btn btn-outline-secondary" id="adc-prev">Anterior</button><span id="adc-page" role="status" aria-live="polite"></span><button type="button" class="btn btn-outline-secondary" id="adc-next">Próxima</button></nav>
            <p class="form-hint">O CSV contém o relatório completo, não apenas a página ou o filtro exibido.</p>
        </section>
    </div>
    <p class="adc-footnote text-muted">Somente leitura. Nenhuma senha ou configuração da conta será alterada.<br>Datas exibidas no fuso de Brasília (America/Sao_Paulo). A última alteração pode ter sido feita pelo usuário ou por um administrador.</p>
</main>
<script src="<?= $e($root . $asset) ?>/js/consulta.js?v=0.3.1" defer></script>
<?php Html::footer(); ?>
