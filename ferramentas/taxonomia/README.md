# Assuntos novos da taxonomia

`novos_20261209.py` – 24 grupos e 100 assuntos aprovados pelo Diego em 09/12/2026, a partir das lacunas vistas nos
editais (tópicos que ficavam ligados só à disciplina). Gera o `insert` em `diztudo.tax_prep_catalogo` (situação
`homologado`); a entrada na taxonomia em uso é pela função `diztudo.tax_carregar` (simular antes), como manda
`claude/taxonomia-passagem.md`.

O que não virou assunto novo, porque já existia em outra disciplina (regra do assunto N:N, sem duplicar): segurança e
backup (sgi), redes (red), BI e data warehouse (cdi), comportamento organizacional (agr), restos a pagar, suprimento de
fundos, SIAFI e relatórios da LRF (fin), remédios constitucionais (con), probabilidade e gráficos (est). Para esses, o
`fluxo.py` passou a montar o lote B com as disciplinas vizinhas (`VIZ`), e `reabrir` refaz o que tinha ficado só na
disciplina; `religar.py` aplica o resultado nas estruturas já enviadas.
