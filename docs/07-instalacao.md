---
id: instalacao
titulo: Instalação
grupo: Instalação
---

## 24. Requisitos {#requisitos}

- Mautic 5.
- PHP 8.1 ou mais novo.
- O plugin **Custom Objects** instalado e ativo (usado nas variáveis de Custom Object).
- Uma instância do n8n com um webhook que aceite o payload do plugin.
- O cron do Mautic rodando. Sem ele, as rotinas do plugin não andam.

:::aviso
A pasta do plugin precisa se chamar exatamente `N8nDispatchBundle`. Com outro nome, o Mautic não encontra o plugin.
:::

## 25. Instalar {#instalar}

1. Baixe o código do repositório `https://github.com/WellingtonFonseca/n8n-dispatch-bundle` (`git clone` ou o zip).
2. Coloque o conteúdo na pasta de plugins do Mautic:

:::codigo Pasta do plugin | curl
git clone https://github.com/WellingtonFonseca/n8n-dispatch-bundle.git \
  /var/www/mautic/docroot/plugins/N8nDispatchBundle
:::

3. Ajuste o dono dos arquivos para o usuário do servidor web (por exemplo `www-data`).
4. Limpe o cache:

:::codigo Limpar o cache | curl
php bin/console cache:clear
:::

5. Instale o plugin:

:::codigo Instalar | curl
php bin/console mautic:plugins:install
:::

Esse comando também cria as tabelas do plugin. Não há dependências extras para instalar com o Composer.

:::aviso
Sem o `cache:clear`, o plugin não aparece. O Mautic não mostra erro.
:::

## 26. Ativar e configurar {#configurar}

1. Abra **Configurações > Plugins**.
2. Clique em **N8N Dispatch**.
3. Preencha **webhook_url**: o webhook do n8n que recebe as chamadas.
4. Preencha **webhook_token**: ele vai em todas as chamadas, no cabeçalho `X-N8n-Dispatch-Token`.
5. Marque o plugin como **Publicado**.

- Desativado, o plugin não faz nada: nem sincroniza, nem dispara.
- Depois de ativar, o menu **N8N Dispatch** aparece na barra lateral.

## 27. Cron e worker {#cron}

- O Mautic precisa do cron ligado (`mautic:segments:update`, `mautic:campaigns:trigger` e os demais do dia a dia).
- Com o Mautic em vários containers ou servidores, o código do plugin deve estar em todos: web, cron e worker.
- O plugin traz rotinas próprias, como o reenvio do Mirror e a checagem de status. Elas rodam sozinhas com o cron do Mautic.
- Exceção: o `n8ndispatch:infobip:recover` (recupera a Entrega dos SMS Infobip) não se agenda. Com SMS por Infobip, crie uma linha de cron por hora, por exemplo: `0 * * * * php bin/console n8ndispatch:infobip:recover`.

## 28. Atualizar {#atualizar}

1. Troque o código da pasta `N8nDispatchBundle` pela versão nova (`git pull` ou novo zip).
2. Limpe o cache: `php bin/console cache:clear`.
3. Rode de novo: `php bin/console mautic:plugins:install`. Ele atualiza as tabelas.

## 29. Desinstalar {#desinstalar}

1. Desative o plugin em **Configurações > Plugins**.
2. Apague a pasta `N8nDispatchBundle`.
3. Limpe o cache: `php bin/console cache:clear`.

As tabelas `n8n_dispatch_sms_templates` e `n8n_dispatch_hsm_templates` não são apagadas. Apague-as à mão, se quiser.

## 30. Exemplo com Docker {#docker}

Opcional. Se o Mautic roda em Docker, monte a pasta do plugin nos containers web, cron e worker:

:::codigo docker-compose.yml | curl
volumes:
  - ./n8n-dispatch-bundle:/var/www/html/docroot/plugins/N8nDispatchBundle
:::

- Rode o `cache:clear` dentro do container web.
- Se o container for recriado (não só reiniciado), rode o `cache:clear` de novo.
