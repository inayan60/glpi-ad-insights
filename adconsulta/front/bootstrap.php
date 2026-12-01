<?php
// GLPI 10 bootstraps legacy scripts; 11/12 bootstrap through their front controller.
if (!defined('GLPI_VERSION') || version_compare(GLPI_VERSION, '11.0.0', '<')) {
    require_once dirname(__DIR__, 3) . '/inc/includes.php';
}
require_once dirname(__DIR__) . '/inc/service.php';
Session::checkLoginUser();
if (!Plugin::isPluginActive('adconsulta') || (!PluginAdconsultaService::canUse() && !PluginAdconsultaSettings::canConfigure())) {
    http_response_code(403);
    exit('Seu perfil não tem acesso à Consulta AD.');
}
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
