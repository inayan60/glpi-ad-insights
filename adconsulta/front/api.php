<?php
require __DIR__ . '/bootstrap.php';
header('Content-Type: application/json; charset=utf-8');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST'); http_response_code(405); echo json_encode(['error' => 'Use POST.']); exit;
}
if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 4096) {
    http_response_code(413); echo json_encode(['error' => 'Solicitação muito grande.']); exit;
}
$body = json_decode(file_get_contents('php://input', false, null, 0, 4097), true);
if (!is_array($body) || !is_string($body['csrf'] ?? null) || empty($_SESSION['adconsulta_csrf'])
    || !hash_equals($_SESSION['adconsulta_csrf'], $body['csrf'])) {
    http_response_code(403); echo json_encode(['error' => 'Sua sessão mudou. Recarregue a página.']); exit;
}
try {
    $action = $body['action'] ?? '';
    $settingsAction = is_string($action) && strpos($action, 'settings_') === 0;
    if (($settingsAction && !PluginAdconsultaSettings::canConfigure()) || (!$settingsAction && !PluginAdconsultaService::canUse())) {
        http_response_code(403); echo json_encode(['error' => 'Seu perfil não tem permissão para esta ação.']); exit;
    }
    switch ($action) {
        case 'start': $out = PluginAdconsultaService::start($body['username'] ?? '', $body['query_type'] ?? 'single'); break;
        case 'poll': $out = PluginAdconsultaService::poll($body['id'] ?? null); break;
        case 'settings_get': $out = ['values' => PluginAdconsultaSettings::publicValues()]; break;
        case 'settings_save': $out = PluginAdconsultaSettings::save($body['values'] ?? []); break;
        case 'settings_test': $out = PluginAdconsultaSettings::test($body['values'] ?? []); break;
        default: throw new InvalidArgumentException('Ação inválida.');
    }
    echo json_encode($out, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
} catch (InvalidArgumentException $e) {
    http_response_code(400); echo json_encode(['error' => $e->getMessage()]);
} catch (RuntimeException $e) {
    http_response_code(502); echo json_encode(['error' => $e->getMessage()]);
} catch (Throwable $e) {
    http_response_code(500); echo json_encode(['error' => 'Não foi possível concluir a consulta. Avise a TI.']);
}
