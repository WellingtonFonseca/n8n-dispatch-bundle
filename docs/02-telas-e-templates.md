---
id: telas
titulo: Telas e templates
grupo: Uso
---

## 6. Templates de SMS e HSM {#templates}

- Menu **N8N Dispatch > SMS** e **N8N Dispatch > HSM**: lista, novo, editar, clonar e excluir, como nas telas do Mautic.
- O texto e o mapeamento das variáveis ficam no template. Os passos só apontam para ele.
- Editar o template vale para **todas** as campanhas que o usam, na hora do envio.
- Um template em uso por uma campanha **não pode ser excluído**. A aba **Campanhas** mostra onde ele é usado.
- O mesmo vale para um Email usado por um passo **Enviar Email (N8N)**.
- Nas duas telas há as abas **Template**, **Campanhas** e **Histórico** (todas as mudanças feitas).
- Clicar no nome na lista abre uma janela só de leitura, com botão **Editar**.
- A coluna **Status** da lista tem ícone e a ação **Ativar / Desativar**.

## 7. Campos do template HSM {#hsm}

| Campo | Para que serve |
|---|---|
| Router | Rota do n8n que envia a mensagem |
| HSM Template | Nome do template **no WhatsApp** (não é um id) |
| Tipo | Texto, Carrossel ou Imagem |
| Enviar por | `n8n` ou `360Dialog` (veja a seção Provedor) |
| Idioma | Formato de datas e decimais das variáveis |

- O campo de texto nunca vai para o WhatsApp: ele existe só para achar as `{{variáveis}}`.
- Os tipos **Carrossel** e **Imagem** têm cartões, com validação ao salvar.

## 8. Tela Disparos {#disparos}

- Menu **N8N Dispatch > Disparos**: todos os envios, do mais novo para o mais antigo.
- Precisa da permissão **Campanhas > Total**.
- Colunas: data, status do retorno, modo do passo, tipo (Email, SMS ou HSM), campanha, template e contato.
- Filtros: campanha, template, intervalo de datas e status do retorno.
- **Exportar** (ao lado de Filtrar): escolha o **Formato** (CSV até 50.000 linhas ou Excel até 5.000), os **Campos extras do contato** e clique em **Baixar**. O arquivo traz os disparos dos filtros aplicados, de todas as páginas, os mais recentes primeiro, com o ID do contato. Se passar do limite, só as linhas mais recentes entram e uma linha de aviso fecha o arquivo.
- O botão só aparece com a permissão de exportar contatos e a de ver todos os contatos, além de Campanhas > Total.
- **Detalhes** abre o mesmo card que aparece na linha do tempo do contato. O card tem as abas **Detalhes** e **Histórico**.

## 9. Reenviar {#reenviar}

- Aparece no menu da linha só quando o envio terminou em erro ou foi recusado.
- Abre um formulário com as variáveis e a prévia da mensagem.
- Pede confirmação, avisando que o contato pode receber duas vezes.
- O reenvio mantém a mesma linha do disparo e ganha uma nova data.

## 10. Alertas ao n8n {#alertas}

- Campanha desligada, aviso de falhas, pico de rejeição (bounce), falha na checagem de status e falha no reenvio.
- Os alertas aparecem na aba **Alertas** da configuração do plugin.

## 11. Passo que falha {#passo-falha}

- O passo é tentado de novo a cada hora.
- Contatos parados no passo ficam visíveis.
- Uma proteção impede que a falha despublique a campanha.
