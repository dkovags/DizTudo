import unittest
import os
import tempfile
from unittest.mock import patch
import provisionar as p

class TestProvisionamento(unittest.TestCase):
    def setUp(self):
        # Os testes não dependem do prazo configurado no workflow (PROVISIONAR_PRAZO_MIN).
        for nome,valor in (("LONGA",False),("PRAZO_MIN",8)):
            alvo=patch.object(p,nome,valor); alvo.start(); self.addCleanup(alvo.stop)
        dorme=patch.object(p.time,"sleep",side_effect=AssertionError("espera real em teste")); dorme.start(); self.addCleanup(dorme.stop)
    def test_timeout_criacao(self):
        with patch.object(p.subprocess,"run") as run:
            run.return_value.returncode=0
            run.return_value.stdout='{"data": {}}'
            p.oci("compute","instance","launch")
            self.assertEqual(run.call_args.kwargs["timeout"],120)
            p.oci("compute","instance","list")
            self.assertEqual(run.call_args.kwargs["timeout"],50)
    def test_cotas(self):
        z=dict(cores=0,memory=0,micro=0,storage=0)
        a=dict(cores=2,memory=12,micro=2,storage=200)
        self.assertTrue(p.fits(z,a,p.ARM))
        self.assertTrue(p.fits(dict(cores=1,memory=6,micro=2,storage=150),a,p.ARM))
        self.assertFalse(p.fits(dict(cores=2,memory=12,micro=0,storage=50),a,p.ARM))
        self.assertFalse(p.fits(dict(cores=0,memory=0,micro=0,storage=151),a,p.AMD))
        self.assertFalse(p.fits(dict(cores=0,memory=0,micro=2,storage=100),a,p.AMD))
        self.assertFalse(p.fits(z,{**a,"storage":49},p.ARM))
    def test_existentes(self):
        name=p.TARGETS[0][0]
        vm={"display-name":name,"lifecycle-state":"PROVISIONING"}
        self.assertEqual(p.status([vm])[name],vm)
        with self.assertRaises(RuntimeError): p.status([vm,vm])
        self.assertIsNone(p.status([{**vm,"lifecycle-state":"TERMINATED"}])[name])
    def test_configuracao(self):
        p.verify_shape({"shape":p.ARM,"shape-config":{"ocpus":1,"memory-in-gbs":6}},p.ARM)
        with self.assertRaises(RuntimeError):
            p.verify_shape({"shape":p.ARM,"shape-config":{"ocpus":2,"memory-in-gbs":12}},p.ARM)
    def test_prioridade_e_erros(self):
        self.assertEqual([s for _,s in p.TARGETS],[p.ARM,p.ARM,p.AMD,p.AMD])
        self.assertEqual(p.error_category('{"code":"InternalError","message":"Out of host capacity"}').category,"capacidade")
        self.assertEqual(p.error_category('{"code":"LimitExceeded"}').category,"cota")
        self.assertEqual(p.error_category("timeout").category,"inconclusivo")
    def test_cota_inconclusiva(self):
        with patch.object(p,"oci",return_value={"available":2,"used":None}):
            with self.assertRaises(RuntimeError): p.limits("test",["AD1"])
    def test_fallback_amd_sem_capacidade_arm(self):
        usage=dict(cores=0,memory=0,micro=0,storage=0)
        avail=dict(p.CAPS)
        def cli(*args):
            if args[:2]==("iam","region-subscription"):
                return [{"region-name":"sa-saopaulo-1","is-home-region":True}]
            if args[:2]==("iam","availability-domain"): return [{"name":"AD1"}]
            raise AssertionError(args)
        with patch.dict(os.environ,{"TENANCY":"teste","REGIAO":"sa-saopaulo-1"}), patch.object(p,"oci",side_effect=cli), patch.object(p,"list_instances",return_value=[]), patch.object(p,"network",return_value={"id":"sub"}), patch.object(p,"limits",return_value=(usage,{"AD1":avail})), patch.object(p,"launch",side_effect=[p.OCIError("InternalError","capacidade"),p.OCIError("InternalError","capacidade"),{"id":"micro"}]) as launch:
            p.run()
            self.assertEqual([call.args[3] for call in launch.call_args_list],[p.TARGETS[i][0] for i in range(3)])
    def test_somente_quatro_running_concluem(self):
        vms=[{"display-name":n,"shape":s,"shape-config":{"ocpus":1,"memory-in-gbs":6},"lifecycle-state":"RUNNING"} for n,s in p.TARGETS]
        def cli(*args):
            if args[:2]==("iam","region-subscription"):
                return [{"region-name":"sa-saopaulo-1","is-home-region":True}]
            if args[:2]==("iam","availability-domain"): return [{"name":"AD1"}]
            raise AssertionError(args)
        with tempfile.TemporaryDirectory() as tmp:
            output=os.path.join(tmp,"output")
            with patch.dict(os.environ,{"TENANCY":"teste","REGIAO":"sa-saopaulo-1","GITHUB_OUTPUT":output}), patch.object(p,"oci",side_effect=cli), patch.object(p,"list_instances",return_value=vms), patch.object(p,"network") as network:
                p.run()
                network.assert_not_called()
                with open(output) as f: self.assertEqual(f.read(),"complete=true\n")
                vms[-1]["lifecycle-state"]="PROVISIONING"
                os.remove(output)
                p.run()
                self.assertFalse(os.path.exists(output))
                network.assert_not_called()
    def test_limite_429_nao_e_ambiguo(self):
        e=p.error_category('{"code":"TooManyRequests","message":"Too many requests for the user"}')
        self.assertEqual(e.category,"limite")
    def test_piso_do_inventario(self):
        vms={n:None for n,_ in p.TARGETS}
        vms["diztudo-bd"]={"lifecycle-state":"RUNNING"}
        vms["diztudo-micro-1"]={"lifecycle-state":"RUNNING"}
        self.assertEqual(p.inventory_floor(vms),dict(cores=1,memory=6,micro=1,storage=100))
    def _cli(self,*args):
        if args[:2]==("iam","region-subscription"):
            return [{"region-name":"sa-saopaulo-1","is-home-region":True}]
        if args[:2]==("iam","availability-domain"): return [{"name":"AD1"}]
        raise AssertionError(args)
    def _relogio(self,passo=60):
        t=[0.0]
        def mono(): t[0]+=passo; return t[0]
        return mono
    def test_execucao_longa_429_espera_e_continua(self):
        amd={"shape":p.AMD,"lifecycle-state":"RUNNING"}
        vms=[{**amd,"display-name":"diztudo-micro-1"},{**amd,"display-name":"diztudo-micro-2"}]
        usage=dict(cores=0,memory=0,micro=2,storage=100)
        avail=dict(cores=2,memory=12,micro=0,storage=100)
        launches=[p.OCIError("TooManyRequests","limite")]+[p.OCIError("InternalError","capacidade")]*100
        with patch.dict(os.environ,{"TENANCY":"teste","REGIAO":"sa-saopaulo-1"}), patch.object(p,"LONGA",True), patch.object(p,"PRAZO_MIN",20), patch.object(p,"oci",side_effect=self._cli), patch.object(p,"list_instances",return_value=vms), patch.object(p,"network",return_value={"id":"sub"}), patch.object(p,"limits",return_value=(usage,{"AD1":avail})), patch.object(p,"launch",side_effect=launches) as launch, patch.object(p.time,"sleep") as sleep, patch.object(p.time,"monotonic",side_effect=self._relogio(30)):
            p.run()
        nomes=[c.args[3] for c in launch.call_args_list]
        self.assertEqual(nomes[0],"diztudo-bd")
        self.assertGreaterEqual(len(nomes),2)  # o 429 não encerrou a execução
        self.assertTrue(sleep.called)
    def test_execucao_longa_ambiguo_encerra(self):
        with patch.dict(os.environ,{"TENANCY":"teste","REGIAO":"sa-saopaulo-1"}), patch.object(p,"LONGA",True), patch.object(p,"PRAZO_MIN",20), patch.object(p,"oci",side_effect=self._cli), patch.object(p,"list_instances",return_value=[]), patch.object(p,"network",return_value={"id":"sub"}), patch.object(p,"limits",return_value=(dict(cores=0,memory=0,micro=0,storage=0),{"AD1":dict(p.CAPS)})), patch.object(p,"launch",side_effect=[p.OCIError("Timeout","inconclusivo")]) as launch, patch.object(p.time,"sleep"):
            with self.assertRaises(p.OCIError): p.run()
            self.assertEqual(launch.call_count,1)
    def test_execucao_longa_espera_transicao_antes_da_proxima(self):
        amd={"shape":p.AMD,"lifecycle-state":"RUNNING"}
        base=[{**amd,"display-name":"diztudo-micro-1"},{**amd,"display-name":"diztudo-micro-2"}]
        bd={"display-name":"diztudo-bd","shape":p.ARM,"shape-config":{"ocpus":1,"memory-in-gbs":6}}
        estados=iter([base,base,base,[*base,{**bd,"lifecycle-state":"PROVISIONING"}]]+[[*base,{**bd,"lifecycle-state":"RUNNING"}]]*50)
        usage=dict(cores=0,memory=0,micro=2,storage=100)  # cotas ainda sem refletir a Ampere criada
        with patch.dict(os.environ,{"TENANCY":"teste","REGIAO":"sa-saopaulo-1"}), patch.object(p,"LONGA",True), patch.object(p,"PRAZO_MIN",20), patch.object(p,"oci",side_effect=self._cli), patch.object(p,"list_instances",side_effect=lambda c: next(estados)), patch.object(p,"network",return_value={"id":"sub"}), patch.object(p,"limits",return_value=(usage,{"AD1":dict(cores=2,memory=12,micro=0,storage=100)})) as lim, patch.object(p,"launch",side_effect=[{"id":"bd"},p.OCIError("InternalError","capacidade")]+[p.OCIError("InternalError","capacidade")]*20) as launch, patch.object(p.time,"sleep"), patch.object(p.time,"monotonic",side_effect=self._relogio(60)):
            p.run()
        nomes=[c.args[3] for c in launch.call_args_list]
        self.assertEqual(nomes[0],"diztudo-bd")
        self.assertEqual(nomes[1],"diztudo-processamento")
        self.assertNotIn("diztudo-bd",nomes[1:])
if __name__=="__main__": unittest.main()
