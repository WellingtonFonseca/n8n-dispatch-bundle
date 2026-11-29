---
id: visao-geral
titulo: n8n Dispatch
grupo: Visão geral
---

## 1. O que é o plugin {#o-que-e}

- O n8n Dispatch faz o Mautic **enviar Email, SMS e HSM (WhatsApp) pelo n8n**.
- Vocês continuam criando templates e montando jornadas no Mautic.
- O envio de verdade é entregue a um webhook do n8n.
- O plugin não altera arquivos do núcleo do Mautic e funciona sozinho.

:::exemplo
**Jornada de boas-vindas**

- Passo 1: **Enviar Email (N8N)** com o Email "Boas-vindas".
- Passo 2: **Enviar HSM (N8N)** com o template "Lembrete de matrícula".

Cada passo chama o n8n. O resultado aparece na linha do tempo do contato.
:::

## 2. Onde fica no Mautic {#onde-fica}

- Menu principal **N8N Dispatch**, com quatro itens: **Disparos**, **Emails**, **SMS** e **HSM**.
- Ações de campanha: **Enviar Email (N8N)**, **Enviar SMS (N8N)** e **Enviar HSM (N8N)**.
- Configuração: **Configurações > Plugins > N8N Dispatch** (webhook, token e checagem de status).
- Depois de atualizar o plugin, rode `mautic:plugins:reload` para criar ou ajustar as tabelas.

## 3. Os três canais {#canais}

| Canal | O que é enviado | Cabeçalho no webhook |
|---|---|---|
| Email | Um Email do Mautic, com suas variáveis | `email.send` |
| SMS | O texto do template, já com as variáveis trocadas | `sms.send` |
| HSM | Um template de WhatsApp aprovado na Meta | `hsm.send` |

- Todo Email salvo (pela tela ou pela API) também é avisado ao n8n com `email.save`, para o Mirror registrar o template.
- Se o Email falhar ao sincronizar, uma rotina envia de novo os que ficaram desatualizados.
- Um Email pode ser enviado pelo próprio Mautic, em vez do n8n (opção **Enviar por**).

## 4. Três modos de cada passo {#modos}

- **Teste:** grava o que seria enviado na linha do tempo do contato. Não chama o n8n.
- **Produção:** chama o n8n de verdade.
- **Pausado:** não chama o n8n, grava como no teste e o contato **segue** para o próximo passo.

:::aviso
Um contato na lista de **Não contatar** do canal fica de fora, sem chamada. O passo segue com o motivo registrado.
:::

## 5. Antes de um envio real {#guardas}

- Contato sem telefone falha no SMS e no HSM.
- Integração desligada ou sem `webhook_url` falha o lote inteiro.
- Um passo que falha é tentado de novo a cada hora e **nunca** despublica a campanha.
- O nome do passo é sempre o nome do template escolhido, mesmo que se digite outro.
