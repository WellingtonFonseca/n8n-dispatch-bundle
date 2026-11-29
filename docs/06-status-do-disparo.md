---
id: status
titulo: Status do disparo (callback)
grupo: Integração com o n8n
---

## 22. Como funciona {#como-funciona}

- O Mautic guarda os ids que o n8n devolveu no disparo.
- De tempos em tempos, manda ao **mesmo webhook** a lista dos ids ainda sem resposta final.
- O n8n consulta o Mirror (e a Meta, no HSM) e responde com o resultado de cada id.
- O Mautic grava e mostra o resultado no card do disparo, na linha do tempo do contato.
- O n8n **não** precisa de tabela própria nem de workflow agendado.

## 23. Ajustes {#ajustes}

| Ajuste | Padrão | Faixa |
|---|---|---|
| Checagem ligada | desligada | liga e desliga |
| Intervalo | 60 min | 5 a 1440 |
| Ids por chamada | 100 | 10 a 1000 |
| Pausa entre chamadas | 1000 ms | 0 a 60000 |
| Tempo sem resposta | 180 s | 10 a 900 |
| Duração máxima | 300 s | até 1800 |

- Ficam em **Configurações > Plugins > N8N Dispatch**.
- O bloco **Última execução** mostra a data, o estado e, por canal, quantos ids foram perguntados, mudaram, ficaram iguais ou são desconhecidos.
- O botão **Checar agora** faz uma chamada por canal, mesmo com a checagem desligada.

:::aviso
O guia completo para montar o workflow no n8n (formato da pergunta e da resposta) está no arquivo `docs/status-poll.pt-BR.md` do repositório.
:::
