<?php
/** AD Consulta — GPL-3.0-or-later. */
function plugin_init_adconsulta()
{
    global $PLUGIN_HOOKS;
    $PLUGIN_HOOKS['csrf_compliant']['adconsulta'] = true;
    $PLUGIN_HOOKS['config_page']['adconsulta'] = 'front/config.php';
    require_once __DIR__ . '/inc/service.php';
    if (Session::getLoginUserID() && PluginAdconsultaService::canUse()) {
        $PLUGIN_HOOKS['menu_toadd']['adconsulta'] = ['tools' => 'PluginAdconsultaMenu'];
        Plugin::registerClass('PluginAdconsultaMenu');
    }
    if (method_exists('Glpi\\Http\\Firewall', 'addPluginStrategyForLegacyScripts')) {
        \Glpi\Http\Firewall::addPluginStrategyForLegacyScripts(
            'adconsulta', '#^/front/(index|api|config|download)\\.php$#',
            \Glpi\Http\Firewall::STRATEGY_CENTRAL_ACCESS
        );
    }
}
function plugin_version_adconsulta()
{
    return [
        'name' => 'Consulta AD', 'version' => '0.3.1',
        'author' => 'Inayan Eufrasio', 'license' => 'GPLv3+', 'homepage' => '',
        'requirements' => ['glpi' => ['min' => '10.0.0', 'max' => '12.0.99']],
    ];
}
function plugin_adconsulta_check_prerequisites()
{
    return version_compare(GLPI_VERSION, '10.0.0', '>=')
        && version_compare(GLPI_VERSION, '13.0.0', '<') && extension_loaded('curl');
}
function plugin_adconsulta_check_config($verbose = false) { return true; }
