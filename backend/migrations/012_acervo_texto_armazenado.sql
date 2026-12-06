-- Texto extraído no armazenamento (S3 da banca), ao lado do PDF: chave do PDF + ".txt.gz", mesmo depósito.
-- texto_armazenado = true: a leitura vai ao armazenamento. Enquanto texto/texto_gz ainda tiverem a cópia antiga,
-- ela serve de reserva; a limpeza dessas cópias é um passo separado, feito depois da conferência.
begin;
alter table diztudo.acervo_arquivos add column if not exists texto_armazenado boolean not null default false;
commit;
