# Semente da taxonomia em preparação (PD0022)

Gera `backend/sementes/taxonomia_v75.json.gz` a partir da planilha mestre do ChatGPT
("DizTudo – PD0022 – Taxonomia e auditoria consolidada", exportada como `planilha.xlsx` nesta pasta, fora do Git).

1. `python3 -I 1_resolver_exatos.py` – para cada par exato da aba Reaproveitamento v31, o parecer mais recente
   (Validação contextual v14 e as abas v15–v30 pela coluna "Linha contextual v14"; v12 pela linha) e a conferência das chaves
   no Catálogo candidato v34. Grava `exatos.json`.
2. `python3 -I 2_gerar_semente.py` – junta os 4.848 pares da fila incremental (abas v32–v74, parecer do ChatGPT,
   situação `proposto`), os 2.763 exatos e os 686 grupo/texto (parecer do grupo nas abas v9–v11; situação `pendente`), mais
   as Disciplinas v34 e o Catálogo candidato v34.

A manutenção carrega cada semente uma vez (tabela `diztudo.tax_prep_cargas`) e nunca sobrescreve o que já foi revisado no
banco. Depois da carga, a revisão acontece direto nas tabelas `diztudo.tax_prep_*` (migração 036); a planilha deixa de ser a fonte.
