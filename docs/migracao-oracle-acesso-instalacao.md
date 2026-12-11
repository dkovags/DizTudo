# Oracle: como chegar às VMs e instalar o PostgreSQL 17

Complemento do `migracao-oracle-handoff.md` (11/12/2026). Escrito porque a instalação travou, e o travamento é de **acesso**, não do PostgreSQL.

## 1. O que está travando (fatos dos registros)

- A execução 48711092331 (diagnóstico F1) falhou: o Oracle Cloud Agent não respondeu em nenhuma das duas AMD dentro de 3 minutos. Provável causa: o plugin *Compute Instance Run Command* não está habilitado, ou o agente ainda não o carregou.
- Não existe a chave privada SSH correspondente a `infra/oracle/diztudo-bd.pub` no ambiente do Codex. O ambiente do Codex provavelmente também não abre conexões de saída na porta 22.
- A micro-1 é a antiga *Systems* renomeada. Ela já tinha serviços e uma chave desconhecida. Não mexer nela agora.
- A micro-2 foi criada pelo nosso workflow, tem só o sistema operacional e a chave `diztudo-bd.pub`. É o destino do banco e a única onde se pode agir sem risco.

Regra: não repetir o *Run Command* como está nem pedir senha ao Diego. Use os caminhos abaixo, na ordem, cada um com o "sim" dele no chat.

## 2. Caminhos de acesso, em ordem de preferência

**A. SSH a partir do GitHub Actions (preferido).** O *runner* do GitHub alcança o IP público da micro-2 na porta 22 (a rede criada pelo workflow tem a regra padrão de entrada para a 22; confirmar com leitura da *security list*). Pré-requisito: o Diego tem o arquivo da chave privada (provavelmente baixado quando o par foi criado no console da Oracle) e cadastra o conteúdo como segredo do repositório `ORACLE_SSH_PRIVATE_KEY`, ele mesmo, na tela do GitHub. A chave nunca passa pelo chat nem pelo repositório.
- Workflow com `workflow_dispatch` e `push` só em `main`, nunca `pull_request`; `ssh -i` com `StrictHostKeyChecking=accept-new` na primeira vez e a impressão digital registrada; usuário `opc` (Oracle Linux).
- O workflow executa apenas scripts versionados em `infra/oracle/` (comandos fixos, idempotentes) e imprime só campos saneados, como o `diagnostico_f1.py` já faz.
- Se o Diego não tiver mais a chave privada, ir para B.

**B. Habilitar o *Run Command* na micro-2.** Com aprovação, atualizar só essa instância (`update-instance` com `agent-config` e o plugin *Compute Instance Run Command* em `ENABLED`), esperar uns 10 minutos e rodar o diagnóstico de novo, com prazo maior (10 minutos, consulta a cada 15 segundos). Com o agente respondendo, o primeiro comando útil é instalar uma **chave SSH nova** em `~opc/.ssh/authorized_keys`, cujo par o Diego gera e guarda, para passar ao caminho A. Não alterar o agente da micro-1.

**C. Console serial (último recurso, manual).** Conexão de console da Oracle com um par novo; o Oracle Linux não tem senha de `opc`, então exige entrar pelo modo de recuperação. É trabalho do Diego, passo a passo. Só se A e B falharem.

**Não fazer:** recriar a micro-2 com *cloud-init* (termina recurso e a capacidade das AMD é escassa); abrir a 22 para um *runner* autohospedado; colocar chave, senha ou *string* de conexão no repositório público.

## 3. Instalação do PostgreSQL 17 na micro-2 (depois do acesso)

Script único e idempotente em `infra/oracle/instalar_postgres.sh`, executado pelo workflow do caminho A. Cuidados que costumam quebrar neste ambiente:

