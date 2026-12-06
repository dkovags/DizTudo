-- Operários de processamento fora da hospedagem (GitHub Actions): cada um avisa aqui que está vivo. Enquanto houver aviso
-- recente (20 minutos) de um operário externo para a banca, a tarefa da banca no cPanel não processa a fila dela (só o
-- catálogo e a classificação), para as duas não pegarem os mesmos PDFs. Sem aviso, o cPanel volta a processar sozinho.
create table if not exists diztudo.operarios (
    id        text primary key,               -- ex.: 'github:cebraspe'
    banca     text not null,
    onde      text not null,                  -- 'github'
    visto_em  timestamptz not null default now(),
    ultimo    jsonb                           -- resultado da última rodada (pdfs, textos, falhas, tempos)
);
create index if not exists operarios_banca on diztudo.operarios (banca, visto_em);
grant select, insert, update, delete on diztudo.operarios to diztudo_api;
