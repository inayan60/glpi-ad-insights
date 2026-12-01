<?php
require __DIR__ . '/bootstrap.php';
require_once dirname(__DIR__) . '/inc/settings.php';
if (!PluginAdconsultaSettings::canConfigure()) {
    http_response_code(403);
    exit('Seu perfil não pode configurar a integração.');
}
if (empty($_SESSION['adconsulta_csrf'])) {
    $_SESSION['adconsulta_csrf'] = bin2hex(random_bytes(32));
}
try {
    $values = PluginAdconsultaSettings::publicValues();
    $profiles = PluginAdconsultaSettings::availableProfiles();
} catch (Throwable $e) {
    http_response_code(503);
    exit('Não foi possível ler a configuração protegida da integração.');
}
Html::header('Configuração da Consulta AD', $_SERVER['PHP_SELF'], 'tools', 'PluginAdconsultaMenu');
$root = method_exists('Plugin', 'getWebDir') ? rtrim(Plugin::getWebDir('adconsulta'), '/') : rtrim($CFG_GLPI['root_doc'], '/') . '/plugins/adconsulta';
$asset = version_compare(GLPI_VERSION, '11.0.0', '>=') ? '' : '/public';
$e = static function ($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); };
?>
<link rel="stylesheet" href="<?= $e($root . $asset) ?>/css/consulta.css?v=0.3.1">
<main class="adconsulta adconsulta-settings" data-api="<?= $e($root) ?>/front/api.php" data-csrf="<?= $e($_SESSION['adconsulta_csrf']) ?>">
    <header class="adc-heading">
        <h1>Configuração da Consulta AD</h1>
        <p>Defina o acesso ao Jenkins usado nas consultas ao Active Directory.</p>
    </header>
    <p class="alert alert-warning">Alterar a URL não migra o agente nem o job do Jenkins. Prepare o destino e teste a conexão antes de salvar.</p>
    <form id="adc-settings-form" class="adc-settings-form" autocomplete="off">
        <div class="adc-field mb-3">
            <label class="form-label" for="adc-jenkins-url">URL do Jenkins</label>
            <input class="form-control" id="adc-jenkins-url" name="jenkins_url" type="url" value="<?= $e($values['jenkins_url']) ?>" maxlength="2048" placeholder="https://jenkins.example.invalid/jenkins" autocomplete="off" spellcheck="false" required aria-describedby="adc-url-help">
            <small class="form-hint" id="adc-url-help">Use HTTPS, sem credenciais, parâmetros ou fragmentos.</small>
        </div>
        <div class="adc-field mb-3">
            <label class="form-label" for="adc-jenkins-user">Usuário Jenkins</label>
            <input class="form-control" id="adc-jenkins-user" name="jenkins_user" value="<?= $e($values['jenkins_user']) ?>" maxlength="128" autocomplete="off" autocapitalize="none" spellcheck="false" required>
        </div>
        <div class="adc-field mb-3">
            <label class="form-label" for="adc-jenkins-token">Token Jenkins</label>
            <input class="form-control" id="adc-jenkins-token" name="jenkins_token" type="password" maxlength="256" autocomplete="new-password" spellcheck="false" aria-describedby="adc-token-state adc-token-help">
            <small class="form-hint" id="adc-token-state"><?= $values['token_configured'] ? 'Token configurado.' : 'Nenhum token configurado.' ?></small>
            <small class="form-hint" id="adc-token-help">Deixe em branco para manter o token atual. O token salvo nunca é exibido; no banco, fica cifrado com a chave do GLPI.</small>
        </div>
        <div class="adc-field mb-3">
            <label class="form-label" for="adc-job">Job Jenkins</label>
            <input class="form-control" id="adc-job" name="job" value="<?= $e($values['job']) ?>" autocomplete="off" spellcheck="false" required aria-describedby="adc-job-help">
            <small class="form-hint" id="adc-job-help">Nome do job ou caminho de pastas, por exemplo: TI/Consulta-AD.</small>
        </div>
        <div class="adc-field mb-3">
            <label class="form-label" for="adc-wait-seconds">Tempo de espera da consulta (segundos)</label>
            <input class="form-control" id="adc-wait-seconds" name="wait_seconds" type="number" min="30" max="600" step="1" value="<?= $e($values['wait_seconds']) ?>" required aria-describedby="adc-wait-help">
            <small class="form-hint" id="adc-wait-help">De 30 a 600 segundos. Não altera o timeout HTTP nem cancela execuções no Jenkins.</small>
        </div>
        <fieldset class="adc-field mb-3">
            <legend class="form-label">Perfis autorizados a consultar</legend>
            <p class="form-hint">Marque quem pode consultar usuários, gerar relatórios e exportar CSV. Administradores com permissão de configuração continuam com acesso. Nenhum perfil marcado mantém o acesso somente administrativo.</p>
            <?php foreach ($profiles as $profile) { ?>
                <label class="form-check">
                    <input class="form-check-input" type="checkbox" name="allowed_profiles[]" value="<?= $e($profile['id']) ?>" <?= in_array($profile['id'], $values['allowed_profiles'], true) ? 'checked' : '' ?>>
                    <span class="form-check-label"><?= $e($profile['name']) ?></span>
                </label>
            <?php } ?>
            <p class="form-hint">Vale o perfil ativo na sessão, na interface padrão. Esta seleção não libera as configurações da integração.</p>
        </fieldset>
        <div class="adc-settings-actions">
            <button type="submit" class="btn btn-primary" id="adc-settings-save">Salvar configurações</button>
            <button type="button" class="btn btn-outline-secondary" id="adc-settings-test">Testar conexão</button>
        </div>
    </form>
    <div id="adc-settings-status" class="adc-status" role="status" aria-live="polite" aria-atomic="true" hidden></div>
    <noscript><p class="alert alert-warning">Ative o JavaScript para salvar ou testar as configurações.</p></noscript>
    <p class="adc-footnote">O teste consulta apenas os dados do job: não executa consultas ao AD nem salva alterações. Os perfis são salvos neste GLPI e têm prioridade sobre a lista do arquivo opcional da integração.</p>
    <p><a href="<?= $e($root) ?>/front/index.php">Voltar para Consulta AD</a></p>
</main>
<script src="<?= $e($root . $asset) ?>/js/config.js?v=0.3.1" defer></script>
<?php Html::footer(); ?>