1. **Memória:** com 1 GB o `dnf` pode morrer por falta de RAM. Criar swap de 2 GB antes (`fallocate`, `chmod 600`, `mkswap`, `swapon`, linha no `fstab`), conferindo o espaço livre.
2. **Módulo do sistema:** no Oracle Linux 9 há um PostgreSQL embutido que conflita. Rodar `sudo dnf -qy module disable postgresql` antes.
3. **Repositório oficial (PGDG):** `sudo dnf install -y https://download.postgresql.org/pub/repos/yum/reporpms/EL-9-x86_64/pgdg-redhat-repo-latest.noarch.rpm`. A micro é x86_64 (a A1 será `aarch64`: lá o endereço muda para `EL-9-aarch64`). Conferir antes que a VM sai para a internet (`curl -sI https://download.postgresql.org`).
4. **Pacotes:** `postgresql17-server` e `postgresql17-contrib` (o `pg_trgm` vem no *contrib*).
5. **Inicialização:** `sudo /usr/pgsql-17/bin/postgresql-17-setup initdb`, depois `systemctl enable --now postgresql-17`. Não existe `postgresql.service`, o nome é `postgresql-17`.
6. **Configuração em `postgresql.conf`/`pg_hba.conf`:** `listen_addresses` com o IP privado, `ssl=on` (certificado autoassinado na primeira versão), `password_encryption=scram-sha-256`, só linhas `hostssl` para o IP de saída do cPanel e o ajuste de memória da seção 3 do handoff (`shared_buffers=128MB`, `work_mem=1MB`, `max_connections=15`).
7. **Duas camadas de firewall, as duas fechadas por padrão:** (a) *security list* da Oracle com entrada TCP 5432 só do IP do cPanel `/32` (esse IP está em `backup_execucoes`, `diag_portas`, campo `ip_saida`; o IP de hospedagem compartilhada pode mudar, então registrar isso como risco); (b) `firewalld` na VM com regra equivalente. Nunca `0.0.0.0/0`.
8. **SELinux:** manter ativo. Se o diretório de dados for movido, usar `semanage fcontext` e `restorecon`.
9. **Verificação antes de declarar instalado:** `psql -c 'select version()'` pela VM e, em outra etapa, uma conexão `pdo_pgsql` do cPanel (só leitura). Papéis e *databases* vazios só depois disso; carga de dados é fase própria (F3), com aprovação.

## 4. Pedido ao Diego (uma vez)

- Dizer onde está a chave privada SSH do par `diztudo-bd.pub`, **sem colar o conteúdo no chat**. Se existir, cadastrá-la como segredo `ORACLE_SSH_PRIVATE_KEY` no GitHub.
- Se não existir, aprovar o caminho B.

## 5. Registro de execução – 11/12/2026

