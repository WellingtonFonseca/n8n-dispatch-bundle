---
id: payload
titulo: Payload e variáveis
grupo: Integração com o n8n
---

## 15. O que o n8n recebe {#payload}

Todo envio manda estes campos:

| Campo | Conteúdo |
|---|---|
| `contact_id` | Id do contato |
| `contact_email` | Email do contato |
| `contact_phone` | Telefone do contato |
| `contact_name` | Nome do contato |
| `status` | `test`, `production` ou `paused` |
| `language` | Idioma do template |
| `variables` | Variáveis já formatadas |

- **Email:** também manda `mautic_template_id`.
- **SMS:** também manda `message`, o texto com todas as `{{variáveis}}` já trocadas.
- **HSM:** também manda `hsm_router`, `hsm_template`, `hsm_type` e, nos tipos Carrossel e Imagem, `cards`.
- O formato de `cards` é lido pelos nós Code do n8n. Não mude.
- Os campos `contact_inst_*` saem vazios quando o contato não tem o campo correspondente.

:::aviso
O n8n responde 400 para um contato sem empresa ou instituição preenchida. Preencha esses campos antes de disparar.
:::

## 16. De onde vem cada variável {#fontes}

- **Fixo:** um valor digitado no template.
- **Campo do contato:** lido do cadastro do contato.
- **Custom Object:** lido dos itens do segmento de origem da campanha.
- Com vários itens, o Email junta com `<br>` e o SMS e o HSM com vírgula.

## 17. Datas e decimais {#formato}

- O formato segue o idioma do template: `pt_BR` usa dia/mês/ano e vírgula; `en_US` usa mês/dia/ano e ponto.
- Idioma fora da lista cai em `pt_BR`.
- Datas perdem a hora. Decimais saem com pelo menos duas casas, como `3,75` ou `2,00`.
- Há um campo **Cálculo** para somar dias a uma data ou um número a um valor.

## 18. Regras ao salvar {#regras}

- Um passo Email exige um Email escolhido. A API recusa com 400 quando falta ou não existe.
- Um passo em produção sem Email falha com o motivo: "sem Email escolhido" ou "Email apagado".
- Uma variável **sem texto** falha o passo antes da chamada no HSM por provedor.
- Um erro de envio fica gravado no log do disparo, com o motivo.
- O status do HTTP menor que 300 é sucesso. Erro de rede grava status 0.
