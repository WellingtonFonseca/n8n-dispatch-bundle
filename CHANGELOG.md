# Changelog

Um bloco por dia, do mais novo para o mais antigo. Formato fixo: `## AAAA-MM-DD` e uma linha `- ` por mudança (a tela do plugin lê este arquivo).

## 2026-12-19
<!-- v0.37.0 -->
- Tela Disparos: novo botão Exportar, ao lado de Filtrar. Baixa em CSV (até 50.000 linhas) ou Excel (até 5.000) os disparos dos filtros aplicados, todas as páginas, com o ID do contato e os campos do contato que você escolher. Precisa da permissão de exportar contatos e de ver todos os contatos

## 2026-12-18
<!-- v0.35.0 -->
<!-- v0.35.1 -->
<!-- v0.36.0 -->
- Configuração do plugin: nova aba Log, com o passo a passo dos envios (campanha, reenvio, n8n, Mautic, Infobip, Dialog, Mirror, alertas e erros). Escolha o período e baixe em CSV ou Excel para enviar no chat. O log é guardado por 30 dias; o CSV traz no máximo as 50.000 linhas mais recentes e o Excel as 5.000
- Reenviar: agora usa o Enviar por atual do email. Se o email foi trocado de n8n para Mautic, o reenvio sai pelo Mautic com o template atual e as variáveis preenchidas no formulário
- Email de segmento: agora é sempre enviado pelo próprio Mautic (rastreio, descadastro e Não Contatar do Mautic); o plugin só preenche as variáveis {{...}} de cada contato
- Email de segmento: o campo Enviar por fica fixo em Mautic (desabilitado) com um alerta de aviso acima, e a origem Custom Object fica desabilitada nas variáveis

## 2026-12-16
<!-- v0.34.0 -->
- Envio por n8n: o e-mail enviado pelo n8n agora é marcado com a origem n8n-dispatch, e o Mirror deixa de registrá-lo
- Envio de HSM direto pelo DialogHSM: o plugin agora avisa o Mirror quando o DialogHSM aceita a mensagem (primeiro envio e reenvio), para o Mirror registrar o evento

## 2026-12-10
<!-- v0.32.0 -->
<!-- v0.33.0 -->
- Histórico do disparo (cartão do disparo e Timeline do contato): a tabela agora segue o layout do histórico do Mirror, com colunas Data, Tipo (Disparo ou Callback, com o ID abaixo), Status (com a mensagem abaixo), Requisição e Resposta; a Requisição mostra o corpo enviado ao n8n apenas no último disparo realmente enviado

## 2026-12-08
<!-- v0.28.1 -->
<!-- v0.29.0 -->
<!-- v0.30.0 -->
<!-- v0.31.0 -->
- Modelo HSM e Modelo SMS: o aviso sobre placeholders do texto agora aparece em um alerta azul à direita do campo Texto, e as variáveis usam a mesma grade do e-mail (no SMS, os campos Provedor e Número também ficam mais estreitos)

## 2026-12-06
<!-- v0.27.0 -->
<!-- v0.28.0 -->
- SMS Infobip: o N8N Dispatch agora só entrega o SMS ao plugin Infobip; o acompanhamento da entrega (relatório, Não contatar, alertas de conta e recuperação) é do plugin Infobip. O card deixou de mostrar a Entrega, o SMS aparece como Sucesso ou Falhou conforme a resposta no envio e só se reenvia o que o Infobip recusou. O comando n8ndispatch:infobip:recover foi removido: use infobip:sms:recover no cron
- Detalhes do disparo: o card agora tem as abas Detalhes e Histórico lado a lado; o histórico deixou de ficar abaixo dos dados e não precisa mais de clique para expandir

## 2026-12-05
<!-- v0.25.0 -->
<!-- v0.26.0 -->
- SMS Infobip: nova rotina de recuperação (n8ndispatch:infobip:recover, rodar a cada hora no cron) que consulta o Infobip pelas últimas 48 horas e preenche a Entrega dos SMS cujo relatório não chegou; o webhook continua sendo o caminho principal
- SMS Infobip: número cuja chave não tem permissão de logs é pulado, sem derrubar a rotina

