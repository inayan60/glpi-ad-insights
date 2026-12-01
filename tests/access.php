<?php
// Isolated authorization fixtures. No real sessions, credentials, DB or network.
define('UPDATE', 2);
define('GLPI_CONFIG_DIR', '/nonexistent-adconsulta-access-fixture');
class Config {
    public static $ids = '[7]';
    public static function getConfigurationValues($context) { return ['allowed_profiles_json' => self::$ids]; }
}
class Session {
    public static $login = 42;
    public static $admin = false;
    public static function getLoginUserID() { return self::$login; }
    public static function haveRight($key, $level) { return self::$admin; }
}
require dirname(__DIR__) . '/adconsulta/inc/service.php';
$count = 0;
function check($condition) { global $count; if (!$condition) throw new RuntimeException('Access check failed: ' . $count); $count++; }
$_SESSION = ['glpiactiveprofile' => ['interface' => 'central', 'id' => 7]];
check(PluginAdconsultaService::canUse());
check(!PluginAdconsultaSettings::canConfigure());
foreach (['save', 'test'] as $method) {
    $denied = false;
    try { PluginAdconsultaSettings::$method([]); } catch (RuntimeException $e) { $denied = true; }
    check($denied);
}
$_SESSION['glpiactiveprofile']['id'] = 8;
check(!PluginAdconsultaService::canUse());
Session::$admin = true;
check(PluginAdconsultaService::canUse());
check(PluginAdconsultaSettings::canConfigure());
Config::$ids = '[]';
check(PluginAdconsultaService::canUse());
Session::$admin = false;
check(!PluginAdconsultaService::canUse());
Config::$ids = '[7]';
$_SESSION['glpiactiveprofile'] = ['interface' => 'helpdesk', 'id' => 7];
check(!PluginAdconsultaService::canUse());
check(!PluginAdconsultaSettings::canConfigure());
$_SESSION['glpiactiveprofile']['interface'] = 'central'; Session::$login = 0;
check(!PluginAdconsultaService::canUse());
check(!PluginAdconsultaSettings::canConfigure());
echo 'ACCESS_TESTS_PASS ' . $count . "\n";
