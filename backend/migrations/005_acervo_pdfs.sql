-- DizTudo – cópia de todos os PDFs do acervo no armazenamento de objetos (Neon, projeto diztudo-arquivos, bucket "provas").
begin;
alter table diztudo.acervo_arquivos add column if not exists pdf_status text not null default 'pendente';  -- pendente, guardado, falhou, sem_espaco
alter table diztudo.acervo_arquivos add column if not exists objeto text;                                 -- chave no bucket: cebraspe/<concurso>/<arquivo>
alter table diztudo.acervo_arquivos add column if not exists pdf_tentativas integer not null default 0;
create index if not exists acervo_arquivos_pdf on diztudo.acervo_arquivos (pdf_status) where pdf_status = 'pendente';
commit;
