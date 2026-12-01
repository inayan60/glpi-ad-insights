<?php
require_once __DIR__ . '/settings.php';
/** Read-only AD queries delegated to one configured Jenkins job. */
class PluginAdconsultaService
{
    public static function config()
    {
        $file = GLPI_CONFIG_DIR . '/adconsulta.php';
        $config = is_file($file) ? require $file : [];
        return array_replace(is_array($config) ? $config : [], PluginAdconsultaSettings::overrides());
    }
    public static function canUse()
    {
        if (!Session::getLoginUserID() || ($_SESSION['glpiactiveprofile']['interface'] ?? '') !== 'central') {
            return false;
        }
        if (PluginAdconsultaSettings::canConfigure()) { return true; }
        $profiles = self::config()['allowed_profiles'] ?? [];
        return $profiles ? in_array((int) ($_SESSION['glpiactiveprofile']['id'] ?? 0), array_map('intval', $profiles), true)
            : Session::haveRight('config', UPDATE);
    }
    public static function directoryServer()
    {
        $server = getenv('ADCONSULTA_DIRECTORY_SERVER');
        return is_string($server) && preg_match('/\A[A-Za-z0-9][A-Za-z0-9.-]{0,252}\z/D', $server) ? $server : '';
    }
    public static function ready()
    {
        $c = self::config();
        return !empty($c['jenkins_url']) && !empty($c['jenkins_user']) && !empty($c['jenkins_token']) && !empty($c['job']) && self::directoryServer() !== '';
    }
    public static function username($value)
    {
        if (!is_string($value) || !preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,63}\z/D', $value)) {
            throw new InvalidArgumentException('Informe somente o login da conta, sem domínio ou e-mail.');
        }
        return $value;
    }
    public static function uuid($value)
    {
        if (!is_string($value) || !preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/D', $value)) {
            throw new InvalidArgumentException('Identificador de consulta inválido.');
        }
        return $value;
    }
    private static function newId()
    {
        $b = random_bytes(16); $b[6] = chr((ord($b[6]) & 15) | 64); $b[8] = chr((ord($b[8]) & 63) | 128);
        $h = bin2hex($b);
        return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4) . '-' . substr($h, 20);
    }
    private static function directory()
    {
        $dir = GLPI_DOC_DIR . '/_plugins/adconsulta';
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('Não foi possível preparar o armazenamento da consulta.');
        }
        return $dir;
    }
    private static function owner()
    {
        if (empty($_SESSION['adconsulta_owner'])) { $_SESSION['adconsulta_owner'] = bin2hex(random_bytes(24)); }
        return hash('sha256', $_SESSION['adconsulta_owner']);
    }
    private static function store($r)
    {
        $path = self::directory() . '/' . self::uuid($r['id']) . '.json';
        $tmp = tempnam(self::directory(), 'write-');
        if ($tmp === false) { throw new RuntimeException('Falha ao salvar a consulta.'); }
        chmod($tmp, 0600);
        if (file_put_contents($tmp, json_encode($r, JSON_THROW_ON_ERROR), LOCK_EX) === false || !rename($tmp, $path)) {
            @unlink($tmp); throw new RuntimeException('Falha ao salvar a consulta.');
        }
    }
    private static function load($id)
    {
        $path = self::directory() . '/' . self::uuid($id) . '.json';
        $r = is_file($path) ? json_decode(file_get_contents($path), true) : null;
        if (!is_array($r) || $r['actor'] !== (int) Session::getLoginUserID() || !hash_equals($r['owner'], self::owner())) {
            throw new RuntimeException('Consulta não encontrada nesta sessão. Inicie uma nova consulta.');
        }
        return $r;
    }
    private static function audit($r, $event)
    {
        $line = json_encode(['at' => gmdate('c'), 'request_id' => $r['id'], 'actor_id' => $r['actor'],
            'username' => $r['username'], 'query_type' => $r['query_type'] ?? 'single', 'event' => $event, 'build' => $r['build'] ?? null], JSON_THROW_ON_ERROR);
        $p = self::directory() . '/audit-' . gmdate('Y-m-d') . '.jsonl';
        file_put_contents($p, $line . "\n", FILE_APPEND | LOCK_EX); chmod($p, 0600);
    }
    private static function cleanup()
    {
        if (time() - (int) ($_SESSION['adconsulta_last_cleanup'] ?? 0) < 3600) { return; }
        $_SESSION['adconsulta_last_cleanup'] = time();
        $now = time();
        foreach (new DirectoryIterator(self::directory()) as $file) {
            if (!$file->isFile() || $file->isLink()) { continue; }
            $name = $file->getFilename();
            $days = preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\.json\z/D', $name) ? 7
                : (preg_match('/\Aaudit-\d{4}-\d{2}-\d{2}\.jsonl\z/D', $name) ? 30 : null);
            if ($days !== null && $file->getMTime() < $now - $days * 86400) { unlink($file->getPathname()); }
        }
    }
    private static function jobPath()
    {
        $job = self::config()['job'] ?? '';
        if (!preg_match('#\A[A-Za-z0-9_-]+(?:/[A-Za-z0-9_-]+)*\z#D', $job)) {
            throw new RuntimeException('Nome do job não configurado corretamente.');
        }
        return '/job/' . implode('/job/', array_map('rawurlencode', explode('/', $job)));
    }
    public static function tlsOptions($base)
    {
        $options = [CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2];
        // Trust comes from the PHP/system CA store; no bundled private CA.
        return $options;
    }
    public static function http($path, $data = null, $allow404 = false, $configOverride = null)
    {
        $c = $configOverride === null ? self::config() : $configOverride;
        $base = rtrim($c['jenkins_url'] ?? '', '/');
        $u = parse_url($base);
        if (!$u || ($u['scheme'] ?? '') !== 'https' || empty($u['host']) || isset($u['user']) || isset($u['query']) || isset($u['fragment'])) {
            throw new RuntimeException('Configure uma URL HTTPS válida para o Jenkins.');
        }
        $headers = []; $body = '';
        $curl = curl_init($base . $path);
        $options = [
            CURLOPT_USERPWD => ($c['jenkins_user'] ?? '') . ':' . ($c['jenkins_token'] ?? ''),
            CURLOPT_HTTPAUTH => CURLAUTH_BASIC, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 15,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_HEADERFUNCTION => static function ($ch, $line) use (&$headers) {
                if (strpos($line, ':') !== false) { [$key, $value] = explode(':', $line, 2); $headers[strtolower(trim($key))] = trim($value); }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($ch, $chunk) use (&$body) {
                if (strlen($body) + strlen($chunk) > 4194304) { return 0; }
                $body .= $chunk; return strlen($chunk);
            },
        ];
        curl_setopt_array($curl, $options + self::tlsOptions($base));
        if ($data !== null) { curl_setopt($curl, CURLOPT_POST, true); curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($data)); }
        $ok = curl_exec($curl); $code = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE); curl_close($curl);
        if ($ok === false) { throw new RuntimeException('Não foi possível comunicar com o Jenkins. Tente novamente mais tarde.'); }
        if (!($allow404 && $code === 404) && ($code < 200 || $code >= 300)) {
            throw new RuntimeException($code === 403 || $code === 401 ? 'A integração não tem permissão no Jenkins. Avise a TI.' : 'Jenkins não concluiu a solicitação (HTTP ' . $code . ').');
        }
        return ['code' => $code, 'headers' => $headers, 'body' => $body];
    }
    public static function queryType($type)
    {
        if (!is_string($type) || !in_array($type, ['single', 'report'], true)) {
            throw new InvalidArgumentException('Tipo de consulta inválido.');
        }
        return $type;
    }
    private static function integrationHash()
    {
        $c = self::config();
        return hash('sha256', json_encode([$c['jenkins_url'] ?? '', $c['jenkins_user'] ?? '', $c['jenkins_token'] ?? '', $c['job'] ?? '', self::directoryServer()], JSON_THROW_ON_ERROR));
    }
    public static function start($username, $type = 'single')
    {
        $type = self::queryType($type);
        if ($type === 'report' && $username !== '') { throw new InvalidArgumentException('O relatório não recebe login individual.'); }
        $username = $type === 'single' ? self::username($username) : '';
        if (!self::ready()) { throw new RuntimeException('A integração com o Jenkins ainda não foi configurada.'); }
        self::cleanup();
        if (time() - (int) ($_SESSION['adconsulta_last_start'] ?? 0) < 5) { throw new RuntimeException('Aguarde alguns segundos antes de iniciar outra consulta.'); }
        $_SESSION['adconsulta_last_start'] = time();
        $r = ['id' => self::newId(), 'username' => $username, 'actor' => (int) Session::getLoginUserID(),
            'owner' => self::owner(), 'created' => time(), 'build' => null, 'queue' => null, 'state' => 'submitting',
            'query_type' => $type, 'directory_server' => self::directoryServer(), 'integration_hash' => self::integrationHash()];
        self::store($r); self::audit($r, 'requested');
        try {
            $response = self::http(self::jobPath() . '/buildWithParameters', ['USERNAME' => $username, 'QUERY_TYPE' => $type, 'DIRECTORY_SERVER' => $r['directory_server'], 'REQUEST_ID' => $r['id'], 'REQUESTED_BY' => 'glpi:' . $r['actor']]);
            $location = $response['headers']['location'] ?? '';
            $base = parse_url(rtrim(self::config()['jenkins_url'], '/'));
            $q = parse_url($location);
            if (!$q || (isset($q['host']) && (strcasecmp($q['host'], $base['host']) !== 0 || ($q['scheme'] ?? '') !== 'https' || ($q['port'] ?? 443) !== ($base['port'] ?? 443)))
                || !preg_match('#/queue/item/([0-9]+)/?\z#D', $q['path'] ?? '', $m)) {
                throw new RuntimeException('O Jenkins recebeu a chamada, mas não devolveu uma fila identificável. Não repita sem conferir a execução.');
            }
            $r['queue'] = (int) $m[1]; $r['state'] = 'queued'; self::store($r); self::audit($r, 'queued');
            return ['id' => $r['id'], 'state' => 'queued', 'message' => 'Aguardando o agente de consulta.'];
        } catch (Throwable $e) { $r['state'] = 'unknown'; self::store($r); self::audit($r, 'submission_unknown'); throw $e; }
    }
    public static function validateResult($result, $r)
    {
        if (!is_array($result) || ($result['schema_version'] ?? null) !== 1
            || ($result['request_id'] ?? '') !== $r['id'] || ($result['query_username'] ?? '') !== $r['username']
            || !in_array($result['status'] ?? '', ['ok', 'not_found', 'error'], true)) {
            throw new RuntimeException('A resposta não corresponde a esta consulta. Avise a TI.');
        }
        $type = $r['query_type'] ?? 'single';
        if (($result['query_type'] ?? 'single') !== $type) { throw new RuntimeException('A resposta pertence a outro tipo de consulta.'); }
        if ($type === 'report') {
            if ($result['status'] === 'not_found') { throw new RuntimeException('O relatório devolveu um estado inválido.'); }
            if ($result['status'] !== 'ok') { return $result; }
            $d = $result['data'] ?? null;
            if (empty($r['directory_server']) || $r['directory_server'] !== self::directoryServer()
                || !is_array($d) || ($d['directory_server'] ?? null) !== $r['directory_server']) {
                throw new RuntimeException('O relatório não corresponde ao controlador configurado nesta consulta.');
            }
            if (!is_array($d) || !is_array($d['rows'] ?? null) || !is_int($d['total'] ?? null)
                || $d['total'] !== count($d['rows']) || $d['total'] > 5000 || array_values($d['rows']) !== $d['rows']) {
                throw new RuntimeException('O agente devolveu um relatório incompleto.');
            }
            $seen = [];
            foreach ($d['rows'] as $row) {
                if (!is_array($row) || !is_string($row['sam_account_name'] ?? null) || $row['sam_account_name'] === ''
                    || strlen($row['sam_account_name']) > 256 || !is_string($row['display_name'] ?? null)
                    || strlen($row['display_name']) > 1024 || ($row['enabled'] ?? null) !== true || ($row['password_never_expires'] ?? null) !== false) {
                    throw new RuntimeException('O agente devolveu uma conta fora dos critérios do relatório.');
                }
                $key = strtolower($row['sam_account_name']);
                if (isset($seen[$key])) { throw new RuntimeException('O relatório contém contas duplicadas.'); }
                $seen[$key] = true;
                self::validateResult(['schema_version' => 1, 'request_id' => $r['id'], 'query_username' => $row['sam_account_name'], 'status' => 'ok', 'data' => $row],
                    ['id' => $r['id'], 'username' => $row['sam_account_name']]);
            }
            return $result;
        }
        if ($result['status'] === 'ok') {
            $d = $result['data'] ?? null;
            if (!is_array($d) || strcasecmp($d['sam_account_name'] ?? '', $r['username']) !== 0
                || !is_string($d['name'] ?? null) || !is_bool($d['enabled'] ?? null)
                || !is_bool($d['password_never_expires'] ?? null) || !is_bool($d['password_expired'] ?? null)
                || !is_bool($d['must_change_password'] ?? null)
                || !in_array($d['expiry_state'] ?? '', ['date','never','must_change','unavailable'], true)) {
                throw new RuntimeException('O agente devolveu dados incompletos. Avise a TI.');
            }
            $dates = ['last_password_change_utc', 'password_expiry_utc'];
            $extra = ['locked_out', 'last_logon_utc', 'last_bad_password_utc', 'account_lockout_utc', 'directory_server'];
            if (array_intersect($extra, array_keys($d))) {
                if (!is_bool($d['locked_out'] ?? null) || (self::directoryServer() === '' || ($d['directory_server'] ?? null) !== self::directoryServer())) {
                    throw new RuntimeException('O agente devolveu dados de segurança incompletos.');
                }
                $dates = array_merge($dates, ['last_logon_utc', 'last_bad_password_utc', 'account_lockout_utc']);
            }
            foreach ($dates as $key) {
                if (!array_key_exists($key, $d) || ($d[$key] !== null && (!is_string($d[$key]) || !preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|\+00:00)\z/D', $d[$key])))) {
                    throw new RuntimeException('O agente devolveu uma data inválida. Avise a TI.');
                }
                if ($d[$key] !== null) {
                    $parsed = date_parse($d[$key]);
                    if ($parsed['warning_count'] || $parsed['error_count']) { throw new RuntimeException('O agente devolveu uma data inválida. Avise a TI.'); }
                }
            }
        }
        return $result;
    }
    public static function poll($id)
    {
        $r = self::load($id);
        if (!empty($r['response'])) {
            if (($r['response']['state'] ?? '') === 'done') { self::validateResult($r['response']['result'], $r); }
            return $r['response'];
        }
        if (isset($r['integration_hash']) && !hash_equals($r['integration_hash'], self::integrationHash())) {
            throw new RuntimeException('A configuração do Jenkins mudou desde o início. Confira a execução anterior antes de iniciar outra.');
        }
        $limit = max(30, min(600, (int) (self::config()['wait_seconds'] ?? 180)));
        if (time() - $r['created'] > $limit) {
            return ['id' => $r['id'], 'state' => 'timeout', 'message' => 'O tempo de espera terminou. A execução pode continuar no Jenkins; não foi cancelada.'];
        }
        if (!$r['queue']) { throw new RuntimeException('A chamada ficou sem confirmação. Peça à TI para conferir a execução antes de repetir.'); }
        if (!$r['build']) {
            $q = self::http('/queue/item/' . $r['queue'] . '/api/json', null, true);
            if ($q['code'] === 404) {
                $builds = json_decode(self::http(self::jobPath() . '/api/json?tree=builds[number,queueId]{0,50}')['body'], true);
                foreach ($builds['builds'] ?? [] as $build) { if ((int) ($build['queueId'] ?? -1) === $r['queue']) { $r['build'] = (int) $build['number']; break; } }
                if (!$r['build']) { throw new RuntimeException('O Jenkins não localizou a execução desta consulta. Avise a TI antes de repetir.'); }
            } else {
                $queue = json_decode($q['body'], true);
                if (!empty($queue['cancelled'])) { return self::finish($r, ['state' => 'cancelled', 'message' => 'A execução foi cancelada no Jenkins.']); }
                $r['build'] = (int) ($queue['executable']['number'] ?? 0) ?: null;
                if (!$r['build']) { return ['id' => $id, 'state' => 'queued', 'message' => 'Aguardando o agente de consulta.']; }
            }
            self::store($r);
        }
        $path = self::jobPath() . '/' . $r['build'];
        $build = json_decode(self::http($path . '/api/json?tree=number,queueId,building,result')['body'], true);
        if (!is_array($build) || (int) ($build['queueId'] ?? -1) !== $r['queue']) { throw new RuntimeException('Não foi possível confirmar a execução desta consulta.'); }
        if (!empty($build['building'])) { return ['id' => $id, 'state' => 'running', 'message' => ($r['query_type'] ?? 'single') === 'report' ? 'Gerando o relatório no Active Directory.' : 'Consultando a conta no Active Directory.']; }
        if (($build['result'] ?? '') !== 'SUCCESS') {
            return self::finish($r, ['state' => 'error', 'message' => 'A rotina falhou no Jenkins. Avise a TI e informe a execução ' . $r['build'] . '.']);
        }
        $artifact = self::http($path . '/artifact/resultado.json');
        $result = self::validateResult(json_decode(ltrim($artifact['body'], "\xEF\xBB\xBF"), true), $r);
        return self::finish($r, ['state' => 'done', 'result' => $result]);
    }
    public static function reportForDownload($id)
    {
        $r = self::load($id);
        if (($r['query_type'] ?? '') !== 'report' || ($r['response']['state'] ?? '') !== 'done'
            || ($r['response']['result']['status'] ?? '') !== 'ok') {
            throw new RuntimeException('Gere um relatório nesta sessão antes de exportar.');
        }
        $result = self::validateResult($r['response']['result'], $r);
        self::audit($r, 'csv_download');
        return $result['data']['rows'];
    }
    public static function csvCell($value)
    {
        $value = (string) $value;
        return preg_match('/\A(?:\s*[=+@-]|[\t\r\n])/u', $value) ? "'" . $value : $value;
    }
    public static function writeCsv($stream, $rows)
    {
        fwrite($stream, "\xEF\xBB\xBF");
        fputcsv($stream, ['Nome', 'Login', 'Ultima troca de senha', 'Expiracao da senha', 'Situacao', 'Fuso horario'], ';', '"', '');
        $zone = new DateTimeZone('America/Sao_Paulo');
        foreach ($rows as $row) {
            $date = static function ($s) use ($zone) { return $s === null ? '' : (new DateTimeImmutable($s))->setTimezone($zone)->format('d/m/Y H:i:s'); };
            $state = $row['must_change_password'] ? 'Troca no proximo acesso' : ($row['password_expired'] ? 'Senha expirada' : ($row['expiry_state'] === 'unavailable' ? 'Sem data aplicavel' : 'Valida'));
            $values = [$row['display_name'] ?: $row['name'], $row['sam_account_name'], $date($row['last_password_change_utc']), $date($row['password_expiry_utc']), $state, 'America/Sao_Paulo'];
            fputcsv($stream, array_map([self::class, 'csvCell'], $values), ';', '"', '');
        }
    }
    private static function finish($r, $response)
    {
        $response['id'] = $r['id']; $response['build'] = $r['build'];
        $r['response'] = $response; $r['state'] = $response['state']; self::store($r); self::audit($r, $response['state']);
        return $response;
    }
}
