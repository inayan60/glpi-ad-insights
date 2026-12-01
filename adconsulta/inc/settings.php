<?php
/** Administrative settings; only the native GLPI configuration stores the encrypted token. */
class PluginAdconsultaSettings
{
    public static function canConfigure()
    {
        return (bool) Session::getLoginUserID()
            && ($_SESSION['glpiactiveprofile']['interface'] ?? '') === 'central'
            && Session::haveRight('config', UPDATE);
    }

    public static function overrides()
    {
        // Standalone service fixtures have no GLPI Config class or database.
        if (!class_exists('Config')) {
            return [];
        }
        try {
            $stored = Config::getConfigurationValues('plugin:adconsulta');
            if (!is_array($stored)) {
                throw new RuntimeException();
            }
            $values = array_intersect_key($stored, array_flip(['jenkins_url', 'jenkins_user', 'job', 'wait_seconds']));
            if (array_key_exists('allowed_profiles_json', $stored)) {
                $values['allowed_profiles'] = self::profileIds(json_decode($stored['allowed_profiles_json'], true));
            }
            if (isset($stored['jenkins_token_encrypted']) && $stored['jenkins_token_encrypted'] !== '') {
                $token = (new GLPIKey())->decrypt($stored['jenkins_token_encrypted']);
                if (!is_string($token) || $token === '' || $token === $stored['jenkins_token_encrypted']) {
                    throw new RuntimeException();
                }
                $values['jenkins_token'] = $token;
            }
            return $values;
        } catch (Throwable $e) {
            throw new RuntimeException('Não foi possível ler a configuração protegida da integração.');
        }
    }

    public static function publicValues()
    {
        $config = PluginAdconsultaService::config();
        return [
            'jenkins_url' => (string) ($config['jenkins_url'] ?? ''),
            'jenkins_user' => (string) ($config['jenkins_user'] ?? ''),
            'job' => (string) ($config['job'] ?? ''),
            'wait_seconds' => (int) ($config['wait_seconds'] ?? 180),
            'token_configured' => isset($config['jenkins_token']) && $config['jenkins_token'] !== '',
            'allowed_profiles' => self::profileIds($config['allowed_profiles'] ?? []),
        ];
    }

    public static function profileIds($ids)
    {
        if (!is_array($ids) || count($ids) > 200 || array_values($ids) !== $ids) {
            throw new InvalidArgumentException('Selecione uma lista válida de perfis.');
        }
        $result = [];
        foreach ($ids as $id) {
            if ((!is_int($id) && !is_string($id)) || !preg_match('/\A[1-9][0-9]{0,8}\z/D', (string) $id)) {
                throw new InvalidArgumentException('Selecione perfis válidos.');
            }
            $result[] = (int) $id;
        }
        return array_values(array_unique($result));
    }

    public static function availableProfiles()
    {
        $profiles = (new Profile())->find(['interface' => 'central'], 'name ASC');
        $result = [];
        foreach ($profiles as $profile) {
            $result[] = ['id' => (int) $profile['id'], 'name' => (string) $profile['name']];
        }
        return $result;
    }

