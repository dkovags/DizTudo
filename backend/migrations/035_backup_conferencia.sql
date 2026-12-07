-- Conferência das cópias no Google Drive (pedido do Diego em 07/12/2026): a cada janela do backup (9h e 21h) o Drive é
-- listado e comparado com o registro; o que falta ou mudou volta para a fila e é copiado de novo. As cópias ficam
-- travadas contra edição no Drive (restrição de conteúdo, só o dono destrava); exclusão o Drive não impede, mas a
-- conferência seguinte repõe o arquivo.
alter table diztudo.acervo_backups
    add column if not exists md5 text,                                   -- MD5 do conteúdo enviado (o Drive devolve o mesmo)
    add column if not exists bloqueado boolean not null default false,   -- travado contra edição no Drive
    add column if not exists conferido_em timestamptz;                   -- última conferência que achou a cópia íntegra

comment on column diztudo.acervo_backups.md5 is 'MD5 do conteúdo copiado; nas cópias antigas é preenchido aos poucos a partir do armazenamento';
comment on column diztudo.acervo_backups.bloqueado is 'cópia travada contra edição no destino (Drive: contentRestrictions.readOnly com ownerRestricted)';
comment on column diztudo.acervo_backups.conferido_em is 'última conferência que encontrou a cópia no destino com o tamanho e o MD5 certos';
