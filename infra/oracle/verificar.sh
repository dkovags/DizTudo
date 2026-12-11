#!/usr/bin/env bash
# Verifica se as VMs da Oracle já foram criadas pelo workflow "Oracle – criar máquina do banco".
# Só leitura: usa a CLI do GitHub (gh), sem segredos e sem tocar na Oracle. Uso: infra/oracle/verificar.sh
set -uo pipefail
WF=oracle-criar-maquina.yml
echo "== Estado do workflow =="
gh workflow list --all 2>/dev/null | grep -i oracle || echo "(workflow não encontrado)"
echo
echo "== Últimas execuções =="
gh run list --workflow="$WF" --limit 5
echo
id=$(gh run list --workflow="$WF" --limit 1 --json databaseId --jq '.[0].databaseId')
[ -n "$id" ] || { echo "Sem execuções"; exit 0; }
# Execução em andamento não entrega o log completo; as anotações (::notice::) aparecem na hora, então lemos as duas fontes.
log=$(gh run view "$id" --log 2>/dev/null || true)
job=$(gh api "repos/{owner}/{repo}/actions/runs/$id/jobs" --jq '.jobs[0].id' 2>/dev/null || true)
notas=""
[ -n "$job" ] && notas=$(gh api "repos/{owner}/{repo}/check-runs/$job/annotations" --jq '.[].message' 2>/dev/null || true)
log="$log
$notas"
echo "== Execução $id: máquinas criadas (IP público) =="
echo "$log" | grep -E "Máquina .* (criada|pronta)|já existe|Criada com" | sed 's/^[^	]*	[^	]*	//' | sort -u | tail -10 || true
echo
echo "== Últimas respostas da Oracle (capacidade/limite) =="
echo "$log" | grep -oE '"(code|message)": "[^"]*"' | sort | uniq -c | sort -rn | head -6
echo
if echo "$log" | grep -q "Máquina diztudo-bd pronta"; then
  echo "RESULTADO: A1 (diztudo-bd) criada. O workflow se desliga sozinho. Siga o handoff, fase F1."
elif echo "$log" | grep -qE "Máquina diztudo-micro-[12] criada"; then
  echo "RESULTADO: pelo menos uma Micro criada; a A1 segue sendo tentada."
else
  echo "RESULTADO: nenhuma VM criada ainda; o workflow segue tentando."
fi