## 2026-12-04
<!-- v0.24.0 -->
- Template de SMS: novo campo "Enviar por" (N8N ou Infobip); com Infobip aparece o select Router, com os números cadastrados no plugin Infobip que estão ativos
- SMS enviado pelo Infobip: o passo da campanha dá Sucesso ou Falhou com o motivo, o card aparece no Timeline e na tela de detalhes, e é possível reenviar o que o Infobip recusou
- Sem o plugin Infobip instalado, o SMS continua saindo pelo N8N normalmente
- SMS Infobip: o card (Timeline e detalhes) mostra a Entrega informada pelo Infobip (entregue, não entregue, expirado, rejeitado) com o motivo em português; SMS não entregue conta como Falhou
- SMS Infobip: erro permanente do número (inexistente, desativado, STOP) marca o contato como Não contatar (SMS), como o bounce de email, e o reenvio é bloqueado
- SMS Infobip: só o erro passageiro pode ser reenviado
- SMS Infobip: erro da conta (limite, remetente bloqueado, spam) envia o alerta sms.account_error ao webhook, no máximo uma vez a cada 6 horas por número e erro

## 2026-12-03
<!-- v0.22.0 -->
- Editor de email: a aba Variáveis N8N agora usa linhas no estilo dos filtros de segmento: nome da variável, depois tipo de valor, Custom Object e campo (em coluna), e o campo Cálculo à direita

## 2026-12-01
<!-- v0.21.1 -->
- No canvas da campanha, o badge de status do N8N passou do canto superior esquerdo para o inferior esquerdo do nó, para não ficar sobre os botões do nó

## 2026-11-30
<!-- v0.21.0 -->
- Email: com Enviar por: Mautic, salvar o email não envia mais nada ao webhook do N8N (o disparo sai direto pelo Mautic). Só Enviar por: N8N aciona o webhook ao salvar

## 2026-11-28 · v0.17.1
<!-- v0.17.2 -->
<!-- v0.18.0 -->
<!-- v0.18.1 -->
<!-- v0.19.0 -->
<!-- v0.19.1 -->
<!-- v0.19.2 -->
<!-- v0.19.3 -->
<!-- v0.19.4 -->
<!-- v0.19.5 -->
<!-- v0.20.0 -->
- Selos de status: todas as telas do plugin (Disparos, Timeline, listas de templates, logs, cartões do canvas) usam o mesmo selo, com as cores de antes
- Selos de status: o selo de tradução agora é azul
- Plugins > n8n Dispatch > Sobre: o nome do plugin agora mostra a versão, no formato "N8N Dispatch • versão"

## 2026-11-26
- Campanhas: os nós do N8N agora se chamam Enviar Email (N8N), Enviar SMS (N8N) e Enviar HSM (N8N)
- Lista de e-mails: nova coluna Enviar por (N8N ou Mautic), entre o nome e a categoria

## 2026-11-25
- E-mail > Editar: novo campo Enviar por (N8N ou Mautic), acima do Assunto; N8N é o padrão e envia pelo webhook, Mautic usa o envio interno do Mautic, e cada e-mail escolhe o seu
- Removido o campo Enviar o Email por das configurações do plugin; quem o tinha em Mautic continua enviando os e-mails já existentes pelo Mautic

## 2026-11-24
- Formulário do HSM: o campo Texto do HSM volta a aparecer com um template do 360dialog escolhido, em somente leitura (acompanha o template); com o preenchimento manual continua editável
- Modal de detalhes do HSM: agora tem a mesma largura da modal de detalhes do segmento; para templates do DialogHSM, mostra a aba JSON 360Dialog (com botão Copiar) e a prévia do WhatsApp à direita de uma divisória na aba Template
- Formulário do HSM: nova aba JSON 360Dialog (última aba, só com um template do 360dialog escolhido) mostrando o JSON do template em somente leitura, com botão Copiar; o JSON não é salvo com o template
- Formulário do HSM: ao escolher um template do 360dialog, os campos de card ficam limitados à quantidade de cards do template, e o aviso pede o preenchimento de cada card
- Formulário do HSM: com o 360dialog como ferramenta de disparo, o template é escolhido da lista do plugin DialogHSM (o idioma vem de lá) e a prévia no estilo WhatsApp aparece na coluna da direita, flutuando enquanto o formulário rola, com o fundo e os balões seguindo o tema do Mautic
- Formulário do HSM: o Tipo fica somente leitura enquanto um template do 360dialog está escolhido, e o ícone de atualizar gira enquanto a lista carrega
- HSM: novos tipos vídeo e documento, e os botões do template (URL e código para copiar) agora têm valores enviados ao DialogHSM; o reenvio lista os valores dos botões separados das variáveis do corpo
- HSM: ao escolher de novo um template salvo que não existe mais no DialogHSM, o formulário restaura o tipo, o bloqueio, o texto e as variáveis salvos

