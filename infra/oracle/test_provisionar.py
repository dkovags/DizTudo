import unittest
import os
import tempfile
from unittest.mock import patch
import provisionar as p

class TestProvisionamento(unittest.TestCase):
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
if __name__=="__main__": unittest.main()
