<?php
class PluginAdconsultaMenu extends CommonGLPI
{
    public static function getTypeName($nb = 0) { return 'Consulta AD'; }
    public static function getMenuName() { return 'Consulta AD'; }
    public static function getMenuContent()
    {
        if (!PluginAdconsultaService::canUse()) { return []; }
        $base = method_exists('Plugin', 'getWebDir') ? '/' . trim(Plugin::getWebDir('adconsulta', false), '/') : '/plugins/adconsulta';
        return ['title' => 'Consulta AD', 'page' => $base . '/front/index.php', 'icon' => 'ti ti-key'];
    }
}
