"""PD0031: prepara e acompanha o aceite da F1 (cPanel -> micro-2 com sslmode=require), aprovado pelo Diego.

1. Lê na micro-2 (SSH com a chave de host fixada) a senha do papel diztudo_api, sem imprimi-la (mascarada no log).
2. Grava host, usuário e senha em /home/kovagsco/.oracle-micro2/teste.ini no cPanel pela API (pasta 700, arquivo 600).
3. Espera o passo único do .cpanel.yml (bin/diag-oracle-micro2.php), que testa a conexão e apaga o arquivo.
4. Lê o JSON do resultado e imprime só campos seguros. No fim, apaga o arquivo de senha se ainda existir.
Não muda o config.php, o banco atual, a micro-1 nem o Neon.
"""
import ipaddress
import json
import os
import re
import sys
import time
import urllib.parse
import urllib.request

import oci
from diagnostico_recuperacao_pg17 import require, all_rows, NAME
from diagnostico_pacotes_pg17 import executar

CPANEL = "https://cpanel.kovags.com:2083"
USUARIO = "kovagsco"
HOME = "/home/kovagsco"
PASTA = HOME + "/.oracle-micro2"
ARQ = "teste.ini"
RESULTADO = "diag-oracle-micro2.json"
SAFE = re.compile(r"DIAG_(BEGIN|END)")

def api(caminho, params, post=False):
    url = CPANEL + caminho
    dados = urllib.parse.urlencode(params).encode()
    req = urllib.request.Request(url if post else url + "?" + dados.decode(), data=dados if post else None,
                                 headers={"Authorization": "cpanel %s:%s" % (USUARIO, os.environ["CPANEL_TOKEN"])})
    with urllib.request.urlopen(req, timeout=60) as r:
        return json.loads(r.read().decode())

def api2(func, **params):
    params.update(cpanel_jsonapi_user=USUARIO, cpanel_jsonapi_apiversion="2",
                  cpanel_jsonapi_module="Fileman", cpanel_jsonapi_func=func)
    return api("/json-api/cpanel", params).get("cpanelresult", {})

def uapi(func, post=False, **params):
    return api("/execute/Fileman/" + func, params, post=post)

def modo(entradas, nome):
    for e in entradas or []:
        if e.get("file") == nome or e.get("name") == nome:
            m = str(e.get("nicemode") or e.get("mode") or "")
            return m[-3:] if m else "desconhecido"
    return "ausente"

def ip_publico():
    cfg = oci.config.from_file()
    require(cfg["region"] == "sa-saopaulo-1", "Regiao inesperada.")
    opts = dict(timeout=(10, 35), retry_strategy=oci.retry.NoneRetryStrategy())
    compute = oci.core.ComputeClient(cfg, **opts)
    net = oci.core.VirtualNetworkClient(cfg, **opts)
    tenancy = os.environ["TENANCY"]
    vms = [i for i in all_rows(compute.list_instances, tenancy) if i.display_name == NAME and i.lifecycle_state == "RUNNING"]
    require(len(vms) == 1, "Identidade da micro-2 nao confirmada.")
    vnics = [net.get_vnic(a.vnic_id).data for a in all_rows(compute.list_vnic_attachments, tenancy, instance_id=vms[0].id)
             if a.lifecycle_state == "ATTACHED" and a.vnic_id]
    primary = [v for v in vnics if v.is_primary]
    require(len(primary) == 1 and primary[0].public_ip, "IP publico nao confirmado.")
    return str(ipaddress.IPv4Address(primary[0].public_ip))

def apagar_credencial():
    try:
        r = api2("fileop", op="unlink", sourcefiles=PASTA + "/" + ARQ)
        print("credencial_apagada_pelo_runner=" + str(int(bool(r.get("data")))), flush=True)
    except Exception as exc:
        print("credencial_apagar_erro=" + type(exc).__name__, flush=True)

