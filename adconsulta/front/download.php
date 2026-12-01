<?php
require __DIR__ . '/bootstrap.php';
if (!PluginAdconsultaService::canUse()) { http_response_code(403); exit; }
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { header('Allow: POST'); http_response_code(405); exit; }
$body = json_decode(file_get_contents('php://input', false, null, 0, 4097), true);
if (!is_array($body) || !is_string($body['csrf'] ?? null) || empty($_SESSION['adconsulta_csrf']) || !hash_equals($_SESSION['adconsulta_csrf'], $body['csrf'])) {
    header('Content-Type: application/json; charset=utf-8'); http_response_code(403);
    echo json_encode(['error' => 'Sua sessão mudou. Recarregue a página.']); exit;
}
try {
    $rows = PluginAdconsultaService::reportForDownload($body['id'] ?? null);
} catch (Throwable $e) {
    header('Content-Type: application/json; charset=utf-8'); http_response_code(400);
    echo json_encode(['error' => 'Relatório não disponível nesta sessão. Gere o relatório novamente.']); exit;
}
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="usuarios-senhas-' . gmdate('Ymd-His') . '.csv"');
$out = fopen('php://output', 'wb');
PluginAdconsultaService::writeCsv($out, $rows);
fclose($out);
