# Aprovados pelo Diego em 09/12/2026 (tarde): Matemática, ciências atuariais, direito econômico; ERP/CRM em Informática;
# CAD em Engenharia (geral), com vínculo em Engenharia Civil e Arquitetura; Literatura (de Artes) também em Português.
NOVOS=[
('mat','matn02','Trigonometria',['Razões trigonométricas e ciclo trigonométrico','Funções e equações trigonométricas']),
('mat','matn03','Polinômios e números complexos',['Polinômios e equações algébricas','Números complexos']),
('mat','matn04','Geometria analítica',['Ponto, reta e distâncias no plano','Circunferência e cônicas','Vetores no plano e no espaço']),
('mat','matn05','Cálculo diferencial e integral',['Limites e continuidade','Derivadas e aplicações','Integrais e aplicações']),
('est','est09','Ciências atuariais',['Tábuas biométricas e funções de sobrevivência','Anuidades e funções de comutação','Regimes financeiros e métodos de financiamento','Avaliação atuarial e provisões matemáticas','Equilíbrio financeiro e atuarial e riscos atuariais']),
('con','c17','Direito econômico e defesa da concorrência',['Intervenção do Estado no domínio econômico','Sistema Brasileiro de Defesa da Concorrência (CADE)','Infrações à ordem econômica e controle de concentrações']),
('inf','infn02','Sistemas de informação nas organizações',['Fundamentos de sistemas de informação','Sistemas integrados de gestão (ERP) e CRM']),
]
FOLHAS=[('eng','engn01s06','Desenho assistido por computador (CAD)','engn01')]
# (disciplina que cobra, canônico disciplina, canônico código do grupo ou folha, pai na disciplina que cobra)
ALIAS=[('adm','con','c17',None),('ecv','eng','engn01s06','ecv04'),('aqu','eng','engn01s06','aqun01'),('por','art','artn03',None)]
def linhas():
    for d,c,n,fs in NOVOS:
        yield (d,c,n,None,1,'Pai',False)
        for i,f in enumerate(fs,1): yield (d,f'{c}s{i:02d}',f,c,2,'Folha',True)
    for d,c,n,p in FOLHAS: yield (d,c,n,p,2,'Folha',True)
if __name__=='__main__':
    q=lambda s:"'"+s.replace("'","''")+"'"
    v=",".join(f"({q(d)},{q(c)},{q(n)},{q(p) if p else 'null'},{nv},{q(pa)},{'true' if e else 'false'})" for d,c,n,p,nv,pa,e in linhas())
    print("insert into diztudo.tax_prep_catalogo (disciplina,codigo,nome,pai,nivel,papel,elegivel,origem,observacao,situacao) select v.*, 'Lacunas dos editais (Claude, 09/12/2026)', 'Aprovado pelo Diego em 09/12/2026', 'homologado' from (values "+v+") v(disciplina,codigo,nome,pai,nivel,papel,elegivel) on conflict do nothing returning codigo")
