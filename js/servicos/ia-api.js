// IA pela API do DizTudo: mesma forma da capacidade "sample" do protótipo (sample(prompt) devolve texto e
// sample.json(prompt) devolve o JSON lido), para que criarIA() use os mesmos pedidos nos dois ambientes.
// A chave da Anthropic e o limite diário ficam no servidor.

export function criarSampleApi(api) {
  const sample = async prompt => (await api.chamar('POST', '/ia', { prompt })).texto;
  sample.json = async prompt => (await api.chamar('POST', '/ia', { prompt, json: true })).valor;
  return sample;
}