## 2026-11-23
- Na janela de detalhes do SMS, o título agora é o nome do template, com o badge de status (o mesmo da coluna Status da lista) logo abaixo; o badge que ficava dentro da aba foi removido
- Na janela de detalhes do HSM, o título agora é o nome do template, com o badge de status (o mesmo da coluna Status da lista) logo abaixo; o badge que ficava dentro da aba foi removido
- Na aba Variáveis n8n dos templates de e-mail, SMS e HSM, a mensagem sobre o cálculo agora aparece dentro de um alert informativo

## 2026-11-19
- A pausa entre duas chamadas ao n8n (verificação de status e reenvio do Mirror) agora conta a partir do fim da chamada anterior: uma chamada lenta não é mais seguida de imediato pela próxima

## 2026-11-18
- A janela de configurações do plugin abre em uma aba Sobre, com o ícone, o nome e uma frase sobre o plugin. A janela fica mais larga (780 px)
- O logo do n8n mudou para o novo símbolo oficial: no ícone do plugin (tile de Configurações > Plugins e lista de plugins) e no ícone do menu N8N Dispatch

## 2026-11-17
- O alerta de contatos presos agora envia até 10 motivos de falha por passo (antes eram 3), do mais comum para o menos comum. O campo continua top_reasons

## 2026-11-16
- O alerta de contatos presos não espera mais o fim da verificação de status nem do reenvio ao Mirror: a varredura tem uma fila própria e roda no mesmo ciclo do cron que essas tarefas
- Um passo de disparo do plugin (Email, SMS ou HSM) que falha não desliga mais a campanha. Antes, com 10% dos contatos falhos em um só passo, o Mautic desligava a campanha inteira e parava os alunos dos outros passos. Agora o contato que falhou continua sendo tentado de novo a cada hora, até alguém corrigir a causa (por exemplo, colocar o telefone), cancelar o evento na Timeline do contato ou tirar o contato da campanha
- Novo alerta alert.campaign.step_failing: de tempos em tempos o Mautic conta, por passo, os contatos que falharam a tolerância de vezes ou mais e envia um alerta com a campanha, o passo, quantos contatos estão presos, o maior número de falhas, há quantas horas a falha mais antiga e os motivos mais comuns. O alerta se repete a cada varredura enquanto houver contato preso e para quando não houver nenhum. Campanha desligada não alerta
- A aba Alertas ganhou dois campos: quantas falhas de um contato em um passo contam como preso (padrão 3) e de quantos em quantos minutos o Mautic faz a varredura (padrão 60)
- Os passos do plugin que falham não geram mais o aviso do sino do Mautic a cada contato, nem os alertas de campanha desligada e de aviso de falhas, que continuam valendo para os passos de outros plugins e do próprio Mautic

## 2026-11-13
- A janela do Reenviar mostra campanha, template e contato na tabela Detalhes, igual à janela de detalhes do disparo
- O resultado de cada sincronização do Email com o Mirror fica registrado: ok, falhou (com o erro) ou pulado. Salvar o Email continua sem esperar por isso e sem falhar por causa do n8n
- Nova opção na aba Funcionalidades: reenviar ao Mirror os Emails fora de sincronia. A cada 2 horas o Mautic reenvia, um por vez e com uma pausa entre eles, os Emails cuja sincronização falhou, que nunca foram sincronizados ou que mudaram. Uma vez por dia todo Email é reenviado, dividido entre as rodadas. Vem desligada
- A aba Mirror lista as últimas rodadas do reenvio em uma tabela, como o log da aba Alertas: status, detalhe (o erro), data, pendentes, chamadas, ok, falhas, ignorados e quantos ficaram para a próxima
- A opção de reenviar ao Mirror virou Enviar ao Mirror os Emails e vem ligada. Desligada, o Mautic não envia nada ao Mirror: nem ao salvar o Email, nem pelo reenvio a cada 2 horas. Uma rodada que já começou termina antes de parar
- Um Email com o HTML vazio não é mais enviado ao n8n nem recebe o rodapé de descadastro
- Uma resposta do n8n com sucesso mas com um campo error no corpo agora conta como falha da sincronização

