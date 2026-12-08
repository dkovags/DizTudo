-- Partes de pacotes ZIP (Quadrix): cada PDF de dentro do ZIP vira um arquivo próprio do acervo, sem PDF nem texto
-- próprios: o texto vem do pacote (marcador "=== nome.pdf ===", RegrasPacotes::desmembrar), pela ordem da parte.
-- pdf_status 'pacote' deixa as partes fora das filas de PDF e do backup.
begin;
alter table diztudo.acervo_arquivos add column if not exists pacote_id bigint references diztudo.acervo_arquivos(id) on delete cascade;
alter table diztudo.acervo_arquivos add column if not exists pacote_ordem smallint;
create unique index if not exists acervo_arquivos_pacote_parte on diztudo.acervo_arquivos (pacote_id, pacote_ordem) where pacote_id is not null;
commit;
