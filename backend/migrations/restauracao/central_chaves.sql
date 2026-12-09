-- Gerado em 09/12/2026 a partir das migrações 001 a 050 (pg_dump do esquema reconstruído). Usado só pela restauração da central.
ALTER TABLE ONLY diztudo.acervo_arquivos
    ADD CONSTRAINT acervo_arquivos_banca_evento_fkey FOREIGN KEY (banca, evento) REFERENCES diztudo.acervo_eventos(banca, codigo) ON DELETE CASCADE;

ALTER TABLE ONLY diztudo.acervo_arquivos
    ADD CONSTRAINT acervo_arquivos_documento_id_fkey FOREIGN KEY (documento_id) REFERENCES diztudo.documentos(id);

ALTER TABLE ONLY diztudo.acervo_arquivos
    ADD CONSTRAINT acervo_arquivos_pacote_id_fkey FOREIGN KEY (pacote_id) REFERENCES diztudo.acervo_arquivos(id) ON DELETE CASCADE;

ALTER TABLE ONLY diztudo.acervo_backups
    ADD CONSTRAINT acervo_backups_arquivo_id_fkey FOREIGN KEY (arquivo_id) REFERENCES diztudo.acervo_arquivos(id) ON DELETE CASCADE;

ALTER TABLE ONLY diztudo.acervo_eventos
    ADD CONSTRAINT acervo_eventos_concurso_id_fkey FOREIGN KEY (concurso_id) REFERENCES diztudo.concursos(id);

ALTER TABLE ONLY diztudo.acervo_eventos
    ADD CONSTRAINT acervo_eventos_orgao_id_fkey FOREIGN KEY (orgao_id) REFERENCES diztudo.orgaos(id);

ALTER TABLE ONLY diztudo.acervo_expurgo
    ADD CONSTRAINT acervo_expurgo_arquivo_id_fkey FOREIGN KEY (arquivo_id) REFERENCES diztudo.acervo_arquivos(id) ON DELETE CASCADE;

ALTER TABLE ONLY diztudo.acervo_questoes
    ADD CONSTRAINT acervo_questoes_arquivo_id_fkey FOREIGN KEY (arquivo_id) REFERENCES diztudo.acervo_arquivos(id) ON DELETE CASCADE;

ALTER TABLE ONLY diztudo.assunto_alias
    ADD CONSTRAINT assunto_alias_alias_disciplina_fkey FOREIGN KEY (alias_disciplina) REFERENCES diztudo.disciplinas(codigo);

ALTER TABLE ONLY diztudo.assunto_alias
    ADD CONSTRAINT assunto_alias_canonico_disciplina_canonico_codigo_fkey FOREIGN KEY (canonico_disciplina, canonico_codigo) REFERENCES diztudo.assuntos(disciplina, codigo);

ALTER TABLE ONLY diztudo.assunto_disciplina
    ADD CONSTRAINT assunto_disciplina_assunto_disciplina_assunto_codigo_fkey FOREIGN KEY (assunto_disciplina, assunto_codigo) REFERENCES diztudo.assuntos(disciplina, codigo);

ALTER TABLE ONLY diztudo.assunto_disciplina
    ADD CONSTRAINT assunto_disciplina_disciplina_fkey FOREIGN KEY (disciplina) REFERENCES diztudo.disciplinas(codigo);

ALTER TABLE ONLY diztudo.assuntos
    ADD CONSTRAINT assuntos_disciplina_fkey FOREIGN KEY (disciplina) REFERENCES diztudo.disciplinas(codigo);

ALTER TABLE ONLY diztudo.cargos
    ADD CONSTRAINT cargos_evento_id_fkey FOREIGN KEY (evento_id) REFERENCES diztudo.acervo_eventos(id) ON DELETE CASCADE;

