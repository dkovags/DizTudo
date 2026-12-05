// Repositório no navegador (protótipo no Claude): localStorage.
// Interface comum dos repositórios: carregar() -> {dados, provas}; salvar(chave, valor) -> boolean; flush() -> Promise.

const CHAVES = { dados: 'diztudo-v1', provas: 'diztudo-provas' };

function ler(k) {
  try { return JSON.parse(localStorage.getItem(k)); } catch (e) { return null; }
}

export function criarRepositorioLocal() {
  return {
    descricao: 'Seus dados ficam só neste navegador. Copie o backup para guardar ou levar a outro aparelho.',
    carregar() {
      const provas = ler(CHAVES.provas);
      return { dados: ler(CHAVES.dados), provas: Array.isArray(provas) ? provas : [] };
    },
    salvar(chave, valor) {
      try { localStorage.setItem(CHAVES[chave], JSON.stringify(valor)); return true; } catch (e) { return false; }
    },
    flush() { return Promise.resolve(); },
  };
}
