<?php
// Isolated synthetic contract tests: no Jenkins request and no AD access.
putenv('ADCONSULTA_DIRECTORY_SERVER=dc.example.invalid');
require $argv[1] . '/inc/service.php';
$passed = 0;
function check($condition, $name) {
    global $passed;
    if (!$condition) { throw new RuntimeException('FAIL ' . $name); }
    $passed++; echo 'PASS ' . $name . "\n";
}
function rejects($fn, $name) {
    try { $fn(); } catch (Throwable $e) { check(true, $name); return; }
    check(false, $name);
}
foreach (['nome.sobrenome', 'usuario-1', 'nome_2', 'USER'] as $u) { check(PluginAdconsultaService::username($u) === $u, 'login ' . $u); }
foreach (['', '../x', 'a b', 'dom\\user', 'user@example.test', 'a;whoami', str_repeat('a',65), [], null] as $i => $u) {
    rejects(static function () use ($u) { PluginAdconsultaService::username($u); }, 'invalid login ' . $i);
}
$id = 'e5d4a933-a3a0-422f-83da-f9d93064f937';
check(PluginAdconsultaService::uuid($id) === $id, 'uuid v4');
rejects(static function () { PluginAdconsultaService::uuid('../bad'); }, 'uuid traversal');
$r = ['id' => $id, 'username' => 'usuario.teste'];
$result = ['schema_version' => 1, 'request_id' => $id, 'query_username' => 'usuario.teste', 'status' => 'ok',
    'queried_at' => '2026-01-01T00:00:00Z', 'error' => null,
    'data' => ['name' => 'Conta de teste sintética', 'sam_account_name' => 'usuario.teste', 'enabled' => true,
    'password_never_expires' => false, 'password_expired' => false, 'must_change_password' => false,
    'last_password_change_utc' => '2026-01-01T00:00:00Z', 'password_expiry_utc' => null, 'expiry_state' => 'unavailable']];
check(PluginAdconsultaService::validateResult($result, $r) === $result, 'valid result');
foreach (['request_id' => 'other', 'query_username' => 'outra.conta', 'schema_version' => 2, 'status' => 'unexpected'] as $key => $value) {
    $bad = $result; $bad[$key] = $value;
    rejects(static function () use ($bad,$r) { PluginAdconsultaService::validateResult($bad,$r); }, 'reject mismatch ' . $key);
}
foreach (['enabled' => 'true', 'sam_account_name' => 'outra.conta', 'password_expiry_utc' => 'not-a-date', 'expiry_state' => 'invalid'] as $key => $value) {
    $bad = $result; $bad['data'][$key] = $value;
    rejects(static function () use ($bad,$r) { PluginAdconsultaService::validateResult($bad,$r); }, 'reject data ' . $key);
}
foreach (['not_found','error'] as $state) { $s = $result; $s['status'] = $state; $s['data'] = null; check(PluginAdconsultaService::validateResult($s,$r) === $s, 'state ' . $state); }
check(PluginAdconsultaService::queryType('single') === 'single', 'single mode');
check(PluginAdconsultaService::queryType('report') === 'report', 'report mode');
rejects(static function () { PluginAdconsultaService::queryType('all;bad'); }, 'invalid mode');
$row = $result['data']; $row['display_name'] = 'Conta sintética';
$reportRequest = ['id' => $id, 'username' => '', 'query_type' => 'report', 'directory_server' => 'dc.example.invalid'];
$report = ['schema_version' => 1, 'query_type' => 'report', 'request_id' => $id, 'query_username' => '', 'status' => 'ok',
    'queried_at' => '2026-01-01T00:00:00Z', 'data' => ['rows' => [$row], 'total' => 1, 'directory_server' => 'dc.example.invalid'], 'error' => null];