    /** Pure validation: no session, database, filesystem or network access. */
    public static function validate($input, $current)
    {
        if (!is_array($input) || !is_array($current)) {
            throw new InvalidArgumentException('Informe os campos da configuração.');
        }
        $values = array_replace($current, $input);
        $url = $values['jenkins_url'] ?? null;
        if (!is_string($url) || strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f\\\\]/', $url)) {
            throw new InvalidArgumentException('Informe uma URL HTTPS válida para o Jenkins, sem credenciais ou parâmetros.');
        }
        // Decode only for validation: reject encoded traversal, controls and backslashes too.
        $decoded = $url;
        do {
            $previous = $decoded;
            $decoded = rawurldecode($decoded);
        } while ($decoded !== $previous);
        $parts = parse_url($url);
        if (!$parts || strtolower($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || !filter_var($url, FILTER_VALIDATE_URL)
            || preg_match('/[\x00-\x20\x7f\\\\?#]/', $decoded)
            || preg_match('#(?:/|\A)\.{1,2}(?:/|\z)#', $decoded)) {
            throw new InvalidArgumentException('Informe uma URL HTTPS válida para o Jenkins, sem credenciais, parâmetros ou caminhos relativos.');
        }
        $url = 'https' . substr($url, strpos($url, ':'));
        $user = $values['jenkins_user'] ?? null;
        if (!is_string($user) || preg_match('/[:\x00-\x1f\x7f]/', $user)) {
            throw new InvalidArgumentException('Informe o usuário Jenkins sem dois-pontos ou caracteres de controle.');
        }
        $user = trim($user);
        if ($user === '' || strlen($user) > 128) {
            throw new InvalidArgumentException('O usuário Jenkins deve ter de 1 a 128 caracteres.');
        }
        $job = $values['job'] ?? null;
        if (!is_string($job) || !preg_match('#\A[A-Za-z0-9_-]+(?:/[A-Za-z0-9_-]+)*\z#D', $job)) {
            throw new InvalidArgumentException('Informe o job com letras, números, hífen ou sublinhado; separe pastas com /.');
        }
        $wait = $values['wait_seconds'] ?? 180;
        if ((!is_int($wait) && !is_string($wait)) || !preg_match('/\A[0-9]{1,3}\z/D', (string) $wait)
            || (int) $wait < 30 || (int) $wait > 600) {
            throw new InvalidArgumentException('O tempo de espera deve ser um número inteiro entre 30 e 600 segundos.');
        }
        $token = array_key_exists('jenkins_token', $input) ? $input['jenkins_token'] : '';
        if ($token === '') {
            // A saved credential belongs to its origin, not to an unsaved URL proposal.
            $origin = static function ($value) {
                $p = is_string($value) ? parse_url($value) : false;
                if (!$p || empty($p['scheme']) || empty($p['host'])) { return null; }
                $scheme = strtolower($p['scheme']);
                return [$scheme, strtolower($p['host']), $p['port'] ?? ($scheme === 'https' ? 443 : 80)];
            };
            if ($origin($url) !== $origin($current['jenkins_url'] ?? null)) {
                throw new InvalidArgumentException('Informe um novo token ao alterar a origem do Jenkins (protocolo, host ou porta).');
            }
            $token = $current['jenkins_token'] ?? '';
        }
        if (!is_string($token) || $token === '' || strlen($token) > 256 || preg_match('/[\s\x00-\x20\x7f]/', $token)) {
            throw new InvalidArgumentException('Informe um token Jenkins de até 256 caracteres, sem espaços ou caracteres de controle.');
        }
        $validated = ['jenkins_url' => rtrim($url, '/'), 'jenkins_user' => $user, 'job' => $job,
            'wait_seconds' => (int) $wait, 'jenkins_token' => $token];
        if (array_key_exists('allowed_profiles', $input)) {
            $validated['allowed_profiles_json'] = json_encode(self::profileIds($input['allowed_profiles']), JSON_THROW_ON_ERROR);
        }
        return $validated;
    }

    private static function requireConfigure()
    {
        if (!self::canConfigure()) {
            throw new RuntimeException('Seu perfil não pode configurar a integração.');
        }
    }

    public static function save($input)
    {
        self::requireConfigure();
        $values = self::validate($input, PluginAdconsultaService::config());
        if (array_key_exists('allowed_profiles_json', $values)) {
            $available = array_column(self::availableProfiles(), 'id');
            foreach (json_decode($values['allowed_profiles_json'], true) as $id) {
                if (!in_array($id, $available, true)) {
                    throw new InvalidArgumentException('Um perfil selecionado não existe ou usa a interface de autoatendimento. Recarregue a página.');
                }
            }
        }
        try {
            $encrypted = (new GLPIKey())->encrypt($values['jenkins_token']);
            if (!is_string($encrypted) || $encrypted === '' || $encrypted === $values['jenkins_token']) {
                throw new RuntimeException();
            }
            unset($values['jenkins_token']);
            $values['jenkins_token_encrypted'] = $encrypted;
            $result = Config::setConfigurationValues('plugin:adconsulta', $values);
            if ($result === false) {
                throw new RuntimeException();
            }
        } catch (Throwable $e) {
            throw new RuntimeException('Não foi possível salvar a configuração protegida da integração.');
        }
        return ['data' => self::publicValues(), 'message' => 'Configurações salvas.'];
    }

    public static function test($input)
    {
        self::requireConfigure();
        $config = self::validate($input, PluginAdconsultaService::config());
        $path = '/job/' . implode('/job/', array_map('rawurlencode', explode('/', $config['job'])))
            . '/api/json?tree=name,buildable';
        try {
            $response = PluginAdconsultaService::http($path, null, false, $config);
            $job = json_decode($response['body'] ?? '', true);
            if (($response['code'] ?? 0) !== 200 || !is_array($job)
                || !is_string($job['name'] ?? null) || $job['name'] === '' || !is_bool($job['buildable'] ?? null)) {
                throw new RuntimeException();
            }
        } catch (Throwable $e) {
            throw new RuntimeException('Não foi possível confirmar o acesso ao job. Confira URL, credenciais, permissões e TLS no Jenkins.');
        }
        return ['message' => $job['buildable']
            ? 'Conexão confirmada: o job está disponível para execução. Nenhum job foi executado; as configurações não foram salvas.'
            : 'Conexão confirmada, mas o job não está disponível para execução. Nenhum job foi executado; as configurações não foram salvas.'];
    }
}
