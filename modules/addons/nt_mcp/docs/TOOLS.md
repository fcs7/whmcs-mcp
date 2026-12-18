# Catálogo de Tools — NT MCP (94 tools)

> Atualizado em 2026-09-18. Fonte de verdade: atributos `#[McpTool(...)]` em
> `src/Tools/*.php`; gates LocalAPI em `src/Whmcs/LocalApiClient.php`, gates das
> `whmcs_chip_*` em `src/Whmcs/ChipGuard.php` (acesso via `ChipBridge.php`) e gates das
> `whmcs_translation_*` em `src/Translation/TranslationGuard.php` (acesso via
> `EmailTemplateRepository.php`).
> Contagem verificada: `grep -oh "name: '[a-z_0-9]*'" src/Tools/*.php | sort -u | wc -l` = **94**.

Este documento lista **todas as 94 tools** uma a uma, com o comando WHMCS que
cada uma invoca (ou a integração direta usada por CRM e NT Chips), a classe do gate de segurança (WO-2),
se está **ligada por padrão**, e o **nível de risco** — para avaliar a necessidade de cada
tool e decidir cortes.

---

## Modelo de segurança (gate WO-2)

Cada comando WHMCS é classificado em `LocalApiClient::COMMAND_CLASS`. O gate
decide se a chamada passa:

| Classe | Default | Config para habilitar | Significado |
|--------|---------|-----------------------|-------------|
| `READ` | ✅ sempre on | — | Somente consulta |
| `WRITE` | ⛔ **off** | `nt_mcp_enable_write=1` (opt-in) | Modifica dados reversíveis |
| `DESTRUCTIVE` | ⛔ off | `nt_mcp_enable_destructive` | Irreversível (exige confirm=true) |
| `FINANCIAL` | ⛔ off | `nt_mcp_enable_financial` | Efeito financeiro (gera fatura) |
| `CRM-READ` | ✅ sempre on | — | Leitura do schema real do ModulesGarden CRM via `MgCrmRepository` |

Master switch: `nt_mcp_readonly` (fail-closed) bloqueia **tudo** exceto READ.
Todo comando precisa estar na allowlist (`ALLOWED_COMMANDS`) e possuir classificação explícita;
ausência em qualquer uma das duas estruturas nega a chamada.
Impersonação (`adminid`/`adminusername`) é clampada ao admin do token.

**Ponto de atenção:** toda classe não-READ, inclusive `WRITE`, fica **desligada por padrão**.
Os gates e as allowlists de alvo são configuráveis no painel **"Gates de Efeito Colateral"**
do dashboard do addon (Addon Modules > NT MCP Server) — a UI grava sempre o valor canônico
e audita cada alteração no Activity Log (`MCP ADMIN GATE CONFIG CHANGED`). Por baixo continua
`nt_mcp_enable_write=1` em `tblconfiguration`, e `ConfigFlag` aceita apenas os valores
canônicos `'1'` e `'0'`: `'on'`, `'yes'` e `'true'` são inválidos e mantêm o bloqueio
fail-closed (o painel mostra esse estado como "Valor inválido — fail-closed").

Legenda de risco:
- 🟢 **READ** — sem risco
- 🟡 **WRITE administrativa** reversível, baixo impacto
- 🟠 **DESTRUCTIVE ou impacto direto ao cliente** — requer opt-in (gate ou confirm)
- 🔵 **Efeito colateral ortogonal (COMMS)** — adiciona gate independente

---

## BillingTools (5) — todas READ 🟢

| # | Tool | Comando | Gate | Default | Risco | Descrição |
|---|------|---------|------|---------|-------|-----------|
| 1 | `whmcs_list_invoices` | GetInvoices | READ | on | 🟢 | fields=lite (default) mantém IDs/valores/datas/status sem identidade ou notas; full é opt-in |
| 2 | `whmcs_get_invoice` | GetInvoice | READ | on | 🟢 | Detalhes de uma fatura |
| 3 | `whmcs_get_transactions` | GetTransactions | READ | on | 🟢 | Lista transações financeiras |
| 4 | `whmcs_get_credits` | GetCredits | READ | on | 🟢 | Créditos de um cliente |
| 5 | `whmcs_get_pay_methods` | GetPayMethods | READ | on | 🟢 | Métodos de pagamento salvos |

## ClientTools (12)

| # | Tool | Comando | Gate | Default | Risco | Descrição |
|---|------|---------|------|---------|-------|-----------|
| 6 | `whmcs_list_clients` | GetClients | READ | on | 🟢 | fields=lite (default) mantém ID/data/grupo/status sem identidade; full é opt-in |
| 7 | `whmcs_get_client` | GetClientsDetails | READ | on | 🟢 | fields=lite (default): somente IDs/metadados/status/moeda/stats, sem identidade; full: PII explícita, sem segredos/IP/cartão |
| 8 | `whmcs_create_client` | AddClient | WRITE | ⛔ off | 🟡 | Cria cliente (customfields JSON); notify_client=true requer COMMS |
| 9 | `whmcs_update_client` | UpdateClient | WRITE | ⛔ off | 🟡 | Atualiza cliente |
| 10 | `whmcs_get_client_products` | GetClientsProducts | READ | on | 🟢 | Produtos/serviços do cliente |
| 11 | `whmcs_get_client_domains` | GetClientsDomains | READ | on | 🟢 | Domínios do cliente |
| 12 | `whmcs_get_client_invoices` | GetInvoices | READ | on | 🟢 | Mesmo contrato lite/full de list_invoices, filtrado por cliente |
| 13 | `whmcs_get_contacts` | GetContacts | READ | on | 🟢 | Contatos/sub-contas |
| 14 | `whmcs_add_contact` | AddContact | WRITE | ⛔ off | 🟡 | Adiciona contato |
| 15 | `whmcs_update_contact` | UpdateContact | WRITE | ⛔ off | 🟡 | Atualiza contato |
| 16 | `whmcs_get_client_groups` | GetClientGroups | READ | on | 🟢 | Grupos de clientes |
| 17 | `whmcs_get_clients_addons` | GetClientsAddons | READ | on | 🟢 | Addons contratados |

