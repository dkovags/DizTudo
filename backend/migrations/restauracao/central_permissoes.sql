-- Gerado em 09/12/2026 a partir das migrações 001 a 050 (pg_dump do esquema reconstruído). Usado só pela restauração da central.
GRANT USAGE ON SCHEMA diztudo TO diztudo_api;

REVOKE ALL ON FUNCTION diztudo.atualizar_resumos() FROM PUBLIC;

GRANT ALL ON FUNCTION diztudo.atualizar_resumos() TO diztudo_api;

GRANT ALL ON FUNCTION diztudo.categoria_arquivo(tipo text) TO diztudo_api;

REVOKE ALL ON FUNCTION diztudo.registrar_expurgo() FROM PUBLIC;

GRANT ALL ON FUNCTION diztudo.registrar_expurgo() TO diztudo_api;

REVOKE ALL ON FUNCTION diztudo.sincronizar_filas() FROM PUBLIC;

GRANT ALL ON FUNCTION diztudo.tax_carregar(simular boolean) TO diztudo_api;

GRANT ALL ON FUNCTION diztudo.tax_prep_atualizar_ocorrencias() TO diztudo_api;

GRANT SELECT,INSERT,UPDATE ON TABLE diztudo.acervo_armazenamentos TO diztudo_api;

GRANT SELECT,INSERT,DELETE,UPDATE ON TABLE diztudo.acervo_arquivos TO diztudo_api;

GRANT SELECT,USAGE ON SEQUENCE diztudo.acervo_arquivos_id_seq TO diztudo_api;

GRANT SELECT,INSERT,DELETE,UPDATE ON TABLE diztudo.acervo_backups TO diztudo_api;

GRANT SELECT,INSERT,DELETE,UPDATE ON TABLE diztudo.acervo_bases TO diztudo_api;

GRANT SELECT,USAGE ON SEQUENCE diztudo.acervo_bases_id_seq TO diztudo_api;

GRANT SELECT,INSERT,DELETE,UPDATE ON TABLE diztudo.acervo_eventos TO diztudo_api;

GRANT SELECT,INSERT,DELETE,UPDATE ON TABLE diztudo.acervo_expurgo TO diztudo_api;

GRANT SELECT,USAGE ON SEQUENCE diztudo.acervo_familia_seq TO diztudo_api;

GRANT SELECT,INSERT,DELETE,UPDATE ON TABLE diztudo.acervo_incidencia TO diztudo_api;

GRANT SELECT,INSERT,DELETE,UPDATE ON TABLE diztudo.acervo_incidencia_cargo TO diztudo_api;

GRANT SELECT,INSERT,DELETE,UPDATE ON TABLE diztudo.acervo_oficial_vistos TO diztudo_api;

GRANT SELECT,INSERT,DELETE,UPDATE ON TABLE diztudo.acervo_questoes TO diztudo_api;

GRANT SELECT,INSERT,DELETE,UPDATE ON TABLE diztudo.acervo_uso_ia TO diztudo_api;

GRANT SELECT ON TABLE diztudo.assunto_alias TO diztudo_api;

GRANT SELECT ON TABLE diztudo.assunto_disciplina TO diztudo_api;

GRANT SELECT ON TABLE diztudo.assuntos TO diztudo_api;

GRANT SELECT ON TABLE diztudo.autorizados TO diztudo_api;

GRANT SELECT,INSERT,DELETE ON TABLE diztudo.backup_execucoes TO diztudo_api;

GRANT SELECT,USAGE ON SEQUENCE diztudo.backup_execucoes_id_seq TO diztudo_api;

GRANT SELECT,INSERT,DELETE,UPDATE ON TABLE diztudo.cargos TO diztudo_api;

GRANT SELECT,INSERT ON TABLE diztudo.classificacoes_prontas TO diztudo_api;

GRANT SELECT,INSERT,DELETE,UPDATE ON TABLE diztudo.concursos TO diztudo_api;

GRANT SELECT ON TABLE diztudo.disciplinas TO diztudo_api;

GRANT SELECT,INSERT,DELETE,UPDATE ON TABLE diztudo.documentos TO diztudo_api;

GRANT SELECT,USAGE ON SEQUENCE diztudo.documentos_id_seq TO diztudo_api;

GRANT SELECT,INSERT,DELETE,UPDATE ON TABLE diztudo.edital_blocos TO diztudo_api;

GRANT SELECT,USAGE ON SEQUENCE diztudo.edital_blocos_id_seq TO diztudo_api;

GRANT SELECT,INSERT,DELETE,UPDATE ON TABLE diztudo.edital_cargos TO diztudo_api;

GRANT SELECT,USAGE ON SEQUENCE diztudo.edital_cargos_id_seq TO diztudo_api;

GRANT SELECT,INSERT,DELETE,UPDATE ON TABLE diztudo.edital_conteudos TO diztudo_api;

GRANT SELECT,USAGE ON SEQUENCE diztudo.edital_conteudos_id_seq TO diztudo_api;

GRANT SELECT,INSERT,DELETE,UPDATE ON TABLE diztudo.edital_datas TO diztudo_api;

GRANT SELECT,INSERT,UPDATE ON TABLE diztudo.edital_estruturas_lotes TO diztudo_api;

