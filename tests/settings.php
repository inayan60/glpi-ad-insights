<?php
/** Isolated CLI fixture: no GLPI bootstrap, real config, secrets, database or network. */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Fixture disponível somente via CLI.');
}
require_once dirname(__DIR__) . '/adconsulta/inc/settings.php';
$checks = 0;
function check($condition, $label)
{
    global $checks;
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $label);
    }
    $checks++;
}
function rejects($callback, $label)
{
    try {
        $callback();
    } catch (Throwable $e) {
        check(strpos($e->getMessage(), 'fixture-secret') === false, $label . ': no secret in exception');
        return;
    }
    throw new RuntimeException('FAIL: ' . $label);
}
check(PluginAdconsultaSettings::overrides() === [], 'service fixture without Config');
// Conditional declarations deliberately occur AFTER the no-Config compatibility check.
if (!class_exists('Config')) {
    class Config
    {
        public static $values = [];
        public static $writes = 0;
        public static $fail = false;
        public static function getConfigurationValues($context)
        {
            check($context === 'plugin:adconsulta', 'native namespace read');
            if (self::$fail) throw new RuntimeException('fixture-secret backend error');
            return self::$values;
        }
        public static function setConfigurationValues($context, $values)
        {
            check($context === 'plugin:adconsulta', 'native namespace write');
            self::$writes++;
            self::$values = array_replace(self::$values, $values);
            return true;
        }
    }
}
if (!class_exists('GLPIKey')) {
    // NOT cryptography: deterministic test double for the GLPIKey string contract only.
    class GLPIKey
    {
        public function encrypt($value) { return 'fixture-cipher:' . bin2hex(strrev($value)); }
        public function decrypt($value) { return strrev(hex2bin(substr($value, strlen('fixture-cipher:')))); }
    }
}
if (!defined('UPDATE')) define('UPDATE', 2);
class Session
{
    public static $login = 42;
    public static $right = true;
    public static function getLoginUserID() { return self::$login; }
    public static function haveRight($right, $level)
    {
        check($right === 'config' && $level === UPDATE, 'config UPDATE permission');
        return self::$right;
    }
}
class Profile
{
    public function find($criteria, $order)
    {
        check($criteria === ['interface' => 'central'] && $order === 'name ASC', 'only central profiles listed');
        return [['id' => 4, 'name' => 'Admin fixture'], ['id' => 7, 'name' => 'Technician fixture']];
    }
}
class PluginAdconsultaService
{
    public static $fallback = [
        'jenkins_url' => 'https://jenkins.example.invalid/jenkins', 'jenkins_user' => 'glpi',
        'jenkins_token' => 'fixture-secret:KeepCase!9', 'job' => 'TI/Consulta-AD',
        'wait_seconds' => 180, 'allowed_profiles' => [4, 7],
    ];
    public static $calls = [];
    public static $response = ['code' => 200, 'body' => '{"name":"Consulta-AD","buildable":true}'];
    public static $fail = false;
    public static function config() { return array_replace(self::$fallback, PluginAdconsultaSettings::overrides()); }
    public static function http($path, $data = null, $allow404 = false, $config = null)
    {
        self::$calls[] = [$path, $data, $allow404, $config];
        if (self::$fail) throw new RuntimeException('fixture-secret upstream response');
        return self::$response;
    }
}
$_SESSION = ['glpiactiveprofile' => ['interface' => 'central']];
$current = PluginAdconsultaService::$fallback;
$valid = PluginAdconsultaSettings::validate([], $current);
check($valid['jenkins_token'] === $current['jenkins_token'], 'omitted token preserves current');
check(PluginAdconsultaSettings::validate(['jenkins_token' => ''], $current)['jenkins_token'] === $current['jenkins_token'], 'blank token preserves current');
$new = 'fixture-secret:NewCase!9';
check(PluginAdconsultaSettings::validate(['jenkins_token' => $new], $current)['jenkins_token'] === $new, 'token never normalized');
check(PluginAdconsultaSettings::validate(['jenkins_url' => 'HTTPS://jenkins.example.invalid/base///', 'jenkins_user' => ' glpi ', 'wait_seconds' => '600'], $current)['jenkins_url'] === 'https://jenkins.example.invalid/base', 'URL normalization');
check(PluginAdconsultaSettings::validate(['wait_seconds' => 30], $current)['wait_seconds'] === 30, 'lower wait boundary');
foreach (['http://jenkins.example.invalid', 'https://user:pass@jenkins.example.invalid', 'https://user@jenkins.example.invalid', 'https://jenkins.example.invalid?x=1', 'https://jenkins.example.invalid#x', 'https://jenkins.example.invalid/../admin', 'https://jenkins.example.invalid/a/./b', 'https://jenkins.example.invalid/%2e%2e/admin', 'https://jenkins.example.invalid/%252e%252e/admin', 'https://jenkins.example.invalid/%5cadmin', "https://jenkins.example.invalid\\admin", "https://jenkins.example.invalid/\nadmin", 'https://jenkins.example.invalid/%0dadmin', 'https://', '//jenkins.example.invalid', 'https://jenkins.example.invalid:99999'] as $url) {
    rejects(function () use ($url, $current) { PluginAdconsultaSettings::validate(['jenkins_url' => $url], $current); }, 'unsafe URL rejected');
}
foreach (['', 'bad:user', "bad\nuser", str_repeat('u', 129), []] as $user) {
    rejects(function () use ($user, $current) { PluginAdconsultaSettings::validate(['jenkins_user' => $user], $current); }, 'invalid user rejected');
}
foreach (['../job', '/job', 'job/', 'a//b', 'job space', 'job?x', []] as $job) {
    rejects(function () use ($job, $current) { PluginAdconsultaSettings::validate(['job' => $job], $current); }, 'invalid job rejected');
}
foreach ([29, 601, 30.0, '30.0', '3e2', ' 30', true, []] as $wait) {
    rejects(function () use ($wait, $current) { PluginAdconsultaSettings::validate(['wait_seconds' => $wait], $current); }, 'invalid wait rejected');
}
foreach ([' ', ' token', 'token ', "token\n", "token\0", str_repeat('x', 257), []] as $token) {
    rejects(function () use ($token, $current) { PluginAdconsultaSettings::validate(['jenkins_token' => $token], $current); }, 'invalid token rejected');
}
rejects(function () { PluginAdconsultaSettings::validate([], []); }, 'required URL on empty config');
check(PluginAdconsultaSettings::canConfigure(), 'central administrator allowed');
foreach (['logged-out', 'helpdesk', 'no-right'] as $denial) {
    Session::$login = $denial === 'logged-out' ? 0 : 42;
    Session::$right = $denial !== 'no-right';
    $_SESSION['glpiactiveprofile']['interface'] = $denial === 'helpdesk' ? 'helpdesk' : 'central';
    check(!PluginAdconsultaSettings::canConfigure(), 'unauthorized profile denied');
    rejects(function () { PluginAdconsultaSettings::save([]); }, 'save denied');
    rejects(function () { PluginAdconsultaSettings::test([]); }, 'test denied');
}
check(Config::$writes === 0 && PluginAdconsultaService::$calls === [], 'denials have no writes or HTTP');
Session::$login = 42; Session::$right = true;
$_SESSION['glpiactiveprofile']['interface'] = 'central';
$result = PluginAdconsultaSettings::save(['jenkins_token' => $new, 'allowed_profiles' => [7]]);
check(isset($result['data']['token_configured']) && $result['data']['token_configured'] === true, 'save returns public state');
check(strpos(json_encode($result), 'fixture-secret') === false, 'save never returns secret');
check(!isset(Config::$values['jenkins_token']) && !isset(Config::$values['allowed_profiles']), 'only ciphertext and administrative settings persisted');
check(Config::$values['jenkins_token_encrypted'] !== $new && strpos(json_encode(Config::$values), 'fixture-secret') === false, 'database receives ciphertext');
check(PluginAdconsultaSettings::overrides()['jenkins_token'] === $new, 'ciphertext roundtrip');
check(PluginAdconsultaService::config()['allowed_profiles'] === [7], 'saved profiles override file policy');
PluginAdconsultaSettings::save(['jenkins_token' => '']);
check(PluginAdconsultaSettings::overrides()['jenkins_token'] === $new, 'blank token persists existing encrypted value');
$public = PluginAdconsultaSettings::publicValues();
check(array_keys($public) === ['jenkins_url', 'jenkins_user', 'job', 'wait_seconds', 'token_configured', 'allowed_profiles'], 'public allowlist');
check(strpos(json_encode($public), 'fixture-secret') === false, 'public values never expose token');
Config::$values['allowed_profiles'] = [99]; Config::$values['jenkins_token'] = 'fixture-secret forbidden raw';
check(PluginAdconsultaSettings::overrides()['allowed_profiles'] === [7], 'overrides ignore raw profile field');
check(PluginAdconsultaSettings::overrides()['jenkins_token'] === $new, 'overrides ignore raw database token');
$writes = Config::$writes;
foreach (['https://proposed.example.invalid', 'https://jenkins.example.invalid:444', 'http://jenkins.example.invalid'] as $url) {
    foreach (['', null] as $blank) {
        $proposal = ['jenkins_url' => $url];
        if ($blank !== null) $proposal['jenkins_token'] = $blank;
        $callsBefore = count(PluginAdconsultaService::$calls);
        rejects(function () use ($proposal) { PluginAdconsultaSettings::test($proposal); }, 'cross-origin test requires fresh token');
        rejects(function () use ($proposal) { PluginAdconsultaSettings::save($proposal); }, 'cross-origin save requires fresh token');
        check(count(PluginAdconsultaService::$calls) === $callsBefore && Config::$writes === $writes, 'old token never transmitted or rebound cross-origin');
    }
}
foreach (['https://JENKINS.example.invalid:443/other', 'https://jenkins.example.invalid/other'] as $url) {
    PluginAdconsultaSettings::test(['jenkins_url' => $url, 'jenkins_token' => '']);
    $call = end(PluginAdconsultaService::$calls);
    check($call[3]['jenkins_token'] === $new, 'same-origin path/case/default-port change preserves token');
}
$fresh = 'fixture-secret:FreshOrigin!9';
$test = PluginAdconsultaSettings::test(['jenkins_url' => 'https://proposed.example.invalid', 'jenkins_token' => $fresh]);
$call = end(PluginAdconsultaService::$calls);
check($call[0] === '/job/TI/job/Consulta-AD/api/json?tree=name,buildable' && $call[1] === null && $call[2] === false, 'test uses job GET only');
check($call[3]['jenkins_url'] === 'https://proposed.example.invalid' && $call[3]['jenkins_token'] === $fresh && $call[3]['jenkins_token'] !== $new, 'cross-origin test uses only fresh supplied token');
check(Config::$writes === $writes && Config::$values['jenkins_url'] !== 'https://proposed.example.invalid', 'test does not save');
check(array_keys($test) === ['message'] && strpos(json_encode($test), 'fixture-secret') === false, 'test returns message only');
PluginAdconsultaService::$response['body'] = '{"name":"fixture-secret echoed upstream","buildable":false}';
$test = PluginAdconsultaSettings::test([]);
check(strpos($test['message'], 'não está disponível') !== false && strpos($test['message'], 'fixture-secret') === false, 'nonbuildable state without echoed job name');
foreach (['<html>fixture-secret</html>', '{"name":"job"}', '{"name":"job","buildable":"true"}', '{"name":"","buildable":true}'] as $body) {
    PluginAdconsultaService::$response['body'] = $body;
    rejects(function () { PluginAdconsultaSettings::test([]); }, 'invalid Jenkins JSON rejected safely');
}
PluginAdconsultaService::$fail = true;
rejects(function () { PluginAdconsultaSettings::test([]); }, 'transport exceptions sanitized');
foreach ([null, false, '7', [0], [-1], [true], ['1e2'], ['7x'], ['id' => 7], array_fill(0, 201, 7)] as $ids) {
    rejects(function () use ($ids) { PluginAdconsultaSettings::profileIds($ids); }, 'invalid profile IDs rejected');
}
check(PluginAdconsultaSettings::profileIds(['7', 7, 4]) === [7, 4], 'profile IDs canonicalized and deduplicated');
rejects(function () { PluginAdconsultaSettings::save(['allowed_profiles' => [99]]); }, 'unknown profile rejected before save');
PluginAdconsultaSettings::save(['allowed_profiles' => []]);
check(PluginAdconsultaService::config()['allowed_profiles'] === [], 'empty list overrides file policy');
check(PluginAdconsultaSettings::overrides()['jenkins_token'] === $new, 'profile changes preserve token');
PluginAdconsultaService::$fail = false;
PluginAdconsultaSettings::save(['jenkins_url' => 'https://proposed.example.invalid', 'jenkins_token' => $fresh]);
check(PluginAdconsultaService::config()['jenkins_url'] === 'https://proposed.example.invalid'
    && PluginAdconsultaSettings::overrides()['jenkins_token'] === $fresh, 'cross-origin save binds only fresh token');
PluginAdconsultaSettings::save(['jenkins_url' => $current['jenkins_url'], 'jenkins_token' => $new]);
check(PluginAdconsultaSettings::overrides()['jenkins_token'] === $new, 'return to original origin also supplies token explicitly');
Config::$values['allowed_profiles_json'] = 'broken';
rejects(function () { PluginAdconsultaSettings::overrides(); }, 'corrupt stored profile list fails closed');
Config::$fail = true;
rejects(function () { PluginAdconsultaSettings::overrides(); }, 'database exceptions sanitized');
fwrite(STDOUT, 'OK: ' . $checks . " isolated settings checks; no real GLPI config, DB or HTTP.\n");
