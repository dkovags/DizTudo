# Plataforma DizTudo

Planejador de estudos para concursos: monta o plano a partir do edital e da banca, considerando o tempo disponível,
o material e o que o candidato sabe menos; traz questões no padrão da banca e aponta as lacunas pelas respostas.

Publicado em **https://diztudo.kovags.com** (GitHub Pages). Mesmo padrão arquitetural do SplitApp: a interface fala
só com a API PHP em `kovags.com/api/diztudo` (`backend/`, implantada pelo `.cpanel.yml`), que é a única a acessar o
banco Neon e a IA (Gemini). A mesma interface também roda como protótipo no Claude; `js/main.js` detecta o ambiente.

```
index.html, css/          telas e visual (marca roxo e laranja, impressão)
js/main.js                ponto de entrada: escolhe repositório e IA conforme o ambiente
js/dominio/               regras puras (edital, prioridade, plano, proficiência, material, provas, bancas, datas)
js/dados/                 estado, cliente da API, repositórios (API, navegador, Neon anterior) e catálogo de editais
js/servicos/              IA (pedidos em ia.js; ia-api.js leva à API) e leitura de PDF
js/ui/                    uma tela por aba + app.js
backend/                  API PHP: Http → Controller → Application → Domain → Repository → Infra (ver backend/README.md)
tests/                    testes do domínio e do cliente da API
```

Testes: `node --test tests/*.test.mjs`, `php backend/tests/rodar.php` e `backend/tests/integracao.php`
(API inteira num Postgres local).

Histórico: até dezembro de 2026 o DizTudo ficava na pasta `diztudo/` do repositório `dkovags/portal-pessoal`
(este repositório preserva esse histórico).
