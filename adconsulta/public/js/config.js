(() => {
    'use strict';
    const form = document.getElementById('adc-settings-form');
    if (!form) return;
    const root = form.closest('.adconsulta');
    const token = form.elements.jenkins_token;
    const save = document.getElementById('adc-settings-save');
    const test = document.getElementById('adc-settings-test');
    const output = document.getElementById('adc-settings-status');
    const controls = Array.from(form.querySelectorAll('input, button'));
    const testMessages = new Set([
        'Conexão confirmada: o job está disponível para execução. Nenhum job foi executado; as configurações não foram salvas.',
        'Conexão confirmada, mas o job não está disponível para execução. Nenhum job foi executado; as configurações não foram salvas.'
    ]);
    let busy = false;
    function status(message, error = false) {
        output.hidden = false;
        output.className = `adc-status${error ? ' text-danger' : ''}`;
        output.textContent = message;
    }
    async function submit(action) {
        if (busy || !form.reportValidity()) return;
        const values = {};
        for (const name of ['jenkins_url', 'jenkins_user', 'jenkins_token', 'job', 'wait_seconds']) {
            values[name] = form.elements[name].value;
        }
        values.allowed_profiles = Array.from(form.querySelectorAll('input[name="allowed_profiles[]"]:checked'), input => Number(input.value));
        busy = true;
        controls.forEach(control => { control.disabled = true; });
        root.setAttribute('aria-busy', 'true');
        status(action === 'settings_save' ? 'Salvando configurações…' : 'Testando acesso ao job, sem executar…');
        const controller = new AbortController();
        const timer = setTimeout(() => controller.abort(), 25000);
        try {
            const response = await fetch(root.dataset.api, {
                method: 'POST', credentials: 'same-origin', signal: controller.signal,
                headers: {'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest'},
                body: JSON.stringify({action, values, csrf: root.dataset.csrf})
            });
            if (!response.ok) {
                // Never display raw server/proxy errors: they might contain credentials.
                if (response.status === 403 || response.status === 401) {
                    status('Acesso negado ou sessão expirada. Recarregue a página e confira sua permissão de configuração.', true);
                } else if (response.status === 400) {
                    status('Confira os campos e os perfis selecionados. Recarregue a página se a lista de perfis mudou.', true);
                } else {
                    status('Não foi possível concluir. Confira URL, credenciais, permissões e TLS no Jenkins. Recarregue a página antes de repetir um salvamento.', true);
                }
                return;
            }
            const result = await response.json();
            if (action === 'settings_save') {
                if (!result.data || typeof result.data.token_configured !== 'boolean') throw new Error();
                token.value = '';
                if (!Array.isArray(result.data.allowed_profiles)) throw new Error();
                form.querySelectorAll('input[name="allowed_profiles[]"]').forEach(input => {
                    input.checked = result.data.allowed_profiles.includes(Number(input.value));
                });
                document.getElementById('adc-token-state').textContent = result.data.token_configured
                    ? 'Token configurado.' : 'Nenhum token configurado.';
                for (const name of ['jenkins_url', 'jenkins_user', 'job', 'wait_seconds']) {
                    if (typeof result.data[name] === 'string' || typeof result.data[name] === 'number') {
                        form.elements[name].value = result.data[name];
                    }
                }
                status('Configurações salvas.');
            } else {
                if (!testMessages.has(result.message)) throw new Error();
                status(result.message);
            }
        } catch (_) {
            status(action === 'settings_save'
                ? 'Não foi possível confirmar o salvamento. Recarregue a página para conferir o estado antes de tentar novamente.'
                : 'Não foi possível confirmar o teste. Confira a conexão, as permissões e a sessão; nenhuma configuração foi salva.', true);
        } finally {
            clearTimeout(timer);
            busy = false;
            controls.forEach(control => { control.disabled = false; });
            root.removeAttribute('aria-busy');
        }
    }
    form.addEventListener('submit', event => {
        event.preventDefault();
        submit('settings_save');
    });
    test.addEventListener('click', () => submit('settings_test'));
})();
