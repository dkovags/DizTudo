-- Partes de pacote ZIP (migração 043) usam pdf_status 'pacote', que a restrição não aceitava: a criação das partes
-- falhava e o pacote voltava para a fila. Aplicada no central em 08/12/2026.
begin;
alter table diztudo.acervo_arquivos drop constraint if exists acervo_arquivos_pdf_status_valido;
alter table diztudo.acervo_arquivos add constraint acervo_arquivos_pdf_status_valido
    check (pdf_status in ('pendente', 'guardado', 'falhou', 'ignorado', 'sem_espaco', 'pacote'));
commit;