## 2026-11-12
- As listas de templates de HSM e de SMS têm o campo de filtro quadrado, e o menu da engrenagem abre para a esquerda, sem sair da tela

## 2026-11-11
- O template de HSM e o de SMS ganharam o campo Enviar por. Um HSM pode sair pelo plugin DialogHSM (360Dialog): no template escolhe-se o número do DialogHSM no lugar do router. Sem o plugin instalado nada muda
- Um HSM enviado pelo DialogHSM não passa pelo n8n: o passo da campanha termina quando o DialogHSM responde. Sucesso se ele aceitou, Falhou com o motivo se recusou (telefone inválido, template inexistente). Entregue, lido e respondido aparecem na timeline do próprio DialogHSM
- Reenviar vale para o HSM que o DialogHSM recusou: usa os mesmos dados do primeiro envio ou os valores do formulário de Reenviar. Se aceitar, o erro some; se recusar de novo, o disparo continua Falhou e o alerta de reenvio dispara
- Um HSM ou SMS com variável faltando um número (por exemplo {{1}} e {{3}}), com {{0}} ou com mais de 50 variáveis é recusado ao salvar
- A tela Disparos ganhou a coluna Tipo (Email, SMS ou HSM) entre Status da etapa e Campanha
- O cartão de cada disparo (detalhes e histórico do contato) começa pelos status, depois o erro num alerta vermelho e uma tabela Detalhes com data, campanha, template e contato, mais as linhas do canal (número do DialogHSM e wamid, ou envio, abertura e cliques do Email enviado pelo Mautic). Bounce e descadastro entram no alerta
- Novo botão Voltar nas telas de editar SMS e HSM, e títulos novos: SMS, HSM, Novo SMS, Novo HSM, Editar SMS, Editar HSM. A lista e os detalhes do template mostram como ele é enviado
- Nova aba Histórico, a última, nas telas de editar e nos detalhes de SMS e HSM: cada alteração com data, usuário, campo, valor antes e valor depois, no idioma de quem vê. Só mostra o que mudou depois desta versão
- A aba Alertas ganhou a lista Alertas recentes: cada alerta que o Mautic gerou, com a data, a campanha e se foi enviado ao n8n ou não, e o motivo quando não foi (opção desligada, webhook sem configurar, n8n recusou ou fora do ar). O status é um ícone (check verde ou X vermelho) que mostra a palavra ao passar o mouse; a lista rola para o lado quando o nome da campanha é longo. Com a opção Enviar alertas desligada o Mautic continua registrando o que teria enviado
- Novo ícone do plugin: o logo do n8n sobre o disco azul do Mautic, com sombra longa, no tile de Configurações > Plugins e na lista de plugins
- Os itens Emails, SMS e HSM saíram do menu Canais e agora ficam dentro do menu N8N Dispatch, junto com Disparos. No menu, os de SMS e HSM passaram a se chamar só SMS e HSM. O menu N8N Dispatch aparece para quem pode abrir pelo menos um desses itens

## 2026-11-10
- Novo tipo de HSM, Imagem: o template envia uma única imagem (um link https) no cabeçalho da mensagem. O formulário mostra um campo só, com o aviso enquanto o link não está certo. O n8n recebe hsm_type image e a imagem em cards, com um item
- Nova aba Alertas nas configurações do plugin. Ligada, ela envia ao n8n, pelo mesmo webhook dos disparos, um alerta quando algo dá errado. No n8n você escolhe por onde avisar: Teams, email, WhatsApp
- Alerta quando o Mautic despublica uma campanha por falhas, com a campanha, o passo, a quantidade de falhas e o último motivo
- Aviso antes disso, quando um passo falha em 5% dos contatos (campanhas com menos de 20 contatos não recebem o aviso, porque caem de uma vez)
- Alerta de bounce: quando os bounces chegam a 10% dos Emails enviados na última hora, com pelo menos 20 Emails
- Alerta quando uma execução do poll de status termina com erro e quando um reenvio falha de novo
- Os limites (porcentagens, janela e mínimos) ficam na aba Alertas. A aba vem desligada
- A aba Alertas ganhou o campo Nome desta instância. O nome vai em todo alerta, no campo instance, para o n8n dizer no Teams qual instância tem o problema
- A aba Histórico de mudanças passou a ser a última aba da tela do plugin

