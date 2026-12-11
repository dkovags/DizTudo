import unittest
from unittest.mock import patch
import provisionar as p

class TestProvisionamento(unittest.TestCase):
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
if __name__=="__main__": unittest.main()