## CrmTools (4) — somente leitura do schema real mgCRM2

| # | Tool | Origem | Gate | Default | Risco | Descrição |
|---|------|--------|------|---------|-------|-----------|
| 18 | `whmcs_crm_list_contacts` | MgCrmRepository | CRM-READ | on | 🟢 | Lista recursos (contatos/leads) do CRM mgCRM2 |
| 19 | `whmcs_crm_get_contact` | MgCrmRepository | CRM-READ | on | 🟢 | Obtém recurso (contato/lead) do CRM mgCRM2 |
| 20 | `whmcs_crm_list_followups` | MgCrmRepository | CRM-READ | on | 🟢 | Lista follow-ups com paginação |
| 21 | `whmcs_crm_get_kanban` | MgCrmRepository | CRM-READ | on | 🟢 | Visão Kanban + catálogos de tipos/status |

> **Estado:** as quatro leituras operam sobre o schema real mgCRM2 (`crm_*`) via
> `MgCrmRepository`. Os quatro writes legados foram removidos da descoberta e não têm
> caminho executável; uma futura superfície de escrita exige contrato CRM-3 próprio.

## DomainTools (5)

| # | Tool | Comando | Gate | Default | Risco | Descrição |
|---|------|---------|------|---------|-------|-----------|
| 22 | `whmcs_list_domains` | GetClientsDomains | READ | on | 🟢 | Lista domínios |
| 23 | `whmcs_domain_get_nameservers` | DomainGetNameservers | READ | on | 🟢 | Obtém nameservers atuais |
| 24 | `whmcs_domain_get_locking_status` | DomainGetLockingStatus | READ | on | 🟢 | Status de bloqueio de transferência |
| 25 | `whmcs_domain_get_whois_info` | DomainGetWhoisInfo | READ | on | 🟢 | Informações WHOIS |
| 26 | `whmcs_get_tld_pricing` | GetTLDPricing | READ | on | 🟢 | Preços de TLDs (omite anos com preço 0, adiciona years_available e sinaliza grace/redemption ausentes) |

## OrderTools (7)

| # | Tool | Comando | Gate | Default | Risco | Descrição |
|---|------|---------|------|---------|-------|-----------|
| 27 | `whmcs_list_orders` | GetOrders | READ | on | 🟢 | fields=lite (default) remove PII direta do cliente; full é opt-in; line items preservados |
| 28 | `whmcs_get_order` | GetOrders | READ | on | 🟢 | fields=lite (default) remove PII direta do cliente; segredos/IP/fraud dump nunca saem |
| 29 | `whmcs_cancel_order` | CancelOrder | DESTRUCTIVE | ⛔ off | 🟠 | **Cancela pedido — irreversível, exige confirm=true** |
| 30 | `whmcs_pending_order` | PendingOrder | WRITE | ⛔ off | 🟡 | Coloca pedido em status pendente |
| 31 | `whmcs_get_products` | GetProducts | READ | on | 🟢 | Lista produtos com fields=lite (default), envelope ≤40 KB e cursor `next_limitstart`; `product_url` só com `fields=full` + `include_urls=true`, sempre relativa |
| 32 | `whmcs_get_order_statuses` | GetOrderStatuses | READ | on | 🟢 | Status de pedido configurados + contagem |
| 33 | `whmcs_get_promotions` | GetPromotions | READ | on | 🟢 | Promoções/cupons; filtro opcional por código |

## ProjectManagerTools (9)

| # | Tool | Comando | Gate | Default | Risco | Descrição |
|---|------|---------|------|---------|-------|-----------|
| 34 | `whmcs_list_projects` | GetProjects | READ | on | 🟢 | completed omitido = todos; false = incompletos; true = concluídos |
| 35 | `whmcs_get_project` | GetProject | READ | on | 🟢 | Projeto + tarefas |
| 36 | `whmcs_create_project` | CreateProject | WRITE | ⛔ off | 🟡 | Cria projeto |
| 37 | `whmcs_update_project` | UpdateProject | WRITE | ⛔ off | 🟡 | Atualiza projeto |
| 38 | `whmcs_add_project_task` | AddProjectTask | WRITE | ⛔ off | 🟡 | Adiciona tarefa |
| 39 | `whmcs_update_project_task` | UpdateProjectTask | WRITE | ⛔ off | 🟡 | Atualiza tarefa |
| 40 | `whmcs_start_task_timer` | StartTaskTimer | WRITE | ⛔ off | 🟡 | Inicia cronômetro |
| 41 | `whmcs_end_task_timer` | EndTaskTimer | WRITE | ⛔ off | 🟡 | Para cronômetro |
| 42 | `whmcs_add_project_message` | AddProjectMessage | WRITE | ⛔ off | 🟡 | Adiciona mensagem/comentário |

## QuoteTools (7)

