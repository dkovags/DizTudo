#!/bin/sh
# Teste de modelos na classificação (11/12/2026, autorizado pelo Diego no chat): Haiku, Sonnet e Opus 5.5 nos 8 cadernos
# com gabarito do Opus (504 questões), com a chave e o prompt de produção. Só lê e mede; não grava classificação.
# Gasto previsto: cerca de US$ 2,50. Uso: sh bin/avaliar-modelos.sh (da pasta da API); saída no log de quem chama.
# Antes, confere o saldo da API com um caderno de 60 questões no Haiku; sem saldo, tenta de novo a cada 5 minutos por até 2 horas.
cd "$(dirname "$0")/.." || exit 1
php_cli=$(command -v php) || exit 1
cadernos="74687 72988 73429 11264 11265 184970 185160 259729"
tentativa=1
while :; do
  echo "--- conferência do saldo, tentativa $tentativa, em $(date "+%F %T")"
  saida=$("$php_cli" bin/acervo.php avaliar-ia --modelo=claude-haiku-5-5 --max-tokens=16000 --resumo 74687 2>&1)
  echo "$saida"
  case "$saida" in *"créditos da API acabaram"*) ;; *) break;; esac
  if [ "$tentativa" -ge 24 ]; then echo "--- sem saldo depois de 2 horas; fim em $(date "+%F %T")"; exit 1; fi
  tentativa=$((tentativa + 1))
  sleep 300
done
for modelo in claude-haiku-5-5 claude-sonnet-5-5 claude-opus-5-5; do
  echo "--- $modelo em $(date "+%F %T")"
  "$php_cli" bin/acervo.php avaliar-ia --modelo=$modelo --max-tokens=16000 --resumo $cadernos
  echo "Código de saída ($modelo): $?"
done
echo "--- fim em $(date "+%F %T")"