- Caminho A aprovado e confirmado na execução [48713482898](https://github.com/dkovags/DizTudo/actions/runs/48713482898): micro-2, Oracle Linux 9.8, x86_64, sudo disponível, 945 MiB RAM, 601 MiB disponíveis, 944 MiB de swap inicial, 23.835 MiB livres na raiz, PGDG HTTP 200. Chave SSH correspondente à pública versionada. A micro-1 não foi acessada.
- Instalação local aprovada pelo usuário no chat. Execução [48714153497](https://github.com/dkovags/DizTudo/actions/runs/48714153497): identidade SSH fixada, swap ampliado a 2.064 MiB; sessão interrompida na fase packages (SSH 255, sem diagnóstico específico no log do runner). Não declarar PostgreSQL instalado nem repetir a instalação às cegas.
- Diagnóstico de recuperação somente leitura disparado na execução [48715885634](https://github.com/dkovags/DizTudo/actions/runs/48715885634), para verificar pacotes, serviço, cluster, processos e indicadores saneados de erros/OOM. Aguardar evidência do estado efetivo antes de retomar. Sem alteração do Neon, cPanel, micro-1 ou abertura da porta 5432. O instalador inicial mantém o banco no loopback; rede cPanel é etapa posterior.

- Recuperação [48715885634](https://github.com/dkovags/DizTudo/actions/runs/48715885634) falhou antes de executar comandos remotos: OCI RUNNING e chave do cliente correta; nenhuma correspondência da chave do host obtida em ssh-keyscan. O erro anterior não distingue falta de resposta de divergência da chave. Revisão [48716120223](https://github.com/dkovags/DizTudo/actions/runs/48716120223) separa TCP 22, banner SSH e presença da impressão digital esperada, com até três sondagens limitadas. Não substitui a chave fixada, não altera a VM e não reinstala pacotes. Se persistir indisponibilidade, investigar pela OCI (métricas e console); qualquer reinício ou mudança do agente exige autorização específica.

- Diagnóstico discriminado [48716120223](https://github.com/dkovags/DizTudo/actions/runs/48716120223): três conexões TCP 22 bem-sucedidas, três timeouts no banner SSH, zero chaves recebidas em todas as sondagens. Não há evidência de rotação da chave. Instância RUNNING no plano de controle, mas protocolo SSH indisponível. Encerrar sondagens repetitivas; investigar métricas e console OCI, considerar reinício controlado somente mediante autorização explícita do usuário, exclusivamente na micro-2. Não repetir instalação antes de reconciliar estado do RPM/dnf, swap e cluster.

- Reinício controlado da micro-2 autorizado explicitamente no chat em 11/12/2026. Workflow de uso único [48716572230](https://github.com/dkovags/DizTudo/actions/runs/48716572230), commit 65607f6, solicita SOFTRESET uma vez, sem RESET imediato nem repetição automática; depois verifica a mesma impressão digital SSH, uptime, swap, pacotes, serviço e indicadores de falha. Não confundir disparo do workflow com confirmação de reinício. Não altera micro-1, rede, Neon ou cPanel, nem executa instalador. Após recuperar SSH, reconciliar o estado dos pacotes e retomar a instalação autorizada de forma desacoplada via systemd, sem carga de dados.

- SOFTRESET [48716572230](https://github.com/dkovags/DizTudo/actions/runs/48716572230) concluído: SSH e chave fixada recuperados, uptime 72 s, swap 2064 MiB, sem pacotes PGDG instalados naquele instante. Segunda instalação [48767997991](https://github.com/dkovags/DizTudo/actions/runs/48767997991) executada via systemd sem perda de SSH, falhou em pgdg_packages. Diagnóstico [48774342368](https://github.com/dkovags/DizTudo/actions/runs/48774342368): RPM do repositório PGDG instalado, servidor/contrib ausentes, cluster ausente, nenhum processo de pacotes ativo; 2 erros de metadados associados a pgdg-common, 12 registros relacionados a OOM no boot atual. A documentação oficial PGDG de 10/11/2026 descreve a ausência da variável releasever_minor no Oracle Linux: https://yum.postgresql.org/news/repo-rpms-follow-os-minor-version/. Hipótese de URL rhel-9.-x86_64 ainda não comprovada no log bruto da VM; correção recomendada pelo mantenedor é --releasever-minor explícito. Instalador corrigido no commit 2cf8c07, usa VERSION_ID real, testa repomd.xml dos dois repos e evita repetir desativação do módulo quando já desativado. Executor 2dc806a preserva tentativa v2 e usa tarefa v3 separada com limites existentes e bloqueio de concorrência. A terceira execução ainda não foi disparada: integração não permite alteração do workflow para disparo; execução manual nova na main do workflow existente é necessária. Não reiniciar a VM nem abrir rede do banco; verificar INSTALL_VERIFIED antes de homologar instalação local.

- Terceira execução [48774838456](https://github.com/dkovags/DizTudo/actions/runs/48774838456) bloqueada pelo bash -n por duplicação acidental; corrigida em 7c3352f. Quarta execução [48775314520](https://github.com/dkovags/DizTudo/actions/runs/48775314520) confirmou sintaxe, SSH, PGDG repomd.xml common e 17 e início da tarefa v3. Durante a fase pgdg_packages, swap livre caiu de 1756 MiB a zero, RAM disponível a 53 MiB; três falhas de acompanhamento SSH. Não há confirmação do desfecho da tarefa local. Não executar novamente instalação nem reiniciar sem reconciliar estado, inclusive unidade v3, RPM, cluster e serviço. Reavaliar estratégia: resolver dependências em ambiente compatível OL9.8 x86_64 externo, preparar conjunto mínimo de RPMs oficiais assinados, verificar integridade, testar transação local sem consultar grandes índices DNF e preservar limites de memória. Alternativa é aguardar A1, sem gasto. Não mudar versão PostgreSQL nem usar micro-1 sem aprovação. Não modificar rede, cPanel ou Neon.

- Continuidade autorizada no chat. Diagnóstico de reconciliação v3 atualizado em f00d37f: estado da unidade, última fase, marcador INSTALL_CONFIRMED, RAM/swap livre, pressão de memória, leitura RPM e versão PostgreSQL se ativo. Aguardar resultado efetivo antes de alterar a VM ou preparar nova transação. Execução manual do workflow de diagnóstico existente na main é necessária enquanto o disparo pela integração permanecer indisponível. Nenhum reinício ou reinstalação autorizado nesta etapa de leitura.
