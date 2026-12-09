import sys,re,os,json
pasta=sys.argv[1]
BANCAS={'iades':r'\bIADES\b|Instituto Americano de Desenvolvimento','fgv':r'\bFGV\b|Funda[çc][ãa]o Get[úu]lio Vargas','consulplan':r'CONSULPLAN','ibfc':r'\bIBFC\b','aocp':r'\bAOCP\b','fundatec':r'FUNDATEC','idecan':r'IDECAN','ibgp':r'\bIBGP\b','funrio':r'FUNRIO','ufg':r'\bUFG\b|Centro de Sele[çc][ãa]o','vunesp':r'VUNESP','cebraspe':r'CEBRASPE|CESPE','quadrix':r'QUADRIX','fcc':r'Funda[çc][ãa]o Carlos Chagas','cesgranrio':r'CESGRANRIO','fafipa':r'FAFIPA','objetiva':r'Objetiva Concursos','fepese':r'FEPESE','consulpam':r'CONSULPAM','idib':r'\bIDIB\b','instituto aocp':r'Instituto AOCP','nosso rumo':r'Nosso Rumo','uece':r'\bUECE\b|CEV','ibade':r'\bIBADE\b','access':r'\bACCESS\b','mspublica':r'MS CONCURSOS','legalle':r'LEGALLE','unifil':r'UNIFIL','ibam':r'\bIBAM\b','makiyama':r'MAKIYAMA','avança':r'Avan[çc]a SP','gualimp':r'GUALIMP','cetap':r'CETAP','fadesp':r'FADESP','ufpr':r'NC/?UFPR|N[úu]cleo de Concursos','if':r'Instituto Federal'}
MARC={'conteudo_prog':r'CONTE[ÚU]DOS? PROGRAM[ÁA]TICOS?','objetos_aval':r'OBJETOS? DE AVALIA[ÇC][ÃA]O','conh_basicos':r'CONHECIMENTOS B[ÁA]SICOS','conh_espec':r'CONHECIMENTOS ESPEC[ÍI]FICOS','conh_gerais':r'CONHECIMENTOS GERAIS','anexo':r'^\s*ANEXO\s+[IVX\d]+','programa':r'^\s*PROGRAMAS?\b','retific':r'RETIFICA[ÇC][ÃA]O|RETIFICA','comunicado':r'^\s*COMUNICADO','residencia':r'RESID[ÊE]NCIA','vestibular':r'VESTIBULAR','edital_norm':r'EDITAL NORMATIVO|EDITAL N[ºo°.]'}
for f in sorted(os.listdir(pasta)):
    if not f.endswith('.txt'): continue
    t=open(os.path.join(pasta,f),encoding='utf-8',errors='replace').read()
    cab=t[:6000]
    b=[k for k,r in BANCAS.items() if re.search(r,cab,re.I if k not in('if','access','ufg','fgv','ibfc','aocp','ibgp','idib','ibam','ibade','uece') else 0)]
    tudo=[k for k,r in BANCAS.items() if re.search(r,t)]
    m={k:len(re.findall(r,t,re.M)) for k,r in MARC.items()}
    lin=t.count('\n')
    tit=' '.join(cab.split())[:110]
    print(f[:-4],len(t),lin,'|',','.join(b) or '-','|',','.join(tudo) or '-','|',' '.join(f'{k}={v}' for k,v in m.items() if v),'|',tit,sep='\t')
