# GLPI AD Insights

Consulta de estado de contas e expiração de senha do Active Directory a partir do GLPI. O plugin chama um único job Jenkins; a identidade do agente Windows realiza apenas leituras do diretório. O nome técnico do plugin é **`adconsulta`**.

## Problema e funcionalidades

Centralizar consultas evita distribuir acesso administrativo ao diretório para quem precisa apenas entender o estado de uma conta.

- Consulta individual por sAMAccountName, com validação estrita de entrada.
- Situação da conta, exigência de troca de senha, expiração e indicadores de bloqueio.
- Relatório de contas habilitadas com expiração de senha ativada; limite de 5.000 linhas, sem retornar relatório parcial quando excedido.
- **Escopo do relatório: diretório inteiro acessível no DC configurado.** Não há `SearchBase` imposto pelo código nem filtro por OU ou entidade GLPI. O limite de linhas protege o tamanho da resposta, não restringe autorização ou escopo organizacional. Só habilite o relatório para perfis autorizados a esse conjunto de dados; se precisar limitar por OU, implemente e valide um SearchBase administrado antes de usar.
- Filtro local, paginação e CSV completo com neutralização de fórmulas de planilha.
- Controle por perfil ativo do GLPI, CSRF e resultados vinculados ao usuário e à sessão.
- Token Jenkins cifrado via GLPIKey quando salvo pela interface; nunca devolvido ao navegador.
- Correlação UUID → fila → execução → artefato; submissão incerta não é repetida automaticamente.

## Arquitetura

```mermaid
flowchart LR
    B[Navegador autenticado] -->|POST + CSRF| G[Plugin GLPI]
    G -->|HTTPS / token de escopo mínimo| J[Job Jenkins aprovado]
    J -->|agente dedicado / guardas de host e SID| W[PowerShell 5.1]
    W -->|Get-ADUser somente leitura| D[Controlador configurado]
    W --> R[resultado.json]
    R --> J
    J -->|artefato correlacionado| G
```

`adconsulta/` contém o plugin, `runner/Query-AdPassword.ps1` o contrato de leitura e `runner/Jenkinsfile` o pipeline autocontido. O PowerShell incorporado ao pipeline deve permanecer idêntico ao arquivo avulso; um teste compara ambos. `tests/` usa somente dados sintéticos, cmdlets simulados e doubles das APIs GLPI.

## Compatibilidade e limites de validação

- Metadados do plugin declaram GLPI **10.x–12.x**; há seleção de bootstrap/assets para as gerações antigas e novas. Essa faixa **não foi homologada ponta a ponta neste projeto**.
- PHP com cURL e os requisitos da versão GLPI utilizada; testes locais executados em PHP 8.4.28.
- Jenkins com Pipeline e suporte ao step PowerShell; agente Windows dedicado com Windows PowerShell 5.1, RSAT/ActiveDirectory e acesso ADWS ao DC.
- Interface em português; datas de saída e CSV em `America/Sao_Paulo`; contrato JSON em UTC.

Os testes locais não carregam GLPI real, não abrem conexão Jenkins/AD e não demonstram autenticação real, TLS de rede ou implantação funcional. O último logon e erro de senha são atributos do **DC consultado**, não histórico de eventos nem necessariamente uma entrada em computador/RDP. Uma data de bloqueio retida pode não representar um bloqueio atual. Consultas individuais não alteram senhas, desbloqueiam contas ou modificam objetos.

## Configuração do laboratório

Não há endereço, identidade ou credencial utilizável por padrão. Exemplos são fictícios: `https://jenkins.example.invalid`, `dc.example.invalid` e `192.0.2.10`.

### 1. Agente e job Jenkins

Prepare um agente Windows dedicado, com identidade de serviço de privilégio mínimo e apenas os direitos de leitura necessários. Configure o rótulo `adconsulta-lab` ou altere a constante `agentLabel` no pipeline. Nas propriedades **administrativas do nó**, defina:

| Variável | Função |
| --- | --- |
| `ADCONSULTA_AGENT_HOST` | Nome exato do computador autorizado; comparado com `COMPUTERNAME` |
| `ADCONSULTA_AGENT_SID` | SID exato da identidade de serviço autorizada |
| `ADCONSULTA_DIRECTORY_SERVER` | Endpoint do DC, sem protocolo ou porta; por exemplo `dc.example.invalid` |

Essas variáveis **não são parâmetros do job**. Valores ausentes ou incompatíveis bloqueiam a execução. Restrinja alteração de nó/job/script a administradores; as guardas não defendem contra um administrador Jenkins malicioso.

O parâmetro `DIRECTORY_SERVER` é a expectativa enviada pelo PHP e vinculada à consulta, não uma seleção livre de DC: o runner exige igualdade exata com `ADCONSULTA_DIRECTORY_SERVER` do nó **antes de chamar Get-ADUser**, nos modos individual e relatório. O relatório inclui `data.directory_server`; o PHP exige correspondência com a consulta e a configuração atual antes de exibir ou exportar, inclusive para respostas em cache. Consultas antigas sem essa vinculação devem ser refeitas.

Crie um job Pipeline dedicado e cole `runner/Jenkinsfile` integralmente. Ele valida host/identidade antes de limpar o workspace, materializa o script, transporta parâmetros por ambiente, serializa execuções e arquiva apenas `resultado.json`. A limpeza implica que esse workspace deve ser exclusivo do job. Não use o runner como comando genérico nem aceite credenciais do solicitante.

Após a tentativa de arquivamento, um `finally` remove somente a cópia `resultado.json` do workspace; o artefato arquivado segue a retenção Jenkins. Falha de limpeza faz o build falhar; se o arquivamento também falhou, essa falha original é preservada e a falha adicional é registrada. Interrupção abrupta do agente pode impedir o `finally`; mantenha ACLs e procedimentos de limpeza para esse caso.

