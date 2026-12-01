(() => {
    'use strict';
    const root = document.querySelector('.adconsulta');
    if (!root) return;
    const $ = (id) => root.querySelector(`#adc-${id}`);
    const form = $('form'), input = $('username'), button = $('submit');
    const time = new Intl.DateTimeFormat('pt-BR', {timeZone: 'America/Sao_Paulo', dateStyle: 'short', timeStyle: 'short'});
    let busy = false, reportRows = [], reportId = null, page = 0;
    const pageSize = 50, tabs = ['single', 'report'];
    const text = (id, value) => { $(id).textContent = value; };
    const date = (value) => value && !Number.isNaN(Date.parse(value)) ? time.format(new Date(value)) : 'Não disponível';
    function status(message, isError = false) {
        $('status').hidden = false;
        $('status').className = `adc-status${isError ? ' text-danger' : ''}`;
        text('status', message);
    }
    async function request(payload) {
        const controller = new AbortController();
        const timer = setTimeout(() => controller.abort(), 25000);
        try {
            const response = await fetch(root.dataset.api, {
                method: 'POST', credentials: 'same-origin', signal: controller.signal,
                headers: {'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest'},
                body: JSON.stringify({...payload, csrf: root.dataset.csrf})
            });
            const raw = await response.text();
            let data;
            try { data = JSON.parse(raw); } catch (_) { throw new Error('Sua sessão pode ter expirado. Recarregue a página e entre novamente.'); }
            if (!response.ok) throw new Error(data.error || 'Não foi possível concluir a consulta.');
            return data;
        } finally { clearTimeout(timer); }
    }
    function render(response) {
        const result = response.result;
        if (result.status !== 'ok') {
            status(result.status === 'not_found' ? 'Conta não encontrada. Confira o login informado e tente novamente.' : 'Não foi possível consultar o AD. Avise a TI.', true);
            return;
        }
        const d = result.data;
        text('name', d.name); text('login', d.sam_account_name);
        text('enabled', d.enabled ? 'Conta habilitada' : 'Conta desabilitada');
        $('enabled').className = `badge ${d.enabled ? 'bg-success-lt text-success' : 'bg-secondary-lt text-secondary'}`;
        text('locked', typeof d.locked_out === 'boolean' ? (d.locked_out ? 'Sim' : 'Não') : 'Não disponível');
        $('locked').classList.toggle('text-danger', d.locked_out === true);
        text('logon', d.last_logon_utc ? date(d.last_logon_utc) : 'Sem registro no DC consultado');
        text('bad-password', d.last_bad_password_utc ? date(d.last_bad_password_utc) : 'Sem registro no DC consultado');
        $('lockout-field').hidden = !d.account_lockout_utc;
        $('lockout-note').hidden = !d.account_lockout_utc;
        text('lockout', date(d.account_lockout_utc));
        text('source', d.directory_server ? `DC consultado: ${d.directory_server}. Logon e erro de senha refletem somente os registros desse DC, não todo o domínio nem necessariamente uma entrada no computador/RDP.` : 'Os dados adicionais não vieram nesta execução. Faça uma nova consulta após a atualização do runner.');
        text('last', d.must_change_password ? 'Troca exigida no próximo acesso' : date(d.last_password_change_utc));
        const expiry = {never: 'Sem expiração', must_change: 'Troca no próximo acesso', unavailable: 'Não disponível'};
        text('expiry', expiry[d.expiry_state] || date(d.password_expiry_utc));
        let note = '';
        if (d.must_change_password) note = 'A conta exige uma nova senha no próximo acesso. A data anterior não está disponível neste atributo.';
        else if (d.password_expired) note = 'A senha está expirada segundo o Active Directory.';
        else if (d.expiry_state === 'never') note = d.password_never_expires ? 'A conta está configurada com senha sem expiração.' : 'O AD informa que não há uma data de expiração aplicável a esta conta.';
        $('note').hidden = !note; text('note', note);
        text('queried', `Consultado em ${date(result.queried_at)} · Brasília`);
        text('reference', `Execução ${response.build} · Consulta ${response.id.slice(0, 8)}`);
        $('result').hidden = false;
        status('Consulta concluída.');
    }
    function showTab(type, focus = false) {
        if (busy) return;
        tabs.forEach(name => {
            const selected = type === name;
            $(`tab-${name}`).classList.toggle('active', selected);
            $(`tab-${name}`).setAttribute('aria-selected', String(selected));
            $(`tab-${name}`).tabIndex = selected ? 0 : -1;
            $(`panel-${name}`).hidden = !selected;
        });
        $('status').hidden = true;
        if (focus) $(`tab-${type}`).focus();
    }
    tabs.forEach((type, index) => {
        $(`tab-${type}`).addEventListener('click', () => showTab(type));
        $(`tab-${type}`).addEventListener('keydown', event => {
            if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
            event.preventDefault();
            const next = event.key === 'Home' ? 0 : event.key === 'End' ? 1 : (index + 1) % 2;
            showTab(tabs[next], true);
        });
    });
    function situation(row) {
        return row.must_change_password ? 'Troca no próximo acesso' : row.password_expired ? 'Senha expirada' : row.expiry_state === 'unavailable' ? 'Sem data aplicável' : 'Válida';
    }
    function renderRows() {
        const filter = $('filter').value.trim().toLocaleLowerCase('pt-BR');
        const rows = reportRows.filter(row => `${row.display_name} ${row.name} ${row.sam_account_name}`.toLocaleLowerCase('pt-BR').includes(filter));
        const pages = Math.max(1, Math.ceil(rows.length / pageSize));
        page = Math.min(page, pages - 1);
        const fragment = document.createDocumentFragment();
        rows.slice(page * pageSize, (page + 1) * pageSize).forEach(row => {
            const tr = document.createElement('tr');
            [row.display_name || row.name, row.sam_account_name, date(row.last_password_change_utc), date(row.password_expiry_utc), situation(row)].forEach(value => {
                const td = document.createElement('td'); td.textContent = value; tr.append(td);
            });
            fragment.append(tr);
        });
        if (!rows.length) {
            const tr = document.createElement('tr'), td = document.createElement('td');
            td.colSpan = 5; td.textContent = filter ? 'Nenhum usuário corresponde ao filtro.' : 'Nenhum usuário atende aos critérios do relatório.'; tr.append(td); fragment.append(tr);
        }
        $('rows').replaceChildren(fragment);
        text('page', `${rows.length} usuário(s) · Página ${page + 1} de ${pages}`);
        $('prev').disabled = page === 0; $('next').disabled = page + 1 >= pages;
    }
    function renderReport(response) {
        if (response.result.status !== 'ok') { status('Não foi possível gerar o relatório no AD. Avise a TI.', true); return; }
        reportRows = response.result.data.rows; reportId = response.id; page = 0; $('filter').value = '';
        root.dataset.reportId = reportId;
        text('report-meta', `${response.result.data.total} usuário(s) · ${date(response.result.queried_at)} · Brasília · Execução ${response.build}`);
        renderRows(); $('report').hidden = false;
        status('Relatório concluído.');
    }
    $('filter').addEventListener('input', () => { page = 0; renderRows(); });
    $('prev').addEventListener('click', () => { page--; renderRows(); });
    $('next').addEventListener('click', () => { page++; renderRows(); });
    async function run(type) {
        if (busy || root.dataset.ready !== '1') return;
        const username = type === 'single' ? input.value.trim() : '';
        text('validation', ''); input.removeAttribute('aria-invalid');
        if (type === 'single' && !/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/.test(username)) {
            text('validation', 'Informe o login do AD, sem domínio, espaços ou e-mail.');
            input.setAttribute('aria-invalid', 'true'); input.focus(); return;
        }
        busy = true; button.disabled = true; input.disabled = true; $('report-submit').disabled = true;
        tabs.forEach(name => { $(`tab-${name}`).disabled = true; });
        text(type === 'single' ? 'submit' : 'report-submit', type === 'single' ? 'Consultando…' : 'Gerando relatório…');
        root.setAttribute('aria-busy', 'true');
        if (type === 'single') $('result').hidden = true;
        else { $('report').hidden = true; reportId = null; delete root.dataset.reportId; }
        status('Enviando a consulta ao Jenkins…');
        let submitted = false;
        try {
            let response = await request({action: 'start', username, query_type: type}); submitted = true;
            const id = response.id, deadline = Date.now() + 620000;
            while (response.state === 'queued' || response.state === 'running') {
                status(response.message);
                if (Date.now() > deadline) throw new Error('O tempo de acompanhamento terminou. A execução pode continuar no Jenkins.');
                await new Promise(resolve => setTimeout(resolve, 2500));
                response = await request({action: 'poll', id});
            }
            if (response.state === 'done') { if (type === 'report') renderReport(response); else render(response); }
            else status(response.message || 'Não foi possível concluir a consulta.', true);
        } catch (error) {
            status(error.name === 'AbortError' ? 'A comunicação demorou mais que o esperado. A execução pode ter sido recebida; confira com a TI antes de repetir.' : `${error.message}${submitted ? ' A execução não foi cancelada.' : ''}`, true);
        } finally {
            busy = false; button.disabled = false; input.disabled = false; $('report-submit').disabled = false;
            tabs.forEach(name => { $(`tab-${name}`).disabled = false; });
            text('submit', 'Consultar conta'); text('report-submit', 'Gerar relatório'); root.removeAttribute('aria-busy');
        }
    }
    form.addEventListener('submit', event => { event.preventDefault(); run('single'); });
    $('report-form').addEventListener('submit', event => { event.preventDefault(); run('report'); });
    $('csv').addEventListener('click', async () => {
        if (!reportId || busy) return;
        $('csv').disabled = true;
        const controller = new AbortController(), timer = setTimeout(() => controller.abort(), 30000);
        try {
            const response = await fetch(root.dataset.download, {method: 'POST', credentials: 'same-origin', signal: controller.signal,
                headers: {'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest'}, body: JSON.stringify({id: reportId, csrf: root.dataset.csrf})});
            if (!response.ok || !response.headers.get('Content-Type')?.includes('text/csv')) throw new Error('Não foi possível exportar. Confira sua sessão e gere o relatório novamente.');
            const url = URL.createObjectURL(await response.blob()), link = document.createElement('a');
            link.href = url; link.download = 'usuarios-senhas.csv'; document.body.append(link); link.click(); link.remove();
            setTimeout(() => URL.revokeObjectURL(url), 30000);
            status('CSV exportado com o relatório completo.');
        } catch (error) { status(error.name === 'AbortError' ? 'A exportação demorou mais que o esperado. Tente novamente.' : error.message, true); }
        finally { clearTimeout(timer); $('csv').disabled = false; }
    });
})();