check(PluginAdconsultaService::validateResult($report, $reportRequest) === $report, 'valid report');
$empty = $report; $empty['data'] = ['rows' => [], 'total' => 0, 'directory_server' => 'dc.example.invalid'];
check(PluginAdconsultaService::validateResult($empty, $reportRequest) === $empty, 'empty report');
foreach (['total','duplicates','disabled','never_expires','wrong_mode','invalid_calendar','missing_name','oversize'] as $case) {
    $bad = $report;
    if ($case === 'total') $bad['data']['total'] = 2;
    if ($case === 'duplicates') { $bad['data']['rows'][] = $row; $bad['data']['total'] = 2; }
    if ($case === 'disabled') $bad['data']['rows'][0]['enabled'] = false;
    if ($case === 'never_expires') $bad['data']['rows'][0]['password_never_expires'] = true;
    if ($case === 'wrong_mode') $bad['query_type'] = 'single';
    if ($case === 'invalid_calendar') $bad['data']['rows'][0]['password_expiry_utc'] = '2026-99-99T00:00:00Z';
    if ($case === 'missing_name') unset($bad['data']['rows'][0]['display_name']);
    if ($case === 'oversize') { $bad['data']['rows'] = array_fill(0,5001,$row); $bad['data']['total'] = 5001; }
    rejects(static function () use ($bad,$reportRequest) { PluginAdconsultaService::validateResult($bad,$reportRequest); }, 'report rejects ' . $case);
}
foreach (['=SUM(A1)', '+1', '-1', '@cmd', "\tcmd", '  =cmd'] as $value) { check(PluginAdconsultaService::csvCell($value) === "'" . $value, 'CSV formula safe'); }
check(PluginAdconsultaService::csvCell('Nome; com acentuação') === 'Nome; com acentuação', 'CSV preserves text');
$row['display_name'] = '=formula'; $row['password_expiry_utc'] = '2026-01-01T12:00:00Z';
$stream = fopen('php://memory', 'w+'); PluginAdconsultaService::writeCsv($stream, [$row]); rewind($stream); $csv = stream_get_contents($stream); fclose($stream);
check(substr($csv,0,3) === "\xEF\xBB\xBF", 'CSV UTF8 BOM');
$stream = fopen('php://memory', 'w+'); fwrite($stream,substr($csv,3)); rewind($stream); $header = fgetcsv($stream,0,';','"',''); $line = fgetcsv($stream,0,';','"',''); fclose($stream);
check(count($header) === 6 && count($line) === 6, 'CSV stable columns');
check($line[0] === "'=formula", 'CSV injection neutralized');
check($line[3] === '01/01/2026 09:00:00' && $line[5] === 'America/Sao_Paulo', 'CSV explicit timezone');
$extended = $result;
$extended['data'] += ['locked_out' => false, 'last_logon_utc' => '2026-01-15T12:00:00Z', 'last_bad_password_utc' => null, 'account_lockout_utc' => null, 'directory_server' => 'dc.example.invalid'];
check(PluginAdconsultaService::validateResult($extended, $r) === $extended, 'valid account diagnostics');
foreach (['locked_out' => 'false', 'last_logon_utc' => '2026-99-99T00:00:00Z', 'last_bad_password_utc' => 0, 'account_lockout_utc' => 'not-a-date', 'directory_server' => 'unexpected'] as $key => $value) {
    $bad = $extended; $bad['data'][$key] = $value;
    rejects(static function () use ($bad,$r) { PluginAdconsultaService::validateResult($bad,$r); }, 'reject diagnostic ' . $key);
}
$bad = $extended; unset($bad['data']['last_bad_password_utc']);
rejects(static function () use ($bad,$r) { PluginAdconsultaService::validateResult($bad,$r); }, 'reject missing diagnostic timestamp');
foreach ([$report, $empty] as $fixture) {
    foreach ([null, '', 'other.example.invalid'] as $server) {
        $bad = $fixture;
        if ($server === null) unset($bad['data']['directory_server']); else $bad['data']['directory_server'] = $server;
        rejects(static function () use ($bad, $reportRequest) { PluginAdconsultaService::validateResult($bad, $reportRequest); }, 'reject report missing/mismatched DC');
    }
    $badRequest = $reportRequest; unset($badRequest['directory_server']);
    rejects(static function () use ($fixture, $badRequest) { PluginAdconsultaService::validateResult($fixture, $badRequest); }, 'reject unbound report request');
}
putenv('ADCONSULTA_DIRECTORY_SERVER=changed.example.invalid');
rejects(static function () use ($report, $reportRequest) { PluginAdconsultaService::validateResult($report, $reportRequest); }, 'reject report after operator DC change');
putenv('ADCONSULTA_DIRECTORY_SERVER=dc.example.invalid');
// Exercise the actual cached display/export gates, without any HTTP request.
class Session { public static function getLoginUserID() { return 42; } }
define('GLPI_DOC_DIR', sys_get_temp_dir() . '/ad-provenance-' . bin2hex(random_bytes(8)));
$fixtureDir = GLPI_DOC_DIR . '/_plugins/adconsulta';
mkdir($fixtureDir, 0700, true);
$_SESSION = ['adconsulta_owner' => 'synthetic-session-owner'];
$cached = $reportRequest + ['actor' => 42, 'owner' => hash('sha256', $_SESSION['adconsulta_owner']),
    'response' => ['state' => 'done', 'result' => $report]];
$fixturePath = $fixtureDir . '/' . $id . '.json';
try {
    file_put_contents($fixturePath, json_encode($cached));
    check(PluginAdconsultaService::poll($id)['result'] === $report, 'valid cached report displayed');
    check(PluginAdconsultaService::reportForDownload($id) === [$report['data']['rows'][0]], 'valid report exported');
    foreach ([null, 'other.example.invalid'] as $server) {
        $bad = $cached;
        if ($server === null) unset($bad['response']['result']['data']['directory_server']);
        else $bad['response']['result']['data']['directory_server'] = $server;
        file_put_contents($fixturePath, json_encode($bad));
        rejects(static function () use ($id) { PluginAdconsultaService::poll($id); }, 'cached report provenance checked before display');
        rejects(static function () use ($id) { PluginAdconsultaService::reportForDownload($id); }, 'cached report provenance checked before export');
    }
} finally {
    foreach (new DirectoryIterator($fixtureDir) as $file) { if ($file->isFile()) unlink($file->getPathname()); }
    rmdir($fixtureDir); rmdir(GLPI_DOC_DIR . '/_plugins'); rmdir(GLPI_DOC_DIR);
}
$serviceSource = file_get_contents($argv[1] . '/inc/service.php');
check(strpos($serviceSource, "'DIRECTORY_SERVER' => \$r['directory_server']") !== false, 'request submits its bound DC');
echo 'TOTAL ' . $passed . "\n";
