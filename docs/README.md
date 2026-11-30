# Documentação (GitHub Pages)

Fonte em `.md` (pt-BR). O script `_tools/build.py` gera `_site/index.html` no layout do modelo. Sem dependências além do Python 3.

    python3 docs/_tools/build.py            # gera docs/_site/index.html

Publica sozinho em push na `main` (`.github/workflows/pages.yml`). Ligar uma vez em Settings > Pages > Source: GitHub Actions.

## Arquivos

- `site.txt`: título, marca, data e rodapé.
- `NN-*.md`: texto corrido. Cada `## Título {#id}` vira item do menu lateral.
- `../CHANGELOG.md`: vira a seção "Changelog" no fim da página (um bloco por dia, mesmas regras da aba do plugin).
- `_tools/style.css`: CSS do modelo.

## Dialeto

`**negrito**`, `*itálico*`, `` `código` ``, `[[GET]]` (selo de método), tabelas `|`, listas `- `. Blocos `:::meta`, `:::aviso`, `:::exemplo`, `:::glossario` e `:::codigo Título | status | err` (painel escuro à direita; status `curl` = comando).
