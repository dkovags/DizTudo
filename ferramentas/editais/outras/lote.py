"""uso: BANCA=<banca> FINAL=<pasta final em map/> python3 lote.py <sufixo> [max] – junta as estruturas aprovadas nas duas
conferências (esq/<BANCA>/finais_ok.txt) em lotes gzip {arquivo_id: estrutura}, em /home/claude/editais/lotes/."""
import sys, os, json, gzip, hashlib
BANCA = os.environ['BANCA']; FINAL = '/home/claude/editais/map/' + os.environ['FINAL'] + '/'
ids = open(f'/home/claude/editais/novas/esq/{BANCA}/finais_ok.txt').read().split()
suf = sys.argv[1]; mx = int(sys.argv[2]) if len(sys.argv) > 2 else 100
for k in range(0, len(ids), mx):
    parte = ids[k:k + mx]; nome = f'{BANCA}_{suf}_{k // mx + 1:02d}.json.gz'
    dados = json.dumps({i: json.load(open(FINAL + f'{i}.json')) for i in parte}, ensure_ascii=False, separators=(',', ':')).encode()
    with open('/home/claude/editais/lotes/' + nome, 'wb') as f:
        with gzip.GzipFile(fileobj=f, mode='wb', mtime=0) as g: g.write(dados)
    print(nome, len(parte), 'editais', os.path.getsize('/home/claude/editais/lotes/' + nome), 'bytes', hashlib.sha256(open('/home/claude/editais/lotes/' + nome, 'rb').read()).hexdigest())
