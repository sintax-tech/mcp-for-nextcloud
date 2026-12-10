<!--
SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Fixtures para capturas do cartão de plano

A partir de `mcp/`, rode `php scripts/build_assets.php` e sirva esse diretório em loopback com `php -S 127.0.0.1:8017 -t .`. Abra `/tests/fixtures/chat-plan/preview.html?example=text-edit&theme=light&locale=en` no servidor local. O iframe executa o HTML que vai no pacote e recebe os dados fictícios de `examples.json`.

| `example` | Cena |
| --- | --- |
| `text-edit` | Antes e depois de uma edição de texto, equipe afetada e cópia de segurança |
| `spreadsheet` | Células antes e depois, paginação e indicação de itens omitidos |
| `event` | Mudança de horário e sala, com convidados |
| `deletion` | Aviso de que a recuperação pela lixeira não é garantida |
| `receipt` | Recibo da alteração de texto com o local da cópia |

Use `theme=dark` para a aparência escura. Os valores de `locale` são `en`, `pt-BR`, `es` e `de`. Eles localizam o cartão. As frases de exemplo do corpo são fornecidas em inglês.
