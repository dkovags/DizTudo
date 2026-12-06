-- Resposta certa só com os valores aceitos: A a E (C e E também para Certo/Errado da Cebraspe) e X (questão anulada).
-- O código já normaliza (RegrasQuestoes::resposta); a restrição impede que um valor estranho entre por outro caminho.
-- questoes_texto passa a guardar o texto de todas as disciplinas, não só as do piloto.
alter table diztudo.questoes_texto
    add constraint questoes_texto_gabarito check (gabarito is null or gabarito in ('A', 'B', 'C', 'D', 'E', 'X'));
comment on column diztudo.questoes_texto.gabarito is 'Resposta certa: A a E (C/E = Certo/Errado na Cebraspe), X = anulada; null = gabarito ainda não encontrado';
