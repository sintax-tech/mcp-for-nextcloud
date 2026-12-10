<div align="center">

# MCP for Cloud

**App nativo do Nextcloud que transforma o seu Nextcloud em um servidor MCP.**
Deixe o Claude e outros clientes MCP trabalharem com seus arquivos, notas, calendários, contatos, tarefas, Deck, Talk, Mail, Tables, Forms, Polls e Collectives. Cada usuário usa as próprias permissões, e nada sai do servidor sem liberação do admin.

[![Tests](https://github.com/sintax-tech/mcp-for-nextcloud/actions/workflows/tests.yml/badge.svg)](https://github.com/sintax-tech/mcp-for-nextcloud/actions/workflows/tests.yml)
[![Nextcloud 34–35](https://img.shields.io/badge/Nextcloud-34--35-0082c9?logo=nextcloud&logoColor=white)](https://nextcloud.com)
[![App Store do Nextcloud](https://img.shields.io/badge/App%20Store-mcp-0082c9?logo=nextcloud&logoColor=white)](https://apps.nextcloud.com/apps/mcp)
[![PHP 8.2+](https://img.shields.io/badge/PHP-8.2%2B-777bb4?logo=php&logoColor=white)](https://www.php.net)
[![MCP](https://img.shields.io/badge/MCP-2025--06--18%20%7C%202026--07--28-111)](https://modelcontextprotocol.io)
[![Licença: AGPL-3.0](https://img.shields.io/badge/Licen%C3%A7a-AGPL--3.0-blue)](#licença)
[![XERJ Corpus Hub contributor](https://hub.xerj.org/contributors/jhowjaw/badge.svg)](https://hub.xerj.org/contributors/jhowjaw)

[English](README.md) · Português (Brasil) · [Deutsch](README.de.md) · [Español](README.es.md)

</div>

---

## Índice

- [Novidades da 1.6.0](#novidades-da-160) · [Por quê](#por-quê) · [Funcionalidades](#funcionalidades)
- [Requisitos](#requisitos) · [Instalação](#instalação) · [Conectando um cliente](#conectando-um-cliente)
- [Segurança](#segurança) · [Desenvolvimento](#desenvolvimento)
- [Histórico de versões](#histórico-de-versões) · [Licença](#licença) · [Créditos](#créditos)

## ✨ Novidades da 1.6.0

- **Arquivos:** `files_hash` retorna MD5 e SHA-256, a leitura cobre texto de ODS, XLSX e PPTX, e anexos do chat podem ser salvos como arquivos.
- **Edição de Office:** substituir texto em DOCX/PPTX e definir células em XLSX dentro do Nextcloud com `files_replace`.
- **Tarefas:** lembretes relativos ao vencimento ou início, ou a um horário fixo.
- **Calendário:** convidar pessoas sem conta por e-mail (`calendar.external_guests`).
- **Deck:** clonar um cartão e ler a cor do cartão.
- **Mail e notificações:** enviar uma notificação para si mesmo; listar, pesquisar e definir etiquetas de Mail.
- **Permissões:** nova estrutura de níveis para Arquivos, Calendário e Mail com migração única e aviso de revisão do administrador.

[Mudanças completas](CHANGELOG.md) · Versões anteriores: [Histórico](HISTORY.pt-BR.md)

## 🎯 Por quê

Assistentes de IA rendem mais quando alcançam as ferramentas que o time já usa. Ligar esses assistentes ao Nextcloud costuma exigir scripts com senha compartilhada, tokens amplos ou dados copiados para fora. O **MCP for Cloud** roda **dentro** do seu Nextcloud:

- **Uma URL por instância.** `https://cloud.example.com/apps/mcp/`. Sem subdomínio, sem serviço extra, sem Node/Docker/AppAPI.
- **Login pelo Nextcloud.** Clientes como o claude.ai usam OAuth ("Entrar agora"): a pessoa faz login no próprio Nextcloud e clica em **Permitir**. Senha de app (HTTP Basic) continua valendo para outros clientes.
- **O admin no controle.** Liga e desliga o serviço, define quem pode conectar, mantém uma **matriz usuário × permissão** e permite **liberações por grupo nativo do Nextcloud**. Leitura vem ligada para usuários autorizados. Escrever, mover, excluir, transferir, restaurar e compartilhar ficam **desligados até o admin liberar**, e compartilhar um arquivo e criar um link público são duas permissões separadas. Grupos apenas concedem permissões; ajustes individuais por usuário (`Permitir` ou `Negar`) sempre prevalecem.
- **As permissões do Nextcloud sempre valem.** O app nunca amplia o que o usuário já pode fazer no Nextcloud. Uma restrição opcional por recurso permite ao administrador restringir o acesso MCP de um usuário a pastas, calendários e listas de tarefas específicos, editada na própria página de admin.
- **Exclusão de arquivos sensíveis do acesso MCP por etiqueta.** O administrador pode escolher etiquetas de sistema (preferencialmente restritas ou invisíveis) para deixar arquivos e pastas completamente invisíveis às ferramentas e aos recursos deste conector MCP, incluindo tudo o que estiver dentro de uma pasta etiquetada (as ferramentas do log do servidor, apenas com "Esconder o texto das mensagens do log" ligada). Enquanto houver etiqueta de exclusão configurada, compartilhar pasta, criar link público de pasta, copiar pasta e mover pasta para outro diretório são recusados no MCP para impedir a exposição indireta de um descendente oculto. Em caso de dúvida, oculta: se a consulta da etiqueta falhar, o item continua oculto. Os backups feitos pelo app recebem a etiqueta antes de receber qualquer conteúdo.

## 🧰 Funcionalidades

| Módulo | Leitura | Escrita (cada uma precisa de uma concessão do administrador) |
|---|---|---|
| **Arquivos** | listar, pesquisar (nome/conteúdo/etiquetas/data), pré-visualizações, ler texto (TXT/MD, PDF, DOCX, ODT, ODS, XLSX, PPTX), versões, etiquetas, comentários, favoritos | editar texto, organizar pastas, compartilhar e links públicos, excluir (opt-in separado), restaurar versões, edição de Office, hash, salvar anexos do chat |
| **Notas** | listar, ler, pesquisar | criar, editar, mover, excluir |
| **Calendário** | listar calendários e eventos (recorrências, fusos horários, assinaturas) | criar, editar, mover, excluir, transferir, convidados externos — cada uma devolve um plano primeiro |
| **Contatos** | listar cadernos de endereços, pesquisar, ler contatos | criar, editar, excluir (com backup verificado) |
| **Tarefas** | listar listas de tarefas e tarefas VTODO | criar, editar, concluir, excluir, lembretes |
| **Deck** | quadros, colunas, cartões, etiquetas, arquivos associados, acompanhamento | criar, editar, mover, excluir cartões, gerenciar e clonar etiquetas, criar quadros e listas |
| **Log do servidor** | listar e resumir `nextcloud.log` (concedido pelo administrador, mascarado) | — (somente leitura) |
| **Talk** | conversas e mensagens | responder, mensagem direta, compartilhar ou citar um arquivo, criar uma conversa — plano + confirmação |
| **Tables** (opcional) | tabelas, visualizações, colunas, linhas autorizadas | editar linhas, esquema, compartilhar ou revogar acesso |
| **Forms** (opcional) | estrutura, links, respostas autorizadas | criar formulários, editar perguntas e opções pontualmente |
| **Polls** (opcional) | enquetes, opções, votos, resultados, links | criar, configurar, opções, compartilhar, convidar |
| **Coletivos** (opcional) | listar, ler e pesquisar páginas, listar membros | criar, editar, mover páginas, criar um coletivo, gerenciar membros |
| **Mail** (opcional) | contas, pastas, mensagens, conversas, texto de anexos | marcadores, mover, rascunhos (incl. HTML), enviar, salvar anexos, etiquetas — plano + confirmação |
| **Atividade** (opt-in) | seu próprio feed de atividade | — (somente leitura) |
| **Notificações** (opt-in) | suas próprias notificações | dispensar, enviar uma notificação para si mesmo |
| **Disponibilidade** (opt-in) | livre/ocupado e horários sugeridos, sua própria ausência | definir sua própria ausência |
| **Status de usuário** (opt-in) | seu próprio status | definir seu próprio status |
| **Rotinas** (opt-in) | dossier somente leitura de uma reunião | criar uma sala do Talk, pauta, evento e cartão do Deck |

Além disso:

- **Confirmação antes de cada escrita:** uma ferramenta que altera dados só executa com `confirm: true`; sem ele, o servidor devolve o plano e não altera nada. Nenhum estado de aprovação fica salvo no servidor.
- **Recursos MCP** (`mcp://guide`, `nc://files/{path}`, `nc://notes/{id}`), filtrados pelas permissões do usuário e com falha fechada.
- **`mcp_guide`:** o modelo pode perguntar ao servidor o que cada ferramenta faz, seus parâmetros, limites e confirmações; títulos de ferramentas descritivos e anotações MCP no cliente.
- **Confirmações de segurança** para recursos de outras pessoas (`confirm_shared: true`); ferramentas de apps desativados ficam ocultas.
- **IU localizada** (inglês, português do Brasil, espanhol, alemão); as duas eras do protocolo MCP em um único endpoint.

[Referência completa de funcionalidades, modelo de permissões e detalhes de segurança](docs/pt-BR/features.md)

## ✅ Requisitos

- Nextcloud **34 e 35** são suportados na 1.6.0. O app ainda instala no **32 a 35** (o `info.xml` não mudou) e mantém o código existente para 32/33, mas nada novo visa o 32 ou o 33 e o CI testa só 34 e 35; as menções a 32/33 em outras seções descrevem esse código existente. Os testes de contrato de API conferem o primeiro build do 34 e do 35, com o Deck e o Talk correspondentes, até Deck 1.19 e Talk 25 no 35
- PHP **8.2+** com `zip`, `mbstring` e `dom`
- Apps opcionais, só para as próprias ferramentas (ocultas enquanto o app estiver desativado): Notes, Calendar, Contacts, Deck, Talk (`spreed`), Versões (`files_versions`, obrigatório para editar), Arquivos excluídos (`files_trashbin`, obrigatório para excluir)
- Deck e Talk são opcionais: as ferramentas deles só aparecem com o app ativo numa versão suportada; uma versão anterior conta como desativada, as ferramentas dela ficam ocultas e a página de administração diz qual versão as traz de volta
- Pisos das integrações opcionais: Mail **5.0.0** (texto de anexos **5.10.11**), Tables **1.0.0**, Forms **5.3.0**, Polls **8.6.3**, Collectives **4.4.0** (NC34), **4.5.0** (NC35), abaixo de **4.8.0**; criar coletivos e gerenciar membros exigem o Times (Circles) da mesma versão. O app deve estar ativo para o ator; APIs incompatíveis/indisponíveis recusam acesso. Pins e limites por tool no [README técnico](mcp/README.pt-BR.md).

## 📦 Instalação

**Pela App Store (recomendado).** Como administrador, abra *Apps*, busque **MCP for Cloud** e clique em **Baixar e ativar**. Pelo terminal, o equivalente é `sudo -u www-data php /var/www/nextcloud/occ app:install mcp`. O pacote da loja é assinado, e as atualizações chegam pelo atualizador normal de apps do Nextcloud.

**Build manual (alternativa, para desenvolvimento).**

1. **Gere o pacote** em qualquer máquina com PHP e Composer:

   ```bash
   cd mcp
   ./scripts/package.sh          # gera build/mcp-<versão>.tar.gz
   ```

   O script empacota só arquivos de produção e confere o arquivo final: metadados do macOS (`._*`), pastas extras na raiz e assets faltando.

2. **Copie e habilite no servidor:**

   ```bash
   scp build/mcp-<versão>.tar.gz usuario@servidor:/tmp/
   ssh usuario@servidor
   sudo tar -xzf /tmp/mcp-<versão>.tar.gz -C /var/www/nextcloud/apps/
   sudo chown -R www-data:www-data /var/www/nextcloud/apps/mcp
   sudo -u www-data php /var/www/nextcloud/occ app:enable mcp
   ```

   Ajuste os caminhos e o usuário do servidor web ao seu ambiente. Com Docker, rode o `occ` dentro do container.

Depois, **configure** em *Configurações de administração → MCP for Cloud* (o app tem entrada própria, com ícone, no menu de configurações): ligue o serviço, marque quem pode conectar (individualmente ou por grupo nativo do Nextcloud), libere as permissões de escrita necessárias e selecione as etiquetas de sistema que excluem arquivos sensíveis do acesso MCP (restringir usuários a pastas, calendários e listas de tarefas específicos está descrito em [Restrição por recurso](#restrição-por-recurso)). A página tem cinco abas, cada uma com endereço próprio: **Visão geral** (endpoint para copiar, serviço, versão do app, usuários habilitados/conectados, conexões ativas e o limite de envio do checkout editável em MiB, ao lado do teto `post_max_size` do PHP), **Acesso e permissões** (a matriz de **Permissões** — com busca, grupo, filtros "quem pode conectar / conectados" e por aplicativo, coluna de nomes fixa, um nível por módulo em cada célula (Nenhum, Ler, Editar, Total, com uma visão Operações), só as exceções reais marcadas, um menu de ações por linha, uma barra de seleção que altera várias pessoas depois de uma confirmação que conta quem muda, "Desfazer" por 10 segundos, e paginação em cima e embaixo — e o editor de **Permissões de grupo** para conceder *Pode conectar* e operações por módulo a grupos nativos do Nextcloud com prévia antes de salvar; com a redefinição de overrides individuais para a herança dos grupos (prévia, desfazer) e um **Inspetor de acesso**, veja [Overrides individuais, redefinição e o inspetor de acesso](#overrides-individuais-redefinição-e-o-inspetor-de-acesso); e o editor de **Restrição por recurso**, com a restrição de um usuário a pastas, calendários e listas de tarefas, veja [Restrição por recurso](#restrição-por-recurso)), **Clientes e conexões** (clientes OAuth e conexões ativas), **Proteção de dados** (**Excluídos do acesso MCP**, as etiquetas de sistema que excluem arquivos) e **Avançado** (**Log do servidor**: os grupos cujos membros podem lê-lo, além dos administradores, **Privacidade do log**: o interruptor que esconde o texto das mensagens do log enquanto houver arquivos excluídos por etiquetas, e **OCR**).

Os grupos com acesso ao log do servidor, as concessões por grupo, as revisões de política e os escopos por recurso ficam nas tabelas versionadas do próprio app, criadas automaticamente pelas migrações nativas sem nenhum comando no terminal. Os grupos do log que já estavam no appconfig são importados na primeira leitura. As APIs de admin devolvem `version`/`revision` no GET e exigem o campo na gravação; gravações desatualizadas recebem 409 sem sobrescrever alterações concorrentes.

## 🔌 Conectando um cliente

Todos os clientes falam com a mesma URL, `https://cloud.example.com/apps/mcp/`, e se autenticam como quem está usando, com as permissões dessa pessoa. Só a etapa de autenticação muda:

| Cliente | Autenticação | O que o administrador precisa fazer antes |
|---|---|---|
| **Claude** — claude.ai, Claude Desktop, Cowork, Claude Code | **Entrar agora** (OAuth), identidade publicada do Claude (CIMD) | Nada: o `claude.ai` é permitido por padrão |
| **ChatGPT** | **Entrar agora** (OAuth), identidade publicada da OpenAI (CIMD) | Nada: o `chatgpt.com` é permitido por padrão |
| **Gemini CLI** | OAuth com o cliente nativo embutido no app | Ligar **Permitir programas locais** e copiar o `client_id` |
| **Harness auto-hospedado** que aceita um `client_id` e retorna ao próprio domínio | OAuth com um cliente auto-hospedado que o administrador adiciona | **Adicionar cliente** em *Clientes auto-hospedados*: dar um nome, listar o redirect URI do harness e copiar o `client_id` dele |
| **Qualquer outro cliente MCP** | Senha de app (HTTP Basic) | Nada |

### Claude (claude.ai, Claude Desktop, Cowork e Claude Code)

1. *Configurações → Conectores → Adicionar conector personalizado*.
2. URL: `https://cloud.example.com/apps/mcp/`.
3. Autenticação: **Entrar agora** (OAuth). Cliente: **identidade publicada do Claude** (CIMD). Não precisa de cabeçalho.
4. **Vincular**: o seu Nextcloud abre, você faz login e clica em **Permitir**.

O `claude.ai` já está na lista de hosts de clientes permitidos, então nada precisa ser mudado no servidor. Se um administrador restringiu essa lista, o Claude é recusado com `invalid_client` antes mesmo de a tela de login abrir: peça para ele recolocar o `claude.ai` em *Configurações de administração → MCP for Cloud → Clientes OAuth → Hosts de clientes permitidos*.

### ChatGPT

1. No ChatGPT, adicione um novo conector para servidor MCP e cole `https://cloud.example.com/apps/mcp/` como URL.
2. Autenticação: **Sign in** (OAuth). O ChatGPT se identifica com o documento de identidade de cliente publicado em `chatgpt.com`; o app baixa esse documento para descobrir os redirect URIs registrados. Não precisa de cabeçalho nem de senha de app.
3. **Conectar**: o seu Nextcloud abre, você faz login e clica em **Permitir**.

O `chatgpt.com` é permitido por padrão, então uma instalação nunca configurada já aceita o ChatGPT. Se um administrador restringiu a lista para outros hosts, o ChatGPT é recusado com `invalid_client` antes da tela de login — peça para ele recolocar o `chatgpt.com` em *Configurações de administração → MCP for Cloud → Clientes OAuth → Hosts de clientes permitidos*.

### Gemini CLI

Dois passos, um do administrador e um do usuário, sem nenhum passo no terminal do servidor.

**Administrador** — *Configurações de administração → MCP for Cloud → Clientes OAuth*:

1. Marque **Permitir programas locais (cliente nativo)**. Por padrão está desligado.
2. A seção passa a mostrar o `client_id` para copiar — `nextcloud-mcp-native` — e os redirect URIs aceitos.

**Usuário** — crie ou edite `~/.gemini/settings.json` na sua própria máquina:

```json
{
  "mcpServers": {
    "nextcloud": {
      "url": "https://cloud.example.com/apps/mcp/",
      "oauth": {
        "clientId": "nextcloud-mcp-native"
      }
    }
  }
}
```

3. No Gemini CLI, rode `/mcp auth` (ou `/mcp auth nextcloud`).
4. O seu Nextcloud abre no navegador: faça login e clique em **Permitir**. O Gemini CLI está ouvindo numa porta livre escolhida por ele mesmo, então o navegador retorna para `http://localhost:<porta>/oauth/callback`. O app aceita `http://localhost/oauth/callback`, `http://127.0.0.1/oauth/callback` e `http://[::1]/oauth/callback`, e ignora a porta para endereços loopback (RFC 8252 7.3), então a porta aleatória ainda casa.

Por que um cliente embutido: o Gemini CLI não publica documento de identidade de cliente, então o app traz um cliente público fixo para programas locais. O id é o mesmo para todo mundo na instância, e isso é seguro porque ele não concede nada sozinho — o login, a elegibilidade, a conexão pessoal, as liberações do administrador, a tela de consentimento e o PKCE continuam valendo. Desligar a opção também impede o cliente de trocar um código de autorização e de renovar token.

### Harnesses auto-hospedados (redirect URI personalizado)

Para um harness MCP que você mesmo roda (no seu próprio domínio), que suporta OAuth e deixa digitar um `client_id`, mas não publica documento de identidade de cliente. Um harness que publica esse documento só precisa ter o host incluído em **Hosts de clientes permitidos**.

**Administrador** — *Configurações de administração → MCP for Cloud → Clientes OAuth*:

1. Em **Clientes auto-hospedados (URIs de redirecionamento personalizadas)**, clique em **Adicionar cliente**. Por padrão não há nenhum, e nenhum é aceito até que um seja adicionado.
2. Dê um **Nome**, por exemplo `QwenPaw`. As pessoas veem esse nome na tela de consentimento ("Permitir que QwenPaw acesse o MCP com a sua conta?") e nas conexões delas. Ele deve ser único e ter no máximo 64 caracteres.
3. Em **URIs de redirecionamento aceitas**, informe a URL de callback do harness, uma por linha, exatamente como o harness envia (por exemplo `https://harness.example.com/oauth/callback`), e clique em **Salvar**. Cada uma deve ser um URI `https` absoluto, sem nome de usuário, `*` ou `#fragmento`, de até 2000 bytes; `http` simples só é aceito para endereços loopback (`127.0.0.1`, `localhost`, `[::1]`). De 1 a 20.
4. Copie o `client_id` exibido depois de salvar, por exemplo `nextcloud-mcp-custom-3f9c2a7b1d04`. Cada cliente recebe um id aleatório próprio, que não muda quando ele é renomeado.

Adicione um cliente por harness: cada um tem nome, redirect URIs, opção **Ativado** e `client_id` próprios, então um pode ser desligado ou excluído sem mexer nos outros. No máximo 20 clientes.

**No harness**: adicione um servidor MCP com a URL `https://cloud.example.com/apps/mcp/`, escolha OAuth e informe como client id o `client_id` copiado, sem client secret (é um cliente público com PKCE). Ao conectar, o seu Nextcloud abre: faça login e clique em **Permitir**; a tela de consentimento mostra o nome do cliente, diz que ele foi adicionado pela administração e mostra o host para onde vai retornar.

O redirect URI precisa casar caractere por caractere com um dos URIs daquele cliente — outro caminho, query, **porta** (também em `127.0.0.1`, `localhost` e `[::1]`: cadastre `http://127.0.0.1:8080/cb` e só a porta 8080 retorna) ou barra final, ou o URI de outro cliente, é recusado antes da tela de login. Desmarcar **Ativado**, excluir o cliente ou remover um dos URIs dele revoga todas as conexões, códigos e tokens de renovação desse cliente, e só dele (os outros clientes das mesmas pessoas continuam conectados): a alteração e a exclusão são um passo único, tudo ou nada, então, se o servidor não conseguir excluir, a alteração também não é salva. Uma tela de consentimento que já estava aberta, uma troca de código ou uma renovação que começou antes da alteração nunca é concluída depois dela, e um cliente ativado de novo, ou um URI adicionado de volta, não traz de volta uma conexão antiga nem uma tela de consentimento antiga: conecte de novo. Renomear, adicionar um URI ou ativar não desconecta ninguém. Um salvamento feito de uma tela desatualizada (outra janela ou outro administrador salvou antes) é recusado e a tela recarrega, então ele nunca reativa um cliente nem recoloca um URI removido. O `client_id` não concede nada sozinho: o login, a elegibilidade, a conexão pessoal, as liberações do administrador, o consentimento e o PKCE continuam valendo.

### Administradores: Clientes OAuth

*Configurações de administração → MCP for Cloud → Clientes OAuth* decide quais clientes podem conectar, sem nenhum passo no terminal:

- **Hosts de clientes permitidos** — os hosts cujo documento de identidade de cliente publicado o app aceita baixar, separados por vírgula; `claude.ai` e `chatgpt.com` por padrão. Só nome de host exato: sem `https://`, sem porta, sem caminho, sem `*`, e é preciso deixar pelo menos um. O host é o que está na URL que o cliente usa como `client_id`. Salvar substitui a lista inteira. Remover um host revoga as conexões existentes, as páginas de consentimento pendentes, os códigos de autorização e os tokens de acesso e renovação desse host. Recolocá-lo exige uma nova autorização; credenciais antigas continuam revogadas.
- **Permitir programas locais (cliente nativo)** — liga o cliente `nextcloud-mcp-native` descrito acima e mostra o `client_id` e os redirect URIs aceitos para copiar.
- **Clientes auto-hospedados (URIs de redirecionamento personalizadas)** — os clientes descritos acima, cada um com nome, opção **Ativado**, `client_id` e os redirect URIs exatos para onde pode retornar, porta incluída.

Como os três tipos de cliente diferem: um cliente que publica documento de identidade (Claude, ChatGPT) precisa ter o host em **Hosts de clientes permitidos**; o **cliente nativo** (Gemini CLI e outros programas locais) é um cliente fixo que só pode retornar para `http://localhost`, `http://127.0.0.1` ou `http://[::1]` em `/oauth/callback` e pode escolher a porta, porque não tem como saber de antemão (RFC 8252 7.3); um **cliente auto-hospedado** só retorna para os URIs exatos que o administrador cadastrou para ele e nunca tem a exceção de porta livre. App passwords (HTTP Basic) são independentes de qualquer cliente OAuth: excluir um cliente não as revoga, e elas se revogam em *Configurações pessoais → Segurança*.

Esses controles são exclusivos de administrador, têm proteção CSRF e avisam quando uma gravação é recusada. Uma configuração que você mesmo gravou não é sobrescrita pelos padrões: um valor de `oauth_client_hosts` salvo antes da 0.8.0 continua valendo como está.

### Outros clientes MCP (senha de app)

Crie uma senha de app em *Configurações pessoais → Segurança* e ative a conexão em *Configurações pessoais → MCP for Cloud*. Depois configure o cliente com a URL acima e autenticação HTTP Basic (`usuario:senha-de-app`). Teste rápido:

```bash
curl -u 'alice:SENHA-DE-APP' \
  -H 'Content-Type: application/json' -H 'Accept: application/json, text/event-stream' \
  -d '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"curl","version":"0"}}}' \
  https://cloud.example.com/apps/mcp/
```

### Revogando acesso

- **Usuário**: *Configurações pessoais → MCP for Cloud → Desconectar* bloqueia a próxima requisição e revoga os tokens OAuth. A mesma página lista os próprios clientes OAuth (cliente, conectado em, expira em) com **Revogar** em cada um. Senhas de app se revogam em *Segurança*.
- **Admin**: remova a permissão de conectar (individualmente ou removendo a permissão do grupo / participação no grupo) ou desligue o serviço. Vale a partir da próxima requisição. *Configurações de administração → MCP for Cloud → Conexões ativas* lista toda conexão OAuth (usuário, cliente, conectado em, expira em) e revoga uma, ou todas de um usuário, na hora; o usuário pode entrar de novo enquanto tiver permissão para conectar.

## 🔒 Segurança

- **Entre com sua própria conta do Nextcloud** (OAuth para claude.ai e similares, senhas de app para outros clientes) — sem senhas compartilhadas nem tokens amplos; nada sai do seu servidor que o administrador não tenha permitido.
- **O administrador tem o controle:** chave do serviço, elegibilidade por usuário, matriz usuário × permissão e concessões por grupo; cada escrita fica desligada até ser concedida e os desvios individuais sempre prevalecem.
- **As ACLs do Nextcloud sempre se aplicam;** um escopo por recurso opcional pode restringir o acesso, e as exclusões por etiqueta do sistema ocultam arquivos sensíveis por completo (falha fechada).
- **Nada é escrito sem a sua confirmação explícita** (`confirm: true`); o servidor não guarda estado de aprovação, tokens nem registros.

[Modelo de segurança, garantias, limites e exclusões na referência de funcionalidades](docs/pt-BR/features.md#security)

## 🛠️ Desenvolvimento

Leia o [guia de contribuição](CONTRIBUTING.pt-BR.md) (também em [English](CONTRIBUTING.md), [Deutsch](CONTRIBUTING.de.md), [Español](CONTRIBUTING.es.md)) antes de propor uma mudança substantial. Início rápido: `cd mcp && composer install`. Documentação para desenvolvedores: [docs/en/README.md](docs/en/README.md).

## 📜 Histórico de versões

Veja o [`CHANGELOG.md`](CHANGELOG.md) (em inglês).

## ⚖️ Licença

AGPL-3.0-or-later, com o termo adicional de atribuição da seção 7(b) no [NOTICE](NOTICE). O texto integral da licença está em [LICENSES/AGPL-3.0-or-later.txt](LICENSES/AGPL-3.0-or-later.txt). Preserve o crédito à Sintax na administração, na documentação e nos avisos de autoria ao redistribuir ou oferecer versões modificadas pela rede.

## 🙌 Créditos

O pacote inclui Smalot PdfParser, Symfony Polyfill Mbstring e o autoloader do Composer. Consulte versões, licenças, autoria e dependências de desenvolvimento em [THIRD-PARTY-NOTICES.md](mcp/THIRD-PARTY-NOTICES.md).

**Contribuidores:**

- @Beluluz (rascunhos de e-mail HTML, [#30](https://github.com/sintax-tech/mcp-for-nextcloud/issues/30))
- @cfriedrichh (salvar anexos de e-mail em Arquivos, [#36](https://github.com/sintax-tech/mcp-for-nextcloud/issues/36))
- @johkoenig (limite de leitura de arquivos, agora configurável, [#33](https://github.com/sintax-tech/mcp-for-nextcloud/pull/33); moves de pastas de equipe, ícones do servidor e orientação de sincronização de Mail, [#46](https://github.com/sintax-tech/mcp-for-nextcloud/pull/46), [#51](https://github.com/sintax-tech/mcp-for-nextcloud/pull/51), [#54](https://github.com/sintax-tech/mcp-for-nextcloud/pull/54), [#60](https://github.com/sintax-tech/mcp-for-nextcloud/pull/60); changelog no gerenciador de apps, [#32](https://github.com/sintax-tech/mcp-for-nextcloud/issues/32))
- @marcjoancr (proposta de arquitetura de módulos por capacidade, [#14](https://github.com/sintax-tech/mcp-for-nextcloud/pull/14))
- @matt-ek (tradução para alemão, [#10](https://github.com/sintax-tech/mcp-for-nextcloud/issues/10); auditoria de tags ocultas, [#4](https://github.com/sintax-tech/mcp-for-nextcloud/issues/4))
- @michael-heuer (extração de texto ODS, [#79](https://github.com/sintax-tech/mcp-for-nextcloud/pull/79))
- @mturgeonferland (subtarefas nas ferramentas de Tarefas, [#18](https://github.com/sintax-tech/mcp-for-nextcloud/pull/18); base de código para o status de tarefas, [#29](https://github.com/sintax-tech/mcp-for-nextcloud/pull/29))
- @NightDragon1 (verificação de visibilidade da raiz, [#5](https://github.com/sintax-tech/mcp-for-nextcloud/pull/5))
- @nkboedecker (calendários assinados, [#51](https://github.com/sintax-tech/mcp-for-nextcloud/pull/51))
- @Roman991 (gerenciamento de etiquetas do Deck, [#37](https://github.com/sintax-tech/mcp-for-nextcloud/pull/37))
- @Zegorax (clientes OAuth registrados pelo administrador, [#8](https://github.com/sintax-tech/mcp-for-nextcloud/pull/8))

## Sobre a Sintax

Desenvolvido e mantido pela [Sintax](https://sintax.tech).

- Site: https://sintax.tech
- GitHub: https://github.com/sintax-tech
- Contato: contato@sintax.tech
- Outros apps da Sintax para Nextcloud: [MCP for Cloud](https://apps.nextcloud.com/apps/mcp) · [Audiolog](https://apps.nextcloud.com/apps/audiolog)
