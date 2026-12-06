-- Banca que de fato organizou o concurso, quando difere da banca de origem do catálogo.
-- O agregador (Estude Grátis) às vezes põe concursos de outra banca sob uma etiqueta; a linha continua na banca de
-- origem (é onde o PDF está guardado e onde a próxima leitura do catálogo a encontra), e esta coluna registra a correção.
-- Nula = a banca de origem está certa. Quem usar o acervo por banca deve considerar coalesce(organizadora, banca).
begin;
alter table diztudo.acervo_eventos add column if not exists organizadora text;
commit;
