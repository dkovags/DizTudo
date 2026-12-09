# Assuntos novos aprovados pelo Diego em 09/12/2026 (lacunas vistas nos editais). (disciplina, código do pai, nome, folhas)
NOVOS=[
('inf','infn01','Conceitos de informática e cultura digital',['Conceitos básicos de informática e de tecnologia da informação','Representação da informação e sistemas de numeração','Letramento e competências digitais']),
('pcv','pcv13','Sujeitos do processo e funções essenciais à justiça',['Poderes, deveres e responsabilidade do juiz','Impedimento e suspeição','Auxiliares da justiça','Ministério Público no processo civil','Advocacia Pública e Defensoria Pública no processo civil']),
('pcv','pcv14','Formação, suspensão e extinção do processo',['Pressupostos processuais','Formação do processo, distribuição e registro','Valor da causa','Suspensão do processo','Extinção do processo']),
('pcv','pcv15','Fazenda Pública em juízo',['Prerrogativas processuais da Fazenda Pública','Prescrição das ações contra a Fazenda Pública','Remessa necessária','Suspensão de liminar e de segurança']),
('ecv','ecvn04','Execução de edificações',['Canteiro e locação de obras','Alvenarias e revestimentos','Coberturas e impermeabilização','Esquadrias, pisos e forros','Etapas de projeto (estudo preliminar, anteprojeto, básico e executivo)']),
('ecv','ecvn05','Infraestrutura viária e topografia',['Topografia','Terraplenagem','Pavimentação','Drenagem e obras de arte','Projeto geométrico de vias']),
('ecv','ecvn06','Hidráulica e obras hídricas',['Hidráulica aplicada','Barragens e aproveitamentos hidrelétricos','Obras portuárias e hidroviárias']),
('ecv','ecvn07','Manutenção predial e de ativos',['Planejamento e controle da manutenção','Manutenção preventiva e corretiva','Gestão de ativos e de instalações']),
('ecv','ecvn08','Engenharia legal e de avaliações',['Avaliação de imóveis (NBR 14653)','Perícias e laudos de engenharia','Responsabilidade civil e criminal em obras']),
('cpu','cpun01','Custos no setor público',['Sistema de informação de custos do setor público','Terminologia e classificação de custos no setor público','Características e aspectos legais da informação de custos']),
('cpu','cpun02','Análise das demonstrações contábeis do setor público',['Análise horizontal e vertical','Indicadores de liquidez, endividamento e estrutura','Análise de balanços públicos e quocientes']),
('bdd','bddn07','Fundamentos de bancos de dados e SGBD',['Conceitos e arquitetura de SGBD','Independência de dados e esquemas','Metadados e dicionário de dados','Organização de arquivos e métodos de acesso','Bancos de dados distribuídos','Produtos de SGBD (Oracle, SQL Server, MySQL, PostgreSQL)']),
('med','medn20','Dermatologia',['Dermatoses infecciosas e parasitárias','Dermatoses alérgicas e inflamatórias','Tumores cutâneos','Afecções dos anexos cutâneos','Terapêutica dermatológica']),
('med','medn21','Alergia e imunologia',['Sistema imune e imunodeficiências','Urticária, angioedema e anafilaxia','Rinite e alergias respiratórias','Imunologia dos transplantes','Imunoterapia']),
('med','medn22','Otorrinolaringologia',['Ouvido e audição','Nariz e seios paranasais','Faringe e laringe','Otoneurologia e sistema vestibular','Tumores de cabeça e pescoço']),
('med','medn23','Oftalmologia',['Anatomia e fisiologia ocular','Refração e vícios de refração','Glaucoma e catarata','Retina e vítreo','Doenças externas, plástica ocular e estrabismo']),
('med','medn24','Urologia',['Anatomia e propedêutica do trato geniturinário','Litíase e infecções urinárias','Próstata e tumores urológicos','Disfunções miccionais e incontinência urinária','Andrologia e infertilidade masculina','Cirurgia urológica']),
('med','medn25','Anestesiologia',['Farmacologia dos anestésicos','Anestesia geral e monitorização','Bloqueios regionais','Anestesia em especialidades','Complicações anestésicas']),
('med','medn26','Genética médica',['Doenças hereditárias e padrões de herança','Erros inatos do metabolismo','Aconselhamento genético','Terapia gênica e tratamento de doenças genéticas']),
('med','medn27','Medicina física e reabilitação',['Avaliação funcional e diagnóstico de funcionalidade','Processo de reabilitação e equipe multidisciplinar','Exames complementares em fisiatria']),
('med','medn28','Ciências básicas da medicina',['Anatomia e fisiologia humanas','Patologia geral','Histologia e embriologia','Microbiologia e parasitologia médicas']),
('amb','amb07','Tutela processual do meio ambiente',['Ação civil pública ambiental','Ação popular e mandado de segurança coletivo em matéria ambiental','Tutela de urgência e inibitória ambiental','Atuação do Ministério Público e termo de ajustamento de conduta']),
('amb','amb08','Patrimônio cultural e bens ambientais',['Tutela do patrimônio cultural e tombamento','Sítios arqueológicos e cavidades naturais','Terrenos de marinha, águas e bens da União']),
('amb','amb09','Educação e política ambiental',['Política Nacional de Educação Ambiental','Sustentabilidade na administração pública','Mudanças climáticas e pagamento por serviços ambientais']),
]
def linhas():
    for d,c,n,fs in NOVOS:
        yield (d,c,n,None,1,'Pai',False)
        for i,f in enumerate(fs,1): yield (d,f'{c}s{i:02d}',f,c,2,'Folha',True)
if __name__=='__main__':
    q=lambda s:"'"+s.replace("'","''")+"'"
    L=list(linhas())
    print(len(NOVOS),len(L))
    v=",".join(f"({q(d)},{q(c)},{q(n)},{q(p) if p else 'null'},{nv},{q(pa)},{'true' if e else 'false'})" for d,c,n,p,nv,pa,e in L)
    open('insert.sql','w').write("insert into diztudo.tax_prep_catalogo (disciplina,codigo,nome,pai,nivel,papel,elegivel,origem,observacao,situacao) select v.*, 'Lacunas dos editais (Claude, 09/12/2026)', 'Aprovado pelo Diego em 09/12/2026', 'homologado' from (values "+v+") v(disciplina,codigo,nome,pai,nivel,papel,elegivel) on conflict do nothing returning codigo")