Autorize a identidade de integração GLPI somente a ler e executar esse job, consultar fila/build e ler seus artefatos (incluindo permissões mínimas de leitura do Jenkins necessárias na instalação). Não conceda administração nem execução de scripts. O timeout inclui espera por executor, não a fila anterior ao início do pipeline. Falhas de aplicação são retornadas no JSON; `SUCCESS` do Jenkins, sozinho, não significa consulta bem-sucedida.

### 2. Plugin GLPI

1. Faça backup do banco, chave GLPI e configuração, com proteção equivalente à de credenciais.
2. Copie **somente `adconsulta/`** para `plugins/adconsulta` do laboratório. Não exponha `runner/` ou `tests/` pelo servidor web.
3. Confirme que o diretório de documentos GLPI está fora da raiz pública ou protegido contra acesso direto. O plugin grava resultados e auditoria em `GLPI_DOC_DIR/_plugins/adconsulta`; modos POSIX não substituem ACLs no Windows.
4. Disponibilize `ADCONSULTA_DIRECTORY_SERVER` ao processo PHP/web, com o **mesmo valor exato** configurado no nó Jenkins. Reinicie apenas o serviço pertinente se necessário. A ausência desabilita novas consultas; um DC inesperado invalida os diagnósticos recebidos.
5. Instale e ative o plugin. Na página de configuração, informe URL HTTPS, usuário/token Jenkins e caminho do job. Por padrão, somente administradores com direito `config/UPDATE` podem usar o plugin; libere explicitamente os perfis centrais necessários. Isso não concede direito de configurar a integração.
6. Use “Testar conexão”: consulta somente metadados do job, sem salvar nem executar consulta AD. Depois salve e faça uma consulta sintética autorizada para validar o fluxo completo.

Ao mudar a origem Jenkins (protocolo, hostname ou porta efetiva), informe um token novo explicitamente, tanto ao salvar quanto ao testar sem salvar. Um campo vazio nunca encaminha o token salvo para outra origem. Mudanças apenas de caminho, caixa do hostname ou porta HTTPS explícita `443` mantêm a mesma origem e permitem preservar o token; HTTP continua proibido.

A configuração opcional `GLPI_CONFIG_DIR/adconsulta.php` é lida pelo plugin; **nenhum arquivo de configuração é distribuído**. Prefira a interface administrativa para cifrar o token; configurações salvas nela prevalecem sobre esse arquivo. O valor do DC é administrado pelo ambiente, não pela interface.

### TLS e armazenamento

Verificação de certificado e hostname permanece obrigatória. Usa-se o repositório de confiança do PHP/sistema; **não há CA privada incluída**, bypass de TLS ou exceção por hostname. Se o laboratório usar CA própria, o operador deve configurá-la fora deste repositório no trust store apropriado do PHP/cURL, verificar cadeia e hostname e testar a conexão. Não publique certificados privados, chaves ou tokens.

Resultados incluem dados pessoais; restrinja acesso ao GLPI, arquivos, logs, artefatos e backups. A limpeza oportunista, acionada por consultas no máximo uma vez por hora por sessão, remove resultados com mais de 7 dias e auditoria com mais de 30 dias; não é um agendador nem garante expurgo sem uso. Jenkins retém builds/artefatos por até 7 dias ou 20 execuções. Reveja a política e a cobertura de backups do laboratório. O CSV contém todo o relatório, mesmo com filtro ativo na tela.

### Reversão

Desative o plugin e bloqueie novas execuções do job. Confira execuções pendentes: timeout da interface não cancela Jenkins. Desinstalar preserva deliberadamente auditoria e configuração. Remova o diretório do plugin apenas após o encerramento; revogue o token, retire as variáveis do serviço/nó e elimine configurações/artefatos conforme a política de retenção. Preserve backups para recuperação e não apague dados de outros plugins. Não há alterações de objetos AD a desfazer.

## Testes locais reproduzíveis

Pré-requisitos: PHP CLI com cURL, Python 3 e Node.js 20+. Não há pacotes npm/pip adicionais.

```sh
php tests/access.php
php tests/service.php adconsulta
php tests/settings.php
php tests/retention.php adconsulta
php tests/tls.php
node --check adconsulta/public/js/config.js
node --check adconsulta/public/js/consulta.js
python -B -m unittest discover -s tests -p test_runner.py -v
```

Para os testes do runner, defina `TMPDIR` para um diretório temporário **existente e autorizado**. No Bash: `export TMPDIR=/caminho/temporario`. No PowerShell: `$env:TMPDIR = 'C:/caminho/temporario'`. Em sistemas sem `powershell.exe`, os testes de execução do runner e da limpeza são explicitamente ignorados; os testes estáticos restantes continuam. Os doubles impedem chamadas AD, inclusive nos cenários de erro. A limpeza é executada localmente em fixtures que preservam arquivos vizinhos e uma cópia arquivada sintética; isso não equivale a executar o pipeline em Jenkins. O teste de symlink da retenção informa um skip quando o sistema não permite criá-lo; não é evidência de validação de symlinks nessa plataforma.

`tests/tls.php` verifica opções estritas e validação do endpoint **sem handshake de rede**. Os testes PHP cobrem autorização, correlação, tipos/datas/limites, proteção do CSV, configuração e retenção. Rode também `php -l` em todos os PHP antes de empacotar. Não execute fixtures pela web.

## Licenciamento

Distribuído sob **GPL-3.0-or-later**, preservando o aviso de `adconsulta/setup.php`. Consulte [LICENSE](LICENSE). GLPI, Jenkins e demais componentes mantêm seus próprios termos.