| # | Tool | Comando | Gate | Default | Risco | Descrição |
|---|------|---------|------|---------|-------|-----------|
| 43 | `whmcs_list_quotes` | GetQuotes | READ | on | 🟢 | fields=lite (default) sem PII direta, client reduzido; shape estável e is_orphan=true sem cliente |
| 44 | `whmcs_get_quote` | GetQuotes | READ | on | 🟢 | Mesmo contrato lite/full e normalização da listagem |
| 45 | `whmcs_create_quote` | CreateQuote | WRITE | ⛔ off | 🟡 | Cria orçamento |
| 46 | `whmcs_update_quote` | UpdateQuote | WRITE | ⛔ off | 🟡 | Atualiza orçamento |
| 47 | `whmcs_duplicate_quote` | GetQuotes (read) + CreateQuote (write) | WRITE | ⛔ off | 🟡 | Duplica cotação com overrides |
| 48 | `whmcs_convert_quote_to_invoice` | AcceptQuote + UpdateInvoice | FINANCIAL | ⛔ off | 🟠 | **Converte cotação em fatura — efeito financeiro, não idempotente** |
| 49 | `whmcs_delete_quote` | DeleteQuote | DESTRUCTIVE | ⛔ off | 🟠 | **Exclui cotação — irreversível, exige confirm=true** |

## ServiceTools (1)

| # | Tool | Comando | Gate | Default | Risco | Descrição |
|---|------|---------|------|---------|-------|-----------|
| 50 | `whmcs_list_services` | GetClientsProducts | READ | on | 🟢 | Lista serviços de um cliente |

## DashboardTools (1) — READ 🟢, agregada para painéis

| # | Tool | Comando | Gate | Default | Risco | Descrição |
|---|------|---------|------|---------|-------|-----------|
| 94 | `whmcs_ops_summary` | GetOrders + GetTicketCounts + GetSupportDepartments + GetTickets (Open, Customer-Reply) | READ | on | 🟢 | Resumo de operação em 1 chamada: pedidos pendentes (total, atrasados > `late_days` sobre até 500, mais antigos com idade; `late_unknown` = sem data válida), tickets (ativos, aguardando, por status) e fila Open + Customer-Reply ordenada por espera sobre até 300 por status. Projeção fechada: sem PII de cliente e sem valores; assunto só com `include_subject=true` (máscara de melhor esforço, nomes não). Seções com `available`, `result` success/partial/error e `errors[]`. Rótulo do produto só de `product` em linhas product/addon; demais tipos usam `producttype` ou rótulo genérico (nunca o nome do domínio). Declara `readOnlyHint=true` (o widget do iPhone a executa em segundo plano) |

## SupportInfoTools (3) — todas READ 🟢

| # | Tool | Comando | Gate | Default | Risco | Descrição |
|---|------|---------|------|---------|-------|-----------|
| 51 | `whmcs_get_support_departments` | GetSupportDepartments | READ | on | 🟢 | Departamentos de suporte |
| 52 | `whmcs_get_support_statuses` | GetSupportStatuses | READ | on | 🟢 | Status de tickets |
| 53 | `whmcs_get_ticket_counts` | GetTicketCounts | READ | on | 🟢 | Contagem de tickets; department_scope_limited indica escopo limitado |

## SystemTools (6)

| # | Tool | Comando | Gate | Default | Risco | Descrição |
|---|------|---------|------|---------|-------|-----------|
| 54 | `whmcs_get_stats` | GetStats | READ | on | 🟢 | Estatísticas gerais |
| 55 | `whmcs_get_activity_log` | GetActivityLog | READ | on | 🟢 | Log de atividades (filtra Hooks Debug, auto-scan de páginas ruidosas, `scan_capped` se o teto bater) |
| 56 | `whmcs_get_admin_details` | GetAdminDetails | READ | on | 🟢 | Admin autenticado; inclui `system_host` (hostname) para validação de ambiente |
| 57 | `whmcs_get_todo_items` | GetToDoItems | READ | on | 🟢 | Itens To-Do administrativos |
| 58 | `whmcs_update_todo_item` | UpdateToDoItem | WRITE | ⛔ off | 🟡 | Atualiza item To-Do (interno) |
| 59 | `whmcs_get_currencies` | GetCurrencies | READ | on | 🟢 | Moedas configuradas |

## TicketTools (5)

| # | Tool | Comando | Gate | Default | Risco | Descrição |
|---|------|---------|------|---------|-------|-----------|
| 60 | `whmcs_list_tickets` | GetTickets | READ | on | 🟢 | fields=lite (default) sem identidade/CC/anexos; full é opt-in; default une Open+Customer-Reply |
| 61 | `whmcs_get_ticket` | GetTicket | READ | on | 🟢 | Detalhes e histórico; use ticketid (id interno) OU tid (número exibido); fields=lite (default) remove name/email/cc do ticket e de cada reply/note, fields=full é opt-in |
| 62 | `whmcs_open_ticket` | OpenTicket | WRITE | ⛔ off | 🟡 | Abre novo ticket; sem clientid exige `allow_guest=true`; notify_client=true requer COMMS |
| 63 | `whmcs_reply_ticket` | AddTicketReply | WRITE | ⛔ off | 🟡 | Responde ticket; name/email/clientid só em ticket guest; notify_client=true requer COMMS |
| 64 | `whmcs_update_ticket` | UpdateTicket | WRITE | ⛔ off | 🟡 | Atualiza status/prioridade/dept |

## ChipTools (6) — integração direta com o addon NT Chips

| # | Tool | Origem | Gate | Default | Risco | Descrição |
|---|------|--------|------|---------|-------|-----------|
| 65 | `whmcs_chip_find` | ChipBridge / nt_chips | READ | on | 🟢 | Busca por ICCID, serviço ou cliente; nunca expõe LPA nem dados de PDF |
| 66 | `whmcs_chip_register` | ChipBridge / nt_chips | WRITE | ⛔ off | 🟡 | Cadastra chip físico ou virtual no estoque |
| 67 | `whmcs_chip_set_iccid` | ChipBridge / nt_chips | WRITE | ⛔ off | 🟡 | Grava ICCID em placeholder físico elegível |
| 68 | `whmcs_chip_validate_play` | ChipBridge / API Play | WRITE | ⛔ off | 🟡 | Valida o ICCID na Play e persiste `play_status` |
| 69 | `whmcs_chip_assign_service` | ChipBridge / nt_chips | WRITE | ⛔ off | 🟠 | Vincula chip ao serviço; exige `confirm=true` e respeita allowlist do cliente dono |
| 70 | `whmcs_chip_save_lpa` | ChipBridge / nt_chips | WRITE | ⛔ off | 🟠 | Grava LPA de eSIM sem jamais devolvê-lo na resposta |

