-- Ajustes da verificação da estrutura (06/12/2026, autorizados pelo Diego). Aplicada pelo MCP comando a comando
-- (os índices com CONCURRENTLY não rodam dentro de transação; esta migração não usa begin/commit).
--   1. acervo_arquivos.url: o reaproveitamento de PDF repetido procurava por url varrendo a tabela inteira
--   2. acervo_arquivos_evento era o começo do índice único (banca, evento, nome_arquivo): redundante
--   3. índices nas chaves estrangeiras edital_cargos.cargo_id e edital_conteudos.disciplina
--   4. valores permitidos nas colunas de situação (os que o código grava hoje); NOT VALID + VALIDATE para não travar a tabela
create index concurrently if not exists acervo_arquivos_url on diztudo.acervo_arquivos (url);
drop index concurrently if exists diztudo.acervo_arquivos_evento;
create index concurrently if not exists edital_cargos_cargo on diztudo.edital_cargos (cargo_id);
create index concurrently if not exists edital_conteudos_disciplina on diztudo.edital_conteudos (disciplina);
alter table diztudo.acervo_arquivos add constraint acervo_arquivos_status_valido
    check (status in ('pendente', 'extraido', 'falhou', 'ignorado')) not valid;
alter table diztudo.acervo_arquivos add constraint acervo_arquivos_pdf_status_valido
    check (pdf_status in ('pendente', 'guardado', 'falhou', 'ignorado', 'sem_espaco')) not valid;
alter table diztudo.acervo_arquivos add constraint acervo_arquivos_questoes_status_valido
    check (questoes_status is null or questoes_status in ('classificado', 'falhou', 'sem_questoes')) not valid;
alter table diztudo.acervo_arquivos validate constraint acervo_arquivos_status_valido;
alter table diztudo.acervo_arquivos validate constraint acervo_arquivos_pdf_status_valido;
alter table diztudo.acervo_arquivos validate constraint acervo_arquivos_questoes_status_valido;