## 2026-11-09
- Reenviar um disparo agora abre uma tela com as variáveis do template: o valor do primeiro envio e, num campo que você pode corrigir, o valor de hoje do contato. Assim uma variável que foi mapeada depois da falha entra no reenvio
- A tela avisa qual variável está sem origem no mapeamento e qual está sem valor para o contato, antes de enviar
- Para SMS e HSM, a tela mostra a mensagem que será enviada e ela muda enquanto você digita; uma variável vazia aparece como {{1}}, {{2}}...
- No SMS, o texto da mensagem é montado de novo a partir do texto atual do template
- Os botões Reenviar e Cancelar ficam no rodapé da tela, como nos outros modais
- Todas as variáveis do template são obrigatórias no reenvio: o botão Reenviar fica desativado enquanto houver campo vazio, e o servidor também recusa o reenvio nesse caso
- A tela de Reenviar ficou 30% mais larga; o aviso de que todas as variáveis são obrigatórias é um alerta amarelo no topo da tela, acima da tabela, e uma variável sem origem no mapeamento mostra Não mapeada. Preencha.
- Um valor muito longo na coluna Enviado antes (1500 caracteres, por exemplo) não empurra mais o campo para fora da tela: o texto quebra em linhas e rola dentro da célula

## 2026-11-03
- Um contato que entrou na lista Não Contatar (DNC) no meio da campanha não derruba mais a campanha: o passo de Email, SMS ou HSM passa sem enviar e o motivo aparece no histórico do contato, em vez de o Mautic tentar de novo até desativar a campanha

## 2026-10-30
- Os templates de SMS e de HSM também têm o campo Cálculo nas variáveis de campo do contato e de Custom Object, com a mesma explicação e as mesmas regras do Email
- Nos formulários de SMS e de HSM, o texto que explica os placeholders numéricos ficou entre o título Texto do SMS (ou do HSM) e o campo, em fonte maior
- Novo modo de envio do Email por instância, em Configurações > Plugins > N8N Dispatch, aba Habilitar/Autenticar, campo Enviar o Email por: n8n (padrão) ou Mautic. Atualizar o plugin não muda o modo de nenhuma instância
- No modo Mautic o Email sai pelo mailer do próprio Mautic: respeita Não Contatar e bounce, usa o link de descadastro e o rastreio de abertura e de clique do Mautic. As campanhas, os templates e as variáveis continuam os mesmos; SMS e HSM seguem pelo n8n
- Nesse modo a tela Disparos e o card do contato mostram o que o Mautic sabe (na fila, enviado, aberto, clicou, falhou, bounce, descadastrou), com uma linha por tentativa, e o filtro de status usa o mesmo resultado
- Reenviar vale para o Email que o mailer do Mautic recusou: sai de novo como uma nova tentativa e o histórico guarda todas
- Se o SMTP não responde, cada contato espera no máximo 20 segundos e três falhas seguidas com o mesmo erro param o lote; o Mautic tenta o resto depois
- Um Email sem HTML e sem tema não é enviado nesse modo; os contatos esperam o Email ser corrigido
- A variável {{n8n_...}} também vale no assunto do Email: aparece na aba Variáveis N8N, precisa do prefixo n8n_ e do mapeamento, como no corpo

## 2026-10-29
- Na aba Variáveis N8N do Email, uma variável de campo do contato ou de campo de Custom Object ganha o campo Cálculo: o número digitado é somado ao campo no disparo (negativo subtrai)
- Em campo de data, o cálculo soma dias (no máximo 3650 dias para cada lado) e mantém a hora; a data sai no idioma do template
- Em campo número do contato e em campo int ou decimal de Custom Object, o cálculo soma o valor, sem limite, e mantém as casas do campo
- Só o campo decimal do Custom Object usa as casas do número digitado (2.3 ou 2,3); data, int e número usam só a parte inteira (15.5 vale 15)
- A explicação do cálculo aparece uma vez, no topo da aba, abaixo do texto sobre os placeholders; SMS e HSM não têm o campo