> As cinco escritas de chip não passam pela LocalAPI, pois não há comando WHMCS para
> esse domínio. `ChipGuard` aplica `nt_mcp_readonly`, `nt_mcp_enable_write` e a allowlist
> de clientes: no vínculo a serviço e em `set_iccid`/`validate_play`/`save_lpa` quando o chip já
> está atribuído — dono do serviço (`tblhosting.userid`) se houver `service_id`, `client_id` do chip
> só como fallback (estoque sem dono segue só pelo gate WRITE). Se o addon `nt_chips` não estiver disponível, as
> seis tools permanecem descobertas e retornam um erro de capacidade estruturado.

---

## TranslationTools (4) — Fase 1: templates de e-mail

| # | Tool | Origem | Gate | Default | Risco | Descrição |
|---|------|--------|------|---------|-------|-----------|
| 71 | `whmcs_translation_status` | EmailTemplateRepository / tblclients | READ | on | 🟢 | Panorama: contagem por idioma, amostra de subjects, contagem de clientes por idioma, `supported_target_languages` e status de "Enable Dynamic Translations" |
| 72 | `whmcs_translation_email_list` | EmailTemplateRepository | READ | on | 🟢 | Lista templates master (`language=''`, `type<>admin`) com `has_target`/`variants` para o `target_language` pedido |
| 73 | `whmcs_translation_email_get` | EmailTemplateRepository | READ | on | 🟢 | Obtém até 10 pares master/`target_language` completos + `target_hash` para uso em `email_set` |
| 74 | `whmcs_translation_email_set` | EmailTemplateRepository | WRITE | ⛔ off | 🟡 | Grava até 10 traduções em lote para `target_language` (tudo-ou-nada); `confirm=false` é dry-run sem gate |

> Assim como o domínio de chips, tradução não passa pela LocalAPI (não existe comando
> WHMCS de escrita para `tblemailtemplates`). `EmailTemplateRepository` é a única classe
> que toca a tabela; `TranslationSchemaGuard` (mesmo contrato do `CrmSchemaGuard`) barra
> qualquer query antes de a instalação provar as colunas esperadas.
>
> **Achado no desenv (2026-09-18)**: os 92 masters (`language=''`) são MISTOS — a maioria
> são templates padrão do WHMCS em inglês, uma minoria são customizados em PT. Já existem
> linhas `portuguese-br` e `english` no banco. Por isso o idioma-alvo não é fixo:
> `target_language` aceita `'english'` (padrão) ou `'portuguese-br'`; um valor fora dessa
> lista é recusado (`invalid_target_language`) ANTES de qualquer consulta. Use
> `'portuguese-br'` para traduzir os masters padrão (em inglês) e `'english'` para os
> masters customizados (em PT); nunca traduza um master que já esteja no idioma-alvo.
>
> `email_set` exige hash otimista (`expected_hash`, comparado contra `target_hash`) por
> item, valida paridade de tags Smarty/HTML entre o master e o texto enviado, valida UTF-8
> (`invalid_utf8`) e recusa caracteres fora do BMP como emoji (`unsupported_4byte_char`),
> grava backup JSONL do estado anterior em `data/translation-backups/emailtemplates-<target>-YYYYMMDD.jsonl`
> ANTES de cada escrita e só passa por `TranslationGuard::assertWriteAllowed` (mesmas flags
> do `ChipGuard`, sem allowlist de cliente) quando `confirm=true`.

---

## TranslationCatalogTools (5) — Fase 2: produto e grupo de produto

| # | Tool | Origem | Gate | Default | Risco | Descrição |
|---|------|--------|------|---------|-------|-----------|
| 75 | `whmcs_translation_product_list` | DynamicTranslationRepository / tblproducts | READ | on | 🟢 | Lista produtos com `has_target`/`target_hash` por campo (`name`, `description` truncada a 200 chars, `tagline`, `short_description`); filtro opcional `gid` |
| 76 | `whmcs_translation_product_get` | DynamicTranslationRepository / tblproducts | READ | on | 🟢 | Obtém até 10 produtos com texto-fonte COMPLETO por campo (`name`, `description`, `tagline`, `short_description`) + tradução atual (ou `null`) + `target_hash` |
| 77 | `whmcs_translation_product_set` | DynamicTranslationRepository | WRITE | ⛔ off | 🟡 | Grava até 20 traduções de campo (`name`/`description`/`tagline`/`short_description`) em lote (tudo-ou-nada); `confirm=false` é dry-run sem gate |
| 78 | `whmcs_translation_product_group_list` | DynamicTranslationRepository / tblproductgroups | READ | on | 🟢 | Lista grupos de produto com texto-fonte COMPLETO (`name`, `headline`, `tagline`) e `has_target`/`target_hash` por campo |
| 79 | `whmcs_translation_product_group_set` | DynamicTranslationRepository | WRITE | ⛔ off | 🟡 | Grava até 20 traduções de campo (`name`/`headline`/`tagline`) em lote (tudo-ou-nada); `confirm=false` é dry-run sem gate |