ALTER TABLE ONLY diztudo.classificacoes_prontas
    ADD CONSTRAINT classificacoes_prontas_disciplina_assunto_fkey FOREIGN KEY (disciplina, assunto) REFERENCES diztudo.assuntos(disciplina, codigo);

ALTER TABLE ONLY diztudo.classificacoes_prontas
    ADD CONSTRAINT classificacoes_prontas_disciplina_fkey FOREIGN KEY (disciplina) REFERENCES diztudo.disciplinas(codigo);

ALTER TABLE ONLY diztudo.concursos
    ADD CONSTRAINT concursos_orgao_id_fkey FOREIGN KEY (orgao_id) REFERENCES diztudo.orgaos(id);

ALTER TABLE ONLY diztudo.edital_blocos
    ADD CONSTRAINT edital_blocos_cargo_id_fkey FOREIGN KEY (cargo_id) REFERENCES diztudo.edital_cargos(id) ON DELETE CASCADE;

ALTER TABLE ONLY diztudo.edital_cargos
    ADD CONSTRAINT edital_cargos_arquivo_id_fkey FOREIGN KEY (arquivo_id) REFERENCES diztudo.acervo_arquivos(id) ON DELETE CASCADE;

ALTER TABLE ONLY diztudo.edital_cargos
    ADD CONSTRAINT edital_cargos_cargo_id_fkey FOREIGN KEY (cargo_id) REFERENCES diztudo.cargos(id) ON DELETE SET NULL;

ALTER TABLE ONLY diztudo.edital_cargos
    ADD CONSTRAINT edital_cargos_concurso_id_fkey FOREIGN KEY (concurso_id) REFERENCES diztudo.concursos(id);

ALTER TABLE ONLY diztudo.edital_cargos
    ADD CONSTRAINT edital_cargos_evento_id_fkey FOREIGN KEY (evento_id) REFERENCES diztudo.acervo_eventos(id);

ALTER TABLE ONLY diztudo.edital_conteudos
    ADD CONSTRAINT edital_conteudos_bloco_id_fkey FOREIGN KEY (bloco_id) REFERENCES diztudo.edital_blocos(id) ON DELETE CASCADE;

ALTER TABLE ONLY diztudo.edital_conteudos
    ADD CONSTRAINT edital_conteudos_disciplina_fkey FOREIGN KEY (disciplina) REFERENCES diztudo.disciplinas(codigo);

ALTER TABLE ONLY diztudo.edital_datas
    ADD CONSTRAINT edital_datas_arquivo_id_fkey FOREIGN KEY (arquivo_id) REFERENCES diztudo.acervo_arquivos(id) ON DELETE CASCADE;

ALTER TABLE ONLY diztudo.edital_estruturas_partes
    ADD CONSTRAINT edital_estruturas_partes_arquivo_id_fkey FOREIGN KEY (arquivo_id) REFERENCES diztudo.acervo_arquivos(id) ON DELETE CASCADE;

ALTER TABLE ONLY diztudo.edital_estruturas_prontas
    ADD CONSTRAINT edital_estruturas_prontas_arquivo_id_fkey FOREIGN KEY (arquivo_id) REFERENCES diztudo.acervo_arquivos(id) ON DELETE CASCADE;

ALTER TABLE ONLY diztudo.edital_extracoes
    ADD CONSTRAINT edital_extracoes_arquivo_id_fkey FOREIGN KEY (arquivo_id) REFERENCES diztudo.acervo_arquivos(id) ON DELETE CASCADE;

ALTER TABLE ONLY diztudo.edital_topico_assuntos
    ADD CONSTRAINT edital_topico_assuntos_disciplina_assunto_fkey FOREIGN KEY (disciplina, assunto) REFERENCES diztudo.assuntos(disciplina, codigo);

ALTER TABLE ONLY diztudo.edital_topico_assuntos
    ADD CONSTRAINT edital_topico_assuntos_disciplina_fkey FOREIGN KEY (disciplina) REFERENCES diztudo.disciplinas(codigo);

