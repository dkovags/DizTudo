"""PD0031 – F3: ensaio de carga Neon -> micro-2 (só roda depois do sim do Diego no chat).

No runner: lê do segredo DIZTUDO_CONFIG (já extraído para um JSON 600 pelo passo anterior, só a chave da API do
Neon e os hosts, sem senhas); para cada um dos 7 projetos confere id, região, versão, nome e ramo padrão e
informa se o endpoint é o mesmo do segredo; confere o tráfego do mês (limite gratuito de 5 GB por projeto) e para se algum passar de 3,8 GB;
pede à API a string de conexão direta do neondb_owner (nunca impressa, mascarada no log) e monta um arquivo de
serviço do libpq com sslmode=verify-full. Na micro-2 (SSH com a chave de host fixada): grava esse arquivo em
/run (tmpfs, 600) e solta o infra/oracle/f3_ensaio_micro2.sh com systemd-run; acompanha o resultado a cada
90 s e, no fim, confere que o arquivo de serviço sumiu. No Neon só lê: nada é escrito nem apagado.
Não muda cPanel, config.php, micro-1, nem cria ou remove VMs. O projeto steep-truth-72186824 nunca é tocado.
"""
import json
import os
from pathlib import Path
import re
import sys
import time
import urllib.parse
import urllib.request

from diagnostico_recuperacao_pg17 import require
from diagnostico_pacotes_pg17 import executar

API = "https://console.neon.tech/api/v2"
PROIBIDO = "steep-truth-72186824"
# Ordem do handoff (menor para maior); o central por último.
PROJETOS = [
    ("cebraspe_antigas", "small-sun-21191105", "q_cebraspe_antigas"),
    ("grupo_b", "bitter-leaf-49520552", "q_grupo_b"),
    ("fgv", "steep-king-99318951", "q_fgv"),
    ("fcc", "crimson-fog-89427472", "q_fcc"),
    ("cebraspe", "crimson-mud-97915994", "q_cebraspe"),
    ("grupo_a", "weathered-silence-06572564", "q_grupo_a"),
    ("central", "lively-cherry-46934510", "central"),
]
RAMO_CENTRAL = "br-winter-bar-b60xwh5c"
LIMITE_TRAFEGO = 3_800_000_000  # o central gasta uns 0,6 GB no ensaio; o teto gratuito é 5 GB
SAFE = re.compile(r"DIAG_(BEGIN|END)|PHASE=[a-z_]+|[A-Za-z0-9_]+=[A-Za-z0-9_.:+~-]{0,80}")
HOST_RE = re.compile(r"(ep-[a-z0-9-]+)\.(c-\d+\.)?sa-east-1\.aws\.neon\.tech")

def api(caminho, chave):
    req = urllib.request.Request(API + caminho, headers={"Authorization": "Bearer " + chave, "Accept": "application/json"})
    with urllib.request.urlopen(req, timeout=60) as r:
        return json.loads(r.read().decode())

def endpoint_do_config(host):
    m = HOST_RE.fullmatch(host or "")
    return m.group(1).removesuffix("-pooler") if m else ""

SILENCIO = re.compile(r"DIAG_(BEGIN|END)")

def ssh(script, timeout, safe=SAFE):
    for tentativa in range(1, 11):
        try:
            return executar(script, safe, timeout=timeout)[0]
        except RuntimeError as exc:
            if "Chave de host esperada ausente" not in str(exc) or tentativa == 10:
                raise
            print("chave_de_host_ausente_tentativa=%d" % tentativa, flush=True)
            time.sleep(30)

def trafego(chave):
    out = {}
    for base, projeto, _ in PROJETOS:
        p = api("/projects/" + projeto, chave)["project"]
        out[base] = int(p.get("data_transfer_bytes") or 0)
    return out