> Mesmo desenho de `TranslationTools` (Fase 1): não passa pela LocalAPI (não existe
> comando WHMCS de escrita para `tbldynamic_translations`). `DynamicTranslationRepository`
> é a ÚNICA classe que toca a tabela, e `DynamicTranslationMap` é o catálogo FECHADO de
> `kind`/`field` aceito (`product`: `name`/`description`/`tagline`/`short_description`;
> `product_group`: `name`/`headline`/`tagline`) — Fase 3 só acrescenta entradas ali.
>
> **FATO CONFIRMADO no desenv**: `related_type` é o texto LITERAL com a string `{id}`
> (nunca o id numérico substituído) — ex.: `product.{id}.name`. O id real fica em
> `related_id`, coluna separada; o mesmo literal serve para qualquer produto/grupo daquele
> campo. Status ao vivo confirma linhas reais para `product.{id}.name`,
> `product.{id}.description`, `product.{id}.tagline` e `product.{id}.short_description`.
>
> `target_language` aceita SOMENTE `'english'` nesta fase (`invalid_target_language` para
> qualquer outro valor, recusado ANTES de qualquer consulta). Nesta fase só a tradução
> PT→EN é suportada — sem o par de sentidos que a Fase 1 tem para e-mail.
>
> `_set` exige hash otimista (`expected_hash`) por item, valida com
> `TranslationValidator::validateField()` (paridade Smarty/HTML quando presentes; campos
> `text` — `name`/`headline`/`tagline`/`short_description` — têm limite de 255 caracteres;
> `description` (`textarea`) não tem limite, só paridade HTML), recusa item duplicado no mesmo lote
> (`duplicate_item`), grava backup JSONL do estado anterior em
> `data/translation-backups/dynamic-<kind>-<target>-YYYYMMDD.jsonl` ANTES de cada escrita e
> só passa por `TranslationGuard::assertWriteAllowed` quando `confirm=true`. `UPDATE` toca
> somente a coluna `translation` (e `updated_at`, quando a coluna existe na instalação —
> detectado por probe, nunca exigido). Pré-requisito: "Enable Dynamic Translations" ligado
> no WHMCS (`whmcs_translation_status` informa o estado e, desde a Fase 2, também a
> contagem de linhas de `tbldynamic_translations` por idioma e por `related_type`).

---

## TranslationCatalogExtrasTools (6) — Fase 3: custom field, addon de produto e departamento

| # | Tool | Origem | Gate | Default | Risco | Descrição |
|---|------|--------|------|---------|-------|-----------|
| 80 | `whmcs_translation_custom_field_list` | DynamicTranslationRepository / tblcustomfields | READ | on | 🟢 | Lista custom fields visíveis ao cliente (`adminonly` vazio) com `has_target`/`target_hash` por campo (`name` lê a coluna `fieldname`; `description`), mais `type`/`relid`; filtro opcional `type` |
| 81 | `whmcs_translation_custom_field_set` | DynamicTranslationRepository | WRITE | ⛔ off | 🟡 | Grava até 20 traduções de campo (`name`/`description`) em lote (tudo-ou-nada); `confirm=false` é dry-run sem gate |
| 82 | `whmcs_translation_product_addon_list` | DynamicTranslationRepository / tbladdons | READ | on | 🟢 | Lista addons de produto com texto-fonte COMPLETO (`name`, `description`) e `has_target`/`target_hash` por campo |
| 83 | `whmcs_translation_product_addon_set` | DynamicTranslationRepository | WRITE | ⛔ off | 🟡 | Grava até 20 traduções de campo (`name`/`description`) em lote (tudo-ou-nada); `confirm=false` é dry-run sem gate |
| 84 | `whmcs_translation_department_list` | DynamicTranslationRepository / tblticketdepartments | READ | on | 🟢 | Lista departamentos de suporte com texto-fonte COMPLETO (`name`, `description`) e `has_target`/`target_hash` por campo |
| 85 | `whmcs_translation_department_set` | DynamicTranslationRepository | WRITE | ⛔ off | 🟡 | Grava até 20 traduções de campo (`name`/`description`) em lote (tudo-ou-nada); `confirm=false` é dry-run sem gate |

> Classe separada de `TranslationCatalogTools` só para não ultrapassar ~400 linhas naquele
> arquivo — contrato idêntico (schema guard, gates, backup, validação). `DynamicTranslationMap`
> ganhou os kinds `custom_field`, `product_addon` e `ticket_department`; cada um tem sua
> PRÓPRIA capacidade no `TranslationSchemaGuard` (`dynamic_translations_custom_field`,
> `dynamic_translations_product_addon`, `dynamic_translations_ticket_department`) — uma
> tabela ausente derruba SÓ o kind dela, nunca os demais (inclusive Fase 2).
>
> `custom_field.name` é o único campo cujo nome PÚBLICO (o que aparece em `field` e no
> literal `related_type`, ex.: `custom_field.{id}.name`) diverge da coluna fonte real
> (`tblcustomfields.fieldname`) — `DynamicTranslationMap::sourceColumn()` faz essa tradução;
> a tool sempre expõe/recebe `name`, nunca `fieldname`. Custom fields com `adminonly`
> preenchido NUNCA aparecem na listagem (não são visíveis ao cliente).
>
> **CONFIRMADO ao vivo no desenv**: os literais `custom_field.{id}.name`/`description` e
> `product_addon.{id}.name`/`description` têm linhas reais em `tbldynamic_translations`.
> **PENDENTE de confirmação ao vivo**: `ticket_department.{id}.*` segue a MESMA convenção,
> mas ainda não tem nenhuma linha gravada no banco real — use `whmcs_translation_status`
> para conferir os `related_type` já gravados de fato.

---

## TranslationContentTools (8) — Fase 4 (última): base de conhecimento e anúncio