## 2026-10-28
- As listas de templates de SMS e HSM têm a coluna Status com o ícone de ativo e inativo, que abre ao passar o mouse; Ativar e Desativar é o primeiro item do menu da linha
- O badge de status abre dentro da coluna, sem empurrar as outras, e os nomes não quebram de linha
- A lista de templates de HSM tem a coluna Tipo, entre o Template HSM e o ID, com o nome do tipo (Texto ou Imagem Carrossel)
- Com o plugin ativo, a tela do contato oferece o Não Contatar de SMS (e de HSM, que segue o canal de SMS); os disparos já respeitavam essa lista
- Novo histórico de mudanças por dia (este arquivo), em uma aba própria do modal do plugin em Configurações > Plugins

## 2026-10-27
- O nome de uma ação de campanha sempre segue o template que ela dispara, e muda junto quando o template é renomeado
- Reenviar um disparo aceito pelo n8n limpa a marca de falha do Mautic
- A tela Disparos ordena pela data do disparo, do mais novo para o mais antigo
- O campo de data de reagendamento ficou legível nos temas escuros

## 2026-10-24
- Selo de status do n8n com a classe .n8ndispatch-badge e folha de estilo própria
- Um Email em uso por uma campanha não pode mais ser excluído
- Telas de template de SMS e HSM e fluxo de disparo compartilhados, com mais testes automáticos

## 2026-10-23
- Lista de templates HSM ganhou as colunas Router e Template HSM
- Listas de templates HSM e SMS: selo de status do n8n e Ativar/Desativar no menu da linha
- Selos de status sem ícone; no cartão da campanha a palavra abre ao lado do ícone, em maiúsculas
- Status poll: pausa configurável entre as chamadas ao n8n (vale também para o "Verificar agora" e o comando)
- O plugin se chama N8N Dispatch; o ícone do menu e do plugin é a marca do n8n
- Motivo da falha de um disparo recusado e resultado do disparo organizados em classes próprias

## 2026-10-22
- As variáveis de itens usam o SegmentItemResolver do plugin Custom Objects

## 2026-10-19
- Clique com o botão do meio no nome do template abre o modal de detalhes
- Rodapé do modal de detalhes com o visual de botões do Mautic

## 2026-10-17
- Tela Disparos: a coluna de status do passo mostra o modo no momento do disparo
- Tabela do Histórico do disparo segue o padrão de tabelas do Mautic
- O nome de um template de SMS ou HSM abre um modal de detalhes somente leitura, com abas Template e Campanhas, selo Ativo/Inativo e botões no rodapé
- Selos de status: fonte de 11px para 13px

## 2026-10-16
- Tela Disparos: a campanha aparece com o prefixo, "PREFIXO - Nome"

## 2026-10-12
- Ações de campanha recebem o nome da comunicação que disparam (ao salvar a campanha, mais um comando para as já existentes)

## 2026-10-09
- O disparo de HSM envia enro_academic_record
- Novo tipo de HSM: Image Carousel, com alerta único acima dos campos, só https e botão em cada card para abrir a imagem em nova aba

## 2026-10-07
- O cartão e o Preview da campanha mostram o nome do template que o evento dispara

## 2026-10-05
- Reenvio: a mensagem de callback pendente segue o padrão {reenvio: {por, em}}
- Reenvio: o modal de confirmação fica aberto e travado até o n8n responder
- Tela Disparos: guarda o tamanho de página escolhido

## 2026-10-04
- Cada entrada do disparo guarda só a resposta do n8n, em JSON
- O backfill reconstrói todo o Histórico
- Campo do token de autenticação é uma senha com olho para mostrar
- Status poll: "Última execução" e resultado do "Verificar agora" em blocos JSON

## 2026-10-03
- Histórico unificado do disparo, ligado ao log da campanha
- A nota de reenvio aparece em um bloco sob os selos de status
- Modal de detalhes dos Disparos mais largo
- Linhas da tabela mais escuras no tema claro

## 2026-10-02
- Variáveis de Custom Objects resolvem filtros de segmento combinados, e campos de data, vazios e multisseleção
- "Não está em" em multisseleção passa a ser negação
- Status poll: o resultado do callback de Email/SMS/HSM aparece na Timeline, com datas no idioma do sistema, bloco de mensagem e tabela de histórico recolhível
- Backfill dos disparos anteriores ao status poll
- Botão "Verificar agora" nas configurações do plugin
- Status poll consulta a fila inteira em lotes, com timeout e sem execuções sobrepostas; tamanho do lote e timeouts configuráveis
- Selo "test" mais escuro para o texto branco ser legível
- Logo do n8n como ícone do plugin
- Menu principal N8n Dispatch com o submenu Disparos
- Tela Disparos: tabela com data, link do template, do contato e da campanha, selo de callback, coluna de status do passo, menu de opções e modal de detalhes
- Tela Disparos: filtros por campanha, template, período e status do callback
- Reenviar um disparo com erro: chama o n8n de novo pelo listener do passo, grava de novo resposta, rastreio e callbacks, e uma tentativa recusada fica registrada
- A tela Disparos e o reenvio exigem Campanhas > Full