def main():
    host = ip_publico()
    print("FASE=senha_na_vm", flush=True)
    script = "set -u\necho DIAG_BEGIN\nprintf 'SENHA_API:%s\\n' \"$(grep '^PG_SENHA_DIZTUDO_API=' /etc/diztudo/pg-credenciais.env | cut -d= -f2-)\"\necho DIAG_END\n"
    # A chave de host pode demorar a aparecer no ssh-keyscan; tenta de novo só nesse caso, sem enviar comando.
    for tentativa in range(1, 11):
        try:
            lines, _ = executar(script, SAFE, timeout=120)
            break
        except RuntimeError as exc:
            if "Chave de host esperada ausente" not in str(exc) or tentativa == 10:
                raise
            print("chave_de_host_ausente_tentativa=%d" % tentativa, flush=True)
            time.sleep(30)
    senhas = [l.split(":", 1)[1] for l in lines if l.startswith("SENHA_API:")]
    require(len(senhas) == 1 and re.fullmatch(r"[A-Za-z0-9]{40}", senhas[0]), "Senha do diztudo_api nao lida.")
    senha = senhas[0]
    print("::add-mask::" + senha, flush=True)
    print("senha_lida=1", flush=True)
    print("FASE=cpanel_arquivo", flush=True)
    api2("mkdir", path=HOME, name=".oracle-micro2", permissions="0700")
    api2("fileop", op="chmod", sourcefiles=PASTA, metadata="0700")
    r = uapi("save_file_content", post=True, dir=PASTA, file=ARQ,
             content="host=%s\nusuario=diztudo_api\nsenha=%s\n" % (host, senha))
    require(r.get("status") == 1, "cPanel recusou a gravacao do arquivo.")
    api2("fileop", op="chmod", sourcefiles=PASTA + "/" + ARQ, metadata="0600")
    m_pasta = modo(uapi("list_files", dir=HOME, show_hidden="1", include_permissions="1").get("data"), ".oracle-micro2")
    m_arq = modo(uapi("list_files", dir=PASTA, show_hidden="1", include_permissions="1").get("data"), ARQ)
    print("cpanel_pasta_modo=" + m_pasta, flush=True)
    print("cpanel_arquivo_modo=" + m_arq, flush=True)
    if m_pasta not in ("700", "desconhecido") or m_arq not in ("600", "desconhecido"):
        apagar_credencial()
        raise RuntimeError("Permissoes do arquivo de senha fora do esperado; arquivo apagado.")
    print("CREDENCIAL_NO_CPANEL=1", flush=True)
    print("FASE=aguardando_deploy", flush=True)
    prazo = time.monotonic() + 50 * 60
    res = None
    while time.monotonic() < prazo:
        r = uapi("get_file_content", dir=HOME, file=RESULTADO)
        if r.get("status") == 1 and (r.get("data") or {}).get("content"):
            res = json.loads(r["data"]["content"])
            break
        time.sleep(30)
    apagar_credencial()
    require(res is not None, "Resultado do teste nao apareceu em 50 minutos.")
    print("FASE=resultado", flush=True)
    print("pdo_pgsql=" + str(int(bool(res.get("pdo_pgsql")))), flush=True)
    for b in res.get("bases", []):
        nome = re.sub(r"[^a-z_]", "", str(b.get("base")))
        if b.get("ok"):
            print("%s_ok=1 %s_ms=%s %s_ssl=%s %s_tls=%s %s_somente_leitura=%s %s_tabelas=%s %s_versao=%s %s_cliente_cpanel=%d" % (
                nome, nome, int(b.get("ms", 0)), nome, b.get("ssl"), nome, re.sub(r"[^A-Za-z0-9.v]", "", str(b.get("tls"))),
                nome, b.get("somente_leitura"), nome, re.sub(r"\D", "", str(b.get("tabelas"))), nome,
                re.sub(r"[^0-9.]", "", str(b.get("versao"))), nome, int(b.get("cliente") == os.environ["CPANEL_IP"])), flush=True)
        else:
            print("%s_ok=0 %s_erro=%s" % (nome, nome, re.sub(r"[^A-Za-z0-9 ._:-]", "", str(b.get("erro")))[:120]), flush=True)
    print("sem_ssl_recusada=" + str(int(bool(res.get("sem_ssl_recusada")))), flush=True)
    require(res.get("todas_ok") is True, "Teste do cPanel com falhas.")
    print("ACEITE_F1_CPANEL_OK=1", flush=True)

if __name__ == "__main__":
    try:
        main()
    except RuntimeError as exc:
        print("::error::" + str(exc)); sys.exit(1)
    except Exception as exc:
        apagar_credencial()
        print("::error::Teste interrompido: " + type(exc).__name__); sys.exit(1)