ALTER TABLE ONLY diztudo.edital_topico_assuntos
    ADD CONSTRAINT edital_topico_assuntos_topico_id_fkey FOREIGN KEY (topico_id) REFERENCES diztudo.edital_topicos(id) ON DELETE CASCADE;

ALTER TABLE ONLY diztudo.edital_topicos
    ADD CONSTRAINT edital_topicos_conteudo_id_fkey FOREIGN KEY (conteudo_id) REFERENCES diztudo.edital_conteudos(id) ON DELETE CASCADE;

ALTER TABLE ONLY diztudo.edital_topicos
    ADD CONSTRAINT edital_topicos_disciplina_assunto_fkey FOREIGN KEY (disciplina, assunto) REFERENCES diztudo.assuntos(disciplina, codigo);

ALTER TABLE ONLY diztudo.estado_usuario
    ADD CONSTRAINT estado_usuario_usuario_id_fkey FOREIGN KEY (usuario_id) REFERENCES diztudo.usuarios(id) ON DELETE CASCADE;

ALTER TABLE ONLY diztudo.familia_concursos
    ADD CONSTRAINT familia_concursos_familia_fkey FOREIGN KEY (familia) REFERENCES diztudo.familias(id) ON DELETE CASCADE;

ALTER TABLE ONLY diztudo.fila_pdf
    ADD CONSTRAINT fila_pdf_arquivo_id_fkey FOREIGN KEY (arquivo_id) REFERENCES diztudo.acervo_arquivos(id) ON DELETE CASCADE;

ALTER TABLE ONLY diztudo.fila_questoes
    ADD CONSTRAINT fila_questoes_arquivo_id_fkey FOREIGN KEY (arquivo_id) REFERENCES diztudo.acervo_arquivos(id) ON DELETE CASCADE;

ALTER TABLE ONLY diztudo.fila_texto
    ADD CONSTRAINT fila_texto_arquivo_id_fkey FOREIGN KEY (arquivo_id) REFERENCES diztudo.acervo_arquivos(id) ON DELETE CASCADE;

ALTER TABLE ONLY diztudo.ia_uso
    ADD CONSTRAINT ia_uso_usuario_id_fkey FOREIGN KEY (usuario_id) REFERENCES diztudo.usuarios(id) ON DELETE CASCADE;

ALTER TABLE ONLY diztudo.orgao_apelidos
    ADD CONSTRAINT orgao_apelidos_orgao_id_fkey FOREIGN KEY (orgao_id) REFERENCES diztudo.orgaos(id) ON DELETE CASCADE;

ALTER TABLE ONLY diztudo.questoes_expurgo
    ADD CONSTRAINT questoes_expurgo_arquivo_id_fkey FOREIGN KEY (arquivo_id) REFERENCES diztudo.acervo_arquivos(id) ON DELETE CASCADE;

ALTER TABLE ONLY diztudo.recarga_questoes
    ADD CONSTRAINT recarga_questoes_arquivo_id_fkey FOREIGN KEY (arquivo_id) REFERENCES diztudo.acervo_arquivos(id) ON DELETE CASCADE;

ALTER TABLE ONLY diztudo.sessoes
    ADD CONSTRAINT sessoes_usuario_id_fkey FOREIGN KEY (usuario_id) REFERENCES diztudo.usuarios(id) ON DELETE CASCADE;

ALTER TABLE ONLY diztudo.tax_pares_publicados
    ADD CONSTRAINT tax_pares_publicados_par_id_fkey FOREIGN KEY (par_id) REFERENCES diztudo.tax_prep_pares(id);

ALTER TABLE ONLY diztudo.tax_prep_historico
    ADD CONSTRAINT tax_prep_historico_par_id_fkey FOREIGN KEY (par_id) REFERENCES diztudo.tax_prep_pares(id) ON DELETE CASCADE;