## 2026-10-01
- Variáveis de Email exigem o prefixo n8n_; aviso de variáveis sem mapeamento (ponto pulsante na aba, aviso após salvar) e bloqueio ao salvar um Email existente com variáveis sem mapeamento
- Email exige Nome e Endereço do remetente (tela e API), com aviso no formulário
- Templates de HSM e SMS exigem variáveis numéricas, e bloqueiam variáveis sem valor, com alerta ao vivo
- Correção: a checagem de mapeamento falhava em requisições de API sem customHtml
- Textos do plugin e motivos de falha do Histórico do contato traduzidos para pt_BR
- Horário de cancelamento e reagendamento no fuso do sistema

## 2026-09-30
- O seletor "Enviar via n8n (Email)" mostra só Emails publicados
- Títulos do canvas traduzidos e ícone do canal nos nós do canvas e do Preview
- Selo de status no Preview da campanha
- A aba de variáveis do Email atualiza ao fechar o builder
- Decimais de Custom Objects com no mínimo duas casas; datas e decimais seguem o idioma do template

## 2026-09-29
- Aba "Variáveis N8N" e aba "Campanhas" na edição do Email
- Edição dos templates de SMS e HSM dividida nas abas Template e Campanhas

## 2026-09-28
- Cartão da Timeline mostra o estado pendente/agendado
- Confirmação antes de cancelar um disparo agendado; registra quem cancelou ou reagendou, e quando

## 2026-09-24
- Telas de Templates de SMS e HSM completas, com Clonar e Excluir
- Correção: clonar um template de SMS não zerava o id
- Campo hsmTemplate (nome do template no WhatsApp) e hsmTemplateId na ação de campanha

## 2026-09-23
- Tela de Templates de SMS; a ação de campanha de SMS usa um template
- Variáveis de Custom Objects consideram todas as condições de segmento do objeto
- Template de SMS mostra as campanhas que o usam e não pode ser excluído em uso
- Campos ies_* do contato renomeados para inst_*

## 2026-09-21
- Nova ação de campanha "Enviar via n8n (SMS)" e "Enviar via n8n (HSM)", com histórico nativo
- Datas das variáveis no formato pt-BR
- Contatos na lista Não Contatar não recebem Email, SMS nem HSM
- README com instruções de instalação

## 2026-09-18
- Cabeçalho X-N8n-Dispatch-Action renomeado de template.sync para email.save
- A mensagem de erro real do n8n aparece no motivo da falha do evento
- Timeline do contato mostra o payload, o cartão visual, o "pausado", a resposta completa do n8n (também nas falhas) e o logSendEmailId
- Snapshot do HTML do template no disparo em produção
- Conformidade com Não Contatar e descadastro no disparo
- Rodapé de descadastro passa a ser gravado de verdade no banco do Mautic
- Pixel de abertura removido (as leituras nunca chegavam ao Mautic)
- Stat de Email enviado só em sucesso confirmado; falha registrada como "Email failed" na Timeline nativa
- Selo de status expande ao passar o mouse

## 2026-09-17
- modified_by_email no payload de sincronização
- Seletor de status (test / production / paused) na ação "Enviar via n8n (Email)", com selo no card do builder
- Status pausado pula o disparo; valores do status em inglês
- Correção: o seletor de status sempre mostrava "Test"

## 2026-09-16
- Primeiros testes automáticos (PHPUnit) dos resolvers de variáveis e da sincronização com o Mirror

## 2026-09-15
- Plugin N8n Dispatch: cada Email salvo é sincronizado com o Mirror por webhook
- Preheader injetado no HTML enviado ao Mirror e assunto no payload
- Ação de campanha "Enviar via n8n (Email)" com variáveis dinâmicas
- Variáveis vindas de Custom Objects e disparo real para o n8n
- Cabeçalho X-N8n-Dispatch-Action para identificar o tipo de chamada
