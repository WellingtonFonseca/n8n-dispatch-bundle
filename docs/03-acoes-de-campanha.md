---
id: campanhas
titulo: Ações de campanha
grupo: Uso
---

## 12. As três ações {#acoes}

- **Enviar Email (N8N):** escolhe um Email do Mautic e liga as `{{variáveis}}` dele.
- **Enviar SMS (N8N):** escolhe um template de SMS.
- **Enviar HSM (N8N):** escolhe um template de HSM.
- Cada passo tem o **status** (Teste, Produção ou Pausado). O primeiro da lista é Teste.
- As variáveis se ligam a um valor fixo, a um campo do contato ou a um campo de Custom Object.

## 13. No canvas da campanha {#canvas}

- Um selo no canto superior esquerdo mostra o modo: roxo = teste, verde = produção, laranja = pausado.
- A linha sob o tipo mostra o nome do template realmente enviado.
- Na prévia só de leitura da jornada, o ícone e o selo também aparecem.

## 14. Nome do passo {#nome}

- O nome do passo é sempre o do template escolhido, para o histórico do contato dizer o que foi enviado.
- Renomear o template renomeia os passos que o usam.
- Para ajustar passos antigos, rode uma vez `n8ndispatch:events:sync-names` (aceita `--dry-run`).
