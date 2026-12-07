import importlib.util
import io
import unittest
from pathlib import Path
from openpyxl import Workbook
spec=importlib.util.spec_from_file_location("radar_mgi",Path(__file__).resolve().parents[1]/"bin"/"radar_mgi.py")
m=importlib.util.module_from_spec(spec)
spec.loader.exec_module(m)

class TestMGI(unittest.TestCase):
    def workbook(self, header=True):
        w=Workbook()
        s=w.active
        s.title="Autorizacoes"
        s.append(["Relatorio"])
        if header:
            s.append(["Órgão/Entidade","Vínculo","Cargos","Escolaridade","Vagas","Ato oficial","Data","Tipo de autorização"])
        s.append(["Órgão exemplo","M","Analista de TI","NS",10,"Portaria 99/2026","01/02/2026","Concurso Público"])
        s.append([None,None,"Técnico","NI",2,None,None,None])
        for col in ("A","B","F","G","H"):
            s.merge_cells(f"{col}3:{col}4")
        s.append(["Órgão exemplo","M","Analista","NS",100,"Portaria 100/2026","02/02/2026","Provimento Adicional"])
        s.append(["Órgão exemplo","M","Analista","NS","não informado","Portaria 101/2026","03/02/2026","Concurso Público"])
        s.append(["Órgão exemplo","M","Total","NS",112,"Portaria 101/2026","03/02/2026","Concurso Público"])
        f=io.BytesIO()
        w.save(f)
        return f.getvalue()

    def test_regras(self):
        r=m.parse(self.workbook())
        self.assertEqual([x["cargo"] for x in r["linhas"]],["Analista de TI","Técnico","Analista"])
        self.assertEqual([x["vagas"] for x in r["linhas"]],[10,2,None])
        self.assertEqual(r["linhas"][1]["ato"],"Portaria 99/2026")
        self.assertEqual(r["linhas"][0]["data"],"2026-02-01")
        self.assertEqual(r["linhas"][0]["escolaridade"],"Nível superior")
        self.assertEqual(len(r["ignoradas"]),1)
    def test_layout_desconhecido(self):
        with self.assertRaises(ValueError):
            m.parse(self.workbook(False))

if __name__=="__main__":
    unittest.main()