GRANT SELECT,INSERT,DELETE,UPDATE ON TABLE diztudo.edital_estruturas_partes TO diztudo_api;

GRANT SELECT,INSERT,UPDATE ON TABLE diztudo.edital_estruturas_prontas TO diztudo_api;

GRANT SELECT,INSERT,DELETE,UPDATE ON TABLE diztudo.edital_extracoes TO diztudo_api;

GRANT SELECT,INSERT ON TABLE diztudo.edital_topico_assuntos TO diztudo_api;

GRANT SELECT,INSERT,DELETE,UPDATE ON TABLE diztudo.edital_topicos TO diztudo_api;

GRANT SELECT,USAGE ON SEQUENCE diztudo.edital_topicos_id_seq TO diztudo_api;

GRANT SELECT,INSERT,DELETE,UPDATE ON TABLE diztudo.estado_usuario TO diztudo_api;

GRANT SELECT,INSERT,DELETE,UPDATE ON TABLE diztudo.familia_concursos TO diztudo_api;

GRANT SELECT,INSERT,DELETE,UPDATE ON TABLE diztudo.familias TO diztudo_api;

GRANT SELECT,INSERT,DELETE,UPDATE ON TABLE diztudo.fila_pdf TO diztudo_api;

GRANT SELECT,INSERT,DELETE,UPDATE ON TABLE diztudo.fila_questoes TO diztudo_api;

GRANT SELECT,INSERT,DELETE,UPDATE ON TABLE diztudo.fila_texto TO diztudo_api;

GRANT SELECT,INSERT,DELETE,UPDATE ON TABLE diztudo.ia_uso TO diztudo_api;

GRANT SELECT ON TABLE diztudo.mv_edital_assuntos TO diztudo_api;

GRANT SELECT ON TABLE diztudo.mv_edital_assuntos_028 TO diztudo_api;

GRANT SELECT ON TABLE diztudo.mv_edital_disciplinas TO diztudo_api;

GRANT SELECT ON TABLE diztudo.mv_edital_disciplinas_028 TO diztudo_api;

GRANT SELECT ON TABLE diztudo.mv_incidencia_ano TO diztudo_api;

GRANT SELECT ON TABLE diztudo.mv_incidencia_cargo TO diztudo_api;

GRANT SELECT ON TABLE diztudo.mv_incidencia_orgao TO diztudo_api;

GRANT SELECT,INSERT,DELETE,UPDATE ON TABLE diztudo.oauth_estados TO diztudo_api;

GRANT SELECT,INSERT,DELETE,UPDATE ON TABLE diztudo.operarios TO diztudo_api;

GRANT SELECT,INSERT,DELETE,UPDATE ON TABLE diztudo.orgao_apelidos TO diztudo_api;

GRANT SELECT,INSERT,DELETE,UPDATE ON TABLE diztudo.orgaos TO diztudo_api;

GRANT SELECT,UPDATE ON TABLE diztudo.questoes_bases TO diztudo_api;

GRANT SELECT,INSERT,DELETE,UPDATE ON TABLE diztudo.questoes_expurgo TO diztudo_api;

GRANT SELECT,USAGE ON SEQUENCE diztudo.questoes_expurgo_id_seq TO diztudo_api;

GRANT SELECT,INSERT,DELETE,UPDATE ON TABLE diztudo.recarga_questoes TO diztudo_api;

GRANT SELECT,INSERT,DELETE,UPDATE ON TABLE diztudo.servidor_logs TO diztudo_api;

GRANT SELECT,INSERT,DELETE,UPDATE ON TABLE diztudo.sessoes TO diztudo_api;

GRANT SELECT,INSERT,UPDATE ON TABLE diztudo.tax_prep_catalogo TO diztudo_api;

GRANT SELECT,INSERT,UPDATE ON TABLE diztudo.tax_prep_pares TO diztudo_api;

GRANT SELECT ON TABLE diztudo.tax_chaves_carga TO diztudo_api;

GRANT SELECT ON TABLE diztudo.tax_pares_publicados TO diztudo_api;

GRANT SELECT ON TABLE diztudo.tax_chaves_publicadas TO diztudo_api;

GRANT SELECT ON TABLE diztudo.tax_prep_canonicos TO diztudo_api;

GRANT SELECT,INSERT,UPDATE ON TABLE diztudo.tax_prep_cargas TO diztudo_api;

GRANT SELECT,INSERT,UPDATE ON TABLE diztudo.tax_prep_disciplinas TO diztudo_api;

GRANT SELECT ON TABLE diztudo.tax_prep_chaves_orfas TO diztudo_api;

GRANT SELECT ON TABLE diztudo.tax_prep_cobertura TO diztudo_api;

GRANT SELECT,INSERT,UPDATE ON TABLE diztudo.tax_prep_historico TO diztudo_api;

GRANT SELECT,USAGE ON SEQUENCE diztudo.tax_prep_historico_id_seq TO diztudo_api;

GRANT SELECT,USAGE ON SEQUENCE diztudo.tax_prep_pares_id_seq TO diztudo_api;

GRANT SELECT,INSERT,DELETE,UPDATE ON TABLE diztudo.usuarios TO diztudo_api;