| # | Tool | Comando/Fonte | Gate | Default | Status | Descrição |
|---|------|---------------|------|---------|--------|-----------|
| 86 | `whmcs_translation_kb_category_list` | KnowledgebaseRepository / tblknowledgebasecats | READ | on | 🟢 | Lista categorias de KB originais (`catid=0`, `language=''`) com `name`/`description` PT completos, variante em `target_language` (ou `null`) e `target_hash`. Sem tool de "get" separada — texto cabe na listagem |
| 87 | `whmcs_translation_kb_category_set` | KnowledgebaseRepository | WRITE | ⛔ off | 🟡 | Grava até 20 traduções de categoria (`name`/`description`) em lote (tudo-ou-nada); a variante nova copia `parentid`/`hidden` do original; `confirm=false` é dry-run sem gate |
| 88 | `whmcs_translation_kb_article_list` | KnowledgebaseRepository / tblknowledgebase | READ | on | 🟢 | Lista artigos de KB originais (`parentid=0`, `language=''`) com `title`, excerto de `article` (200 chars), `private` e `has_target` |
| 89 | `whmcs_translation_kb_article_get` | KnowledgebaseRepository | READ | on | 🟢 | Obtém até 10 artigos originais completos (`title`/`article`) + variante atual (ou `null`) + `target_hash` |
| 90 | `whmcs_translation_kb_article_set` | KnowledgebaseRepository | WRITE | ⛔ off | 🟡 | Grava até 10 traduções de artigo (`title`/`article`) em lote (tudo-ou-nada); a variante nova copia `private`/`order` e zera `views`/`votes`/`useful`; `confirm=false` é dry-run sem gate |
| 91 | `whmcs_translation_announcement_list` | AnnouncementRepository / tblannouncements | READ | on | 🟢 | Lista anúncios originais (`parentid=0`, `language=''`) com `title`, `date`, `published`, excerto de `announcement` (200 chars) e `has_target` |
| 92 | `whmcs_translation_announcement_get` | AnnouncementRepository | READ | on | 🟢 | Obtém até 10 anúncios originais completos (`title`/`announcement`/`date`/`published`) + variante atual (ou `null`) + `target_hash` |
| 93 | `whmcs_translation_announcement_set` | AnnouncementRepository | WRITE | ⛔ off | 🟡 | Grava até 10 traduções de anúncio (`title`/`announcement`) em lote (tudo-ou-nada); a variante nova copia `date`/`published`; `confirm=false` é dry-run sem gate |

> Modelo de armazenamento diferente das Fases 2/3 (não usa `tbldynamic_translations`):
> linha-filha na MESMA tabela, igual `tblemailtemplates` — a linha original tem
> `parentid=0` (anúncio, artigo) ou `catid=0` (categoria) e `language=''`; a variante é
> uma linha FILHA com `parentid=<id>`/`catid=<id>` e `language=target_language`.
> `KnowledgebaseRepository` é a ÚNICA classe que toca `tblknowledgebase` E
> `tblknowledgebasecats`; `AnnouncementRepository` é a ÚNICA classe que toca
> `tblannouncements`. Cada tabela tem sua própria capacidade isolada no
> `TranslationSchemaGuard` (`kb_article`, `kb_category`, `announcement`) — uma tabela
> ausente não derruba as demais.
>
> **DESVIO do plano original**: a Fase 4 previa `whmcs_translation_announcement_set` via
> LocalAPI (`AddAnnouncement`/`UpdateAnnouncement`). Decisão revista nesta entrega: esses
> comandos NÃO expõem `parentid`/`language` — não há como criar uma variante de idioma
> através deles. A tool usa Capsule direto, igual às demais desta fase.
>
> Nenhuma tool devolve o texto ORIGINAL sem passar pela leitura explícita (`get`, ou
> `list` para categoria, cujo texto é curto); a escrita nunca toca a linha original.
> `TranslationBackup` grava backup JSONL do estado anterior em
> `data/translation-backups/{kb-article,kb-category,announcement}-<target>-YYYYMMDD.jsonl`
> ANTES de cada escrita e só passa por `TranslationGuard::assertWriteAllowed` quando
> `confirm=true`. `whmcs_translation_status` inclui `content_variants` (contagem por
> idioma de `tblannouncements`/`tblknowledgebase`/`tblknowledgebasecats`, `'unavailable'`
> por tabela ausente) para confirmar o modelo ao vivo.

---

## Qual ID usar

Guia rápido para evitar confundir IDs:

