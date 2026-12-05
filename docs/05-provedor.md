---
id: provedor
titulo: HSM por outro provedor
grupo: Integração com o n8n
---

## 19. Enviar por 360Dialog {#provedor}

- Cada template tem o campo **Enviar por**: `n8n` ou `360Dialog`.
- Com `360Dialog`, o HSM é entregue ao plugin DialogHSM, sem passar pelo webhook do n8n.
- O campo **Router** vira uma lista dos números do plugin.
- O n8n Dispatch só acompanha até a resposta do plugin: o passo dá **Sucesso** ou **Falhou**, com o motivo.
- O que acontece depois (Meta, entregue, lido) é do plugin DialogHSM.
- Sem o plugin DialogHSM instalado, o n8n Dispatch funciona normalmente.

## 20. O que muda com 360Dialog {#muda}

- Não há retorno da Meta, selo da Meta, checagem de status nem alerta de falha na checagem.
- Continuam: modos teste, produção e pausado, corpo, resposta, sucesso ou falha e os alertas de campanha.
- Imagens só são aceitas em `.jpg`, `.jpeg` e `.png`.
- Botão com variável (URL dinâmica) por cartão **não** é suportado.

## 21. Reenviar {#reenvio-provedor}

- Só se reenvia o que o plugin **recusou**.
- Um reenvio aceito limpa a falha do log. Um recusado continua falhado e gera alerta.
- O mesmo contato no mesmo passo, dentro de 1 hora, recebe sucesso sem novo envio.

## 22. SMS por Infobip {#sms-infobip}

- O template de SMS também tem o campo **Enviar por**: `N8N` ou `Infobip`.
- Com `Infobip`, o campo **Router** vira uma lista dos números ativos cadastrados em Infobip > Numbers.
- O SMS sai pela conta e pelo remetente do número escolhido, sem passar pelo webhook do n8n.
- O passo dá **Sucesso** ou **Falhou**, com o motivo. A entrega ao celular é do Infobip.
- Só se reenvia o que o Infobip **recusou** ou que não foi entregue por um erro **passageiro**.
- O relatório de entrega do Infobip aparece no card como **Entrega** (com o motivo em português). SMS não entregue conta como **Falhou**.
- Erro permanente do número (inexistente, desativado, STOP): o contato vai para **Não contatar (SMS)** e o reenvio não é permitido.
- Se o relatório de entrega não chegar, o comando `n8ndispatch:infobip:recover` consulta o Infobip (últimas 48 h) e preenche a Entrega. Ele precisa de uma linha no cron, uma vez por hora (veja o capítulo 27). O número precisa da permissão de logs na chave do Infobip.
- Erro da conta (limite, remetente bloqueado, spam): o plugin envia o alerta `sms.account_error` ao webhook (uma vez a cada 6 h por número e erro).
- Sem o plugin Infobip instalado (ou com o número desativado ou excluído), o template não salva com Infobip.
