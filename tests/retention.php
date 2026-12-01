<?php
// Synthetic retention fixtures only; never operates on the real plugin directory.
$root = sys_get_temp_dir() . '/adconsulta-retention-' . bin2hex(random_bytes(6));
mkdir($root, 0700, true);
define('GLPI_DOC_DIR', $root);
require $argv[1] . '/inc/service.php';
$dir = $root . '/_plugins/adconsulta'; mkdir($dir, 0700, true);
$old = 'e5d4a933-a3a0-422f-83da-f9d93064f937.json';
$fresh = 'e5d4a933-a3a0-422f-83da-f9d93064f938.json';
$link = 'e5d4a933-a3a0-422f-83da-f9d93064f939.json';
$files = [$old => 8, $fresh => 1, 'audit-2020-01-01.jsonl' => 31, 'audit-2026-11-30.jsonl' => 1, 'do-not-delete.csv' => 90];
try {
    foreach ($files as $name => $days) { file_put_contents($dir . '/' . $name, '{}'); touch($dir . '/' . $name, time() - $days * 86400); }
    $linked = @symlink($dir . '/do-not-delete.csv', $dir . '/' . $link);
    if (!$linked) { echo "SKIP symlink: not supported/authorized on this OS\n"; }
    $_SESSION = [];
    $method = new ReflectionMethod('PluginAdconsultaService', 'cleanup'); $method->invoke(null);
    $checks = [!file_exists($dir . '/' . $old), file_exists($dir . '/' . $fresh), !file_exists($dir . '/audit-2020-01-01.jsonl'), file_exists($dir . '/audit-2026-11-30.jsonl'), file_exists($dir . '/do-not-delete.csv'), (!$linked || is_link($dir . '/' . $link)), isset($_SESSION['adconsulta_last_cleanup'])];
    foreach ($checks as $i => $ok) { if (!$ok) { throw new RuntimeException('Retention assertion failed ' . $i); } }
    echo 'RETENTION_TESTS_PASS ' . count($checks) . "\n";
} finally {
    foreach (scandir($dir) as $name) { if ($name !== '.' && $name !== '..') { unlink($dir . '/' . $name); } }
    rmdir($dir); rmdir(dirname($dir)); rmdir($root);
}