| Campo | Fonte | Exemplo | Usar quando | Nunca |
|-------|-------|---------|-----------|-------|
| `clientid` | `tblclients.id` | `5` | Referencing clientes, contatos, invoices | Usar como owner_user_id ou userid |
| `userid` (ticket) | `tblclients.id` (cliente do ticket) | `5` (ou `0` = guest) | Filtrando tickets por cliente | Usar como ticketid ou adminid |
| `id` / `ticketid` | Internal ticket ID | `30` | Chamando `whmcs_get_ticket`, `whmcs_reply_ticket`, `whmcs_update_ticket` | Usar como tid (número exibido) |
| `tid` / `display_id` | Ticket display number | `084535` | Filtrando/referenciando por número visível (#084535) | Usar como ticketid (ID interno) |
| `owner_user_id` / `users[].id` | `tblusers` (admin/staff login) | `3` | Referencing staff/admins em projetos | Nunca usar como clientid ou userid de ticket |

**Em resumo:**
- Tickets usam **dois IDs distintos**: `ticketid` (interno, 30) e `tid` (número, 084535)
- Sempre que uma tool pedir `ticketid`, use o ID interno — nunca o número exibido
- `userid` num ticket **é sempre um `clientid`** (cliente proprietário)

---

## Resumo por classe de gate

| Gate | Qtde | Default | Tools |
|------|------|---------|-------|
| READ | 54 | on | consultas LocalAPI/NT Chips/Tradução — sem risco |
| WRITE | 33 | ⛔ **off** | administrativas reversíveis — opt-in via `nt_mcp_enable_write=1` |
| DESTRUCTIVE | 2 | ⛔ off | cancel_order, delete_quote (exigem confirm=true) |
| FINANCIAL | 1 | ⛔ off | convert_quote_to_invoice (não idempotente) |
| CRM-READ | 4 | on | leituras do CRM mgCRM2 (MgCrmRepository) |
| **Total** | **94** | | |

> **Nota:** COMMS é um gate ortogonal acionado por `notify_client=true`; não acrescenta
> tools à contagem. AddClient, OpenTicket e AddTicketReply continuam em suas classes base.
> As cinco tools mutáveis de chips, `whmcs_translation_email_set`,
> `whmcs_translation_product_set`, `whmcs_translation_product_group_set`,
> `whmcs_translation_custom_field_set`, `whmcs_translation_product_addon_set`,
> `whmcs_translation_department_set`, `whmcs_translation_kb_category_set`,
> `whmcs_translation_kb_article_set` e `whmcs_translation_announcement_set` estão
> incluídas na classe WRITE; as demais leituras de tradução (Fases 1 a 4) estão
> incluídas na classe READ.

---

## Detalhes de risco e gates ortogonais

### COMMS ortogonal (efeito colateral de notificação)

Três tools permitem `notify_client=true` para enviar e-mail ao cliente.
O default é `notify_client=false` (sem notificação):

| Tool | Comando | Comportamento |
|------|---------|---------------|
| `whmcs_create_client` | AddClient + noemail | Gate COMMS apenas se notify_client=true |
| `whmcs_open_ticket` | OpenTicket + noemail | Gate COMMS apenas se notify_client=true |
| `whmcs_reply_ticket` | AddTicketReply + noemail | Gate COMMS apenas se notify_client=true |

A verificação ocorre centralmente em `LocalApiClient` (não na tool), então nenhuma
refatoração consegue contornar o gate.

### Gate por alvo — allowlist de ids de teste (#14)

Duas configs opcionais em `tblconfiguration` (CSV de inteiros):

| Chave | Alvo checado | Params cobertos |
|-------|--------------|-----------------|
| `nt_mcp_write_allowlist_clientids` | cliente | `clientid`, `userid`; ou dono resolvido antes do gate a partir de `ticketid` (`GetTicket`), `orderid` (`GetOrders id=`), `quoteid` (`GetQuotes quoteid=`) |
| `nt_mcp_write_allowlist_ticketids` | ticket | `ticketid` |

Regras (aplicadas em `LocalApiClient::assertTargetAllowed`, só para comandos não-READ):

- Vazia/ausente = sem restrição (comportamento anterior). As duas listas são independentes (AND).
- Alvo fora da lista → `AuthorizationException` com `write_target_not_allowed` + Activity Log
  `MCP API BLOCKED BY TARGET ALLOWLIST`. O write nunca chega à LocalAPI.
- Sem `clientid`/`userid` explícito, o dono é resolvido ANTES do gate (READ, auditado):
  `ticketid` → `GetTicket.userid`; `orderid` → `GetOrders id=N` (achado 38: `cancel_order`);
  `quoteid` → `GetQuotes quoteid=N` (`delete_quote`, `update_quote`, `convert_quote_to_invoice`).
  Para pedido/cotação o registro devolvido precisa ter `id` igual ao pedido e ser único —
  lookup com erro, vazio, ou com outro id (filtro ignorado) = **negado**.
  Registro **guest/órfão** (userid 0) não tem cliente a checar — para cobrir guests,
  configure também a allowlist de tickets.
- `contactid` (`UpdateContact`) não tem lookup de dono na LocalAPI: com a allowlist de clientes
  configurada é **negado** (`contactid→clientid`), mesmo com `clientid` junto; sem ela, passa como antes.
- Chips (regra do `ChipGuard`, fora do `LocalApiClient`): `whmcs_chip_set_iccid`,
  `whmcs_chip_validate_play` e `whmcs_chip_save_lpa` respeitam a allowlist de clientes quando o chip
  já está atribuído. O dono checado é o do serviço (`tblhosting.userid`) se o chip tem `service_id`;
  `client_id` do chip (snapshot) só serve de fallback. Serviço sem dono resolvível = nega quando a allowlist de clientes está configurada.
- O gate de classe (DESTRUCTIVE/FINANCIAL opt-in) e o `confirm=true` das tools continuam
  valendo ANTES da resolução: classe desligada nega sem fazer lookup.
- Falha de leitura da config ou token não numérico → lista vazia = nega todo alvo (fail-closed, auditado).
- Escritas com `projectid` (`UpdateProject`, `AddProjectTask`, `UpdateProjectTask`, `StartTaskTimer`,
  `EndTaskTimer`, `AddProjectMessage`) são **negadas** sob a allowlist de clientes (dono não resolvido).
  `ticketids` do `whmcs_create_project` é negado com qualquer allowlist de alvo configurada;
  `whmcs_create_project` sem `ticketids` segue (com `userid`, checado pela lista de clientes; sem `userid`
  e sem `ticketids` segue só pelo gate de classe, como `AddClient`).
- **Não cobertos**: comandos sem nenhum id de alvo (`AddClient`, `CreateQuote` sem `userid`,
  To-Do). Esses seguem só pelo gate de classe.

Complementos na camada de tool (não substituem o gate central):

- `whmcs_open_ticket` sem `clientid` exige `allow_guest=true` explícito (senão `InvalidArgumentException`).
- `whmcs_reply_ticket` só aceita `name`/`email`/`clientid` quando o ticket ainda é guest
  (checado via `GetTicket`); em ticket com cliente vinculado é erro — evita reatribuir a resposta.

### CRM read-only (release cut)

`whmcs_crm_create_lead`, `whmcs_crm_update_contact`, `whmcs_crm_add_followup` e
`whmcs_crm_add_note` foram removidas: apontavam para um schema fictício e não eram
funcionais na instalação mgCRM2. Permanecem somente as quatro leituras reais. A
capability `crm` indica disponibilidade dessas leituras, não autorização de escrita.

---

## Listas vazias — chaves garantidas (#17)

O WHMCS omite a chave da coleção inteira em alguns comandos quando não há resultado
(em outros vem `""`). `ResponseRedactor::GUARANTEED_LIST_KEYS` reinsere como `[]` —
**só** para chaves confirmadas em payload real (chave errada = campo fantasma).

| Comando | Chave garantida | Evidência |
|---------|-----------------|-----------|
| `GetContacts` | `contacts` | payload real desenv (gotcha CLAUDE.md, 2026-08-23) |
| `GetToDoItems` | `todoitems` | payload real desenv (gotcha CLAUDE.md, 2026-08-23) |
| `GetClientGroups` | `groups` | payload real desenv (gotcha CLAUDE.md, 2026-08-23) |
| `GetClientsAddons` | `addons` | payload real desenv (gotcha CLAUDE.md, 2026-08-23) |
| `GetPromotions` | `promotions` | inventário live desenv, 2026-08-23 |
| `GetOrders` | `orders` | inventário live desenv, 2026-08-23 |
| `GetTransactions` | `transactions` | inventário live desenv, 2026-08-23 |
| `GetTickets` | `tickets` | inventário live desenv, 2026-08-23 |
| `GetClients` | `clients` | inventário live desenv, 2026-08-23 |
| `GetProducts` | `products` | inventário live desenv, 2026-08-23 |

Cada linha tem teste próprio em `ResponseRedactorTest` (data provider
`guaranteedListKeys`); a constante e o provider são comparados por reflexão, então
adicionar uma chave sem caso de teste falha a suite.

### Inventário live — resultado (#17, desenv, 2026-08-23)

Cada comando READ do `ALLOWED_COMMANDS` foi chamado com filtro que devolve zero
resultado; os que omitiram a coleção tiveram o NOME da chave confirmado numa
segunda passada com payload não-vazio (nunca por heurística).

**Omitem a chave → entraram na constante:** `GetOrders`, `GetTransactions`,
`GetTickets`, `GetClients`, `GetProducts` (além das 5 já mapeadas).

**Devolvem `[]` corretamente (nada a fazer):** `GetInvoices`, `GetQuotes`,
`GetProjects`, `GetAnnouncements`, `GetSupportDepartments`, `GetSupportStatuses`,
`GetCurrencies`, `GetPaymentMethods`, `GetOrderStatuses`, `GetActivityLog`,
`GetTLDPricing`.

**Devolvem `""` → já cobertos por `EMPTY_STRING_MEANS_EMPTY_LIST`:**
`GetClientsProducts` (`products`), `GetClientsDomains` (`domains`).

**Inconclusivos** — omitiram a chave, mas a instalação de desenv não tem dado
para confirmar o nome com payload não-vazio: `GetTicketPredefinedCats`,
`GetTicketPredefinedReplies`. **Não** foram adicionados: chave com nome
adivinhado cria campo fantasma, que é pior que a ausência. Reconfirmar numa
instalação que tenha categorias/respostas predefinidas cadastradas.

Para os inconclusivos, o cliente deve continuar tratando `!key` e
`key.length === 0` como equivalentes.

## Risco identificado

Nenhuma tool de impacto crítico está desprotegida pela gate no código atual.
Os comandos que afetam serviços cliente (`ModuleSuspend`, `ModuleUnsuspend`,
`DomainRegister`, `DomainRenew`, `UpgradeProduct`, `AcceptOrder`, `AddOrder`)
e comunicação (`SendEmail`, `SendQuote`) **não estão sequer na allowlist**
(foram removidos em T1 junto com a reclassificação de gate WO-2).

Comandos mutáveis presentes têm gates desligados por padrão. Em particular:
- `CancelOrder` e `DeleteQuote` → DESTRUCTIVE (gate opt-in + `confirm=true`)
- `OpenTicket` + `AddTicketReply` → WRITE; `notify_client=true` exige também COMMS
- `whmcs_chip_assign_service` → WRITE + `confirm=true` + allowlist do cliente dono

---

## Verificação de integridade

Rodar após qualquer mudança de tools:

```bash
# Contar tools reais no código
grep -oh "name: '[a-z_0-9]*'" src/Tools/*.php | sort -u | wc -l

# Contar na documentação
grep -c "^| [0-9]" docs/TOOLS.md

# Fazer diff do allowlist
diff <(grep "'" src/Whmcs/LocalApiClient.php | grep -o "'[A-Z][A-Za-z]*'" | sort -u) \
     <(grep "| Read command mapping will fail if gate mapping missing here" docs/TOOLS.md)
```

Se contagem mismatch: adicionar/remover tool no arquivo correspondente (`src/Tools/*.php`,
`src/Whmcs/LocalApiClient.php`, `docs/TOOLS.md`).

---

## Configurações por tool (Geral)

### `whmcs_get_client` — custom fields visíveis

| Setting | Tipo | Default | Descrição |
|---------|------|---------|-----------|
| `nt_mcp_client_customfields_visible` | CSV de ints | vazio | IDs de custom fields cliente visíveis em view **full**. Se vazio: nenhum custom field é exposto em full (apenas estrutura vazia `[]`). Format: `"5,9,12,134"` — vírgulas e espaços tolerados, IDs ≤ 0 ignorados. View **lite** sempre omite customfields completamente. |

Exemplo: autorizar custom fields 5 (CPF/CNPJ) e 134 (Inscrição Estadual) em full:
```
nt_mcp_client_customfields_visible = 5,134
```

Resultado: `whmcs_get_client(clientid=123, fields="full")` devolve apenas os customfields com id 5 e 134,
rotulados com nome e tipo do campo. Ids não autorizados são silenciosamente omitidos.