def main():
    cfg = json.loads(Path(os.environ["NEON_CFG_FILE"]).read_text())
    chave = cfg["api_key"]
    require(re.fullmatch(r"[A-Za-z0-9_]{20,}", chave or ""), "neon.api_key ausente no config.php.")
    print("::add-mask::" + chave, flush=True)
    hosts = dict(cfg.get("bases") or {}); hosts["central"] = cfg.get("central")

    print("FASE=neon_conferencia", flush=True)
    servico = []
    for base, projeto, _ in PROJETOS:
        require(projeto != PROIBIDO, "Projeto bloqueado.")
        p = api("/projects/" + projeto, chave)["project"]
        require(p["id"] == projeto and p["region_id"] == "aws-sa-east-1" and int(p["pg_version"]) == 17, "Projeto inesperado: " + base)
        if base != "central":
            require(p["name"] == "diztudo-questoes-" + base.replace("_", "-"), "Nome do projeto divergente: " + base)
        ramos = api("/projects/%s/branches" % projeto, chave)["branches"]
        padrao = [r["id"] for r in ramos if r.get("default")]
        require(len(padrao) == 1, "Ramo padrao nao confirmado: " + base)
        ramo = padrao[0]
        if base == "central":
            require(ramo == RAMO_CENTRAL, "Ramo do central divergente.")
        q = urllib.parse.urlencode(dict(branch_id=ramo, database_name="neondb", role_name="neondb_owner", pooled="false"))
        uri = api("/projects/%s/connection_uri?%s" % (projeto, q), chave)["uri"]
        u = urllib.parse.urlsplit(uri)
        senha = urllib.parse.unquote(u.password or "")
        require(re.fullmatch(r"[A-Za-z0-9_]{8,}", senha), "Senha em formato inesperado: " + base)
        print("::add-mask::" + senha, flush=True)
        m = HOST_RE.fullmatch(u.hostname or "")
        require(u.scheme in ("postgres", "postgresql") and u.username == "neondb_owner" and u.path == "/neondb"
                and m is not None and "-pooler" not in m.group(1), "String de conexao inesperada: " + base)
        # Informativo: o segredo DIZTUDO_CONFIG pode estar defasado (o central foi trocado no servidor em 09/12).
        print("neon_%s_mesmo_endpoint_do_segredo=%d" % (base, int(m.group(1) == endpoint_do_config(hosts.get(base)))), flush=True)
        servico.append("[neon_%s]\nhost=%s\nport=5432\nuser=neondb_owner\npassword=%s\ndbname=neondb\n"
                       "sslmode=verify-full\nsslrootcert=system\nconnect_timeout=30\napplication_name=diztudo-f3-ensaio\n"
                       % (base, u.hostname, senha))
        print("neon_%s_ok=1" % base, flush=True)

    antes = trafego(chave)
    for base, v in antes.items():
        print("trafego_mes_mb_%s=%d" % (base, v // 1_000_000), flush=True)
    altos = [b for b, v in antes.items() if v > LIMITE_TRAFEGO]
    require(not altos, "Trafego do mes acima de 3,8 GB em: " + ",".join(altos) + "; nada foi iniciado.")

    print("FASE=vm_inicio", flush=True)
    job = (Path(__file__).parent / "f3_ensaio_micro2.sh").read_text()
    require("F3SVC" not in job and "F3SH" not in job, "Delimitador em conflito.")
    inicio = ("set -euo pipefail\nexport LC_ALL=C\numask 077\necho DIAG_BEGIN\n"
              "if systemctl is-active --quiet diztudo-f3-ensaio; then echo ja_em_execucao=1; exit 3; fi\n"
              "systemctl reset-failed diztudo-f3-ensaio >/dev/null 2>&1 || true\n"
              "install -d -m 700 -o root -g root /run/diztudo-f3\n"
              "cat > /run/diztudo-f3/pg_service.conf <<'F3SVC'\n" + "".join(servico) + "F3SVC\n"
              "chmod 600 /run/diztudo-f3/pg_service.conf\n"
              "install -d -m 700 -o root -g root /root/diztudo-f3\n"
              "cat > /root/diztudo-f3/ensaio.sh <<'F3SH'\n" + job + "F3SH\n"
              "chmod 700 /root/diztudo-f3/ensaio.sh\n"
              "bash -n /root/diztudo-f3/ensaio.sh && echo script_sintaxe_ok=1\n"
              "rm -f /var/lib/diztudo-f3/resultado.env\n"
              "systemd-run --quiet --unit=diztudo-f3-ensaio --collect --property=Nice=5 --setenv=F3_LIMPAR=1 /bin/bash /root/diztudo-f3/ensaio.sh\n"
              "echo ensaio_iniciado=1\necho DIAG_END\n")
    linhas = ssh(inicio, 180)
    require("ensaio_iniciado=1" in linhas, "Ensaio nao iniciou.")

    print("FASE=acompanhamento", flush=True)
    vistas = set()
    prazo = time.monotonic() + 160 * 60
    leitura = ("set -u\necho DIAG_BEGIN\ncat /var/lib/diztudo-f3/resultado.env 2>/dev/null\n"
               "if systemctl is-active --quiet diztudo-f3-ensaio; then echo unidade_ativa=1; else echo unidade_ativa=0; fi\necho DIAG_END\n")
    final = []
    while time.monotonic() < prazo:
        time.sleep(90)
        try:
            linhas = ssh(leitura, 120, SILENCIO)
        except RuntimeError as exc:
            print("leitura_falhou=" + re.sub(r"[^A-Za-z0-9_]", "_", str(exc))[:60], flush=True)
            continue
        final = [l for l in linhas if l not in ("DIAG_BEGIN", "DIAG_END") and not l.startswith("unidade_ativa=")]
        for l in final:
            if l not in vistas:
                vistas.add(l)
                print("vm " + l if SAFE.fullmatch(l) else "vm linha_descartada", flush=True)
        if "F3_FIM=1" in final or "unidade_ativa=0" in linhas:
            break
    print("FASE=limpeza", flush=True)
    fim = ssh("set -u\necho DIAG_BEGIN\nsystemctl stop diztudo-f3-ensaio >/dev/null 2>&1 || true\nrm -rf /run/diztudo-f3\n"
              "if test -e /run/diztudo-f3; then echo servico_apagado=0; else echo servico_apagado=1; fi\necho DIAG_END\n", 120)
    require("servico_apagado=1" in fim, "Arquivo de servico ainda na VM.")
    depois = trafego(chave)
    for base, v in depois.items():
        print("trafego_ensaio_mb_%s=%d" % (base, (v - antes[base]) // 1_000_000), flush=True)
        print("trafego_mes_depois_mb_%s=%d" % (base, v // 1_000_000), flush=True)
    v = dict(l.split("=", 1) for l in final if "=" in l)
    require("F3_FIM=1" in final, "Ensaio nao terminou no prazo.")
    falhas = [b for b, _, _ in PROJETOS if v.get("ok_" + b) != "1"]
    require(v.get("bases_ok") == "7" and not falhas, "Ensaio com falhas em: " + ",".join(falhas))
    print("F3_ENSAIO_OK=1", flush=True)

if __name__ == "__main__":
    try:
        main()
    except RuntimeError as exc:
        print("::error::" + str(exc)); sys.exit(1)
    except Exception as exc:
        print("::error::Ensaio interrompido: " + type(exc).__name__); sys.exit(1)
