---
title: "NT MCP PR #41 whmcs_ops_summary: revisão, correções e alvo de validação"
author: Felipe
date: 2026-12-16
branch: feat/ops-summary
cost: { minutes: 30, tokens: 184299 }
touches:
  - CLAUDE.md
  - modules/addons/nt_mcp/docs/TOOLS.md
  - modules/addons/nt_mcp/src/Tools/DashboardTools.php
  - modules/addons/nt_mcp/tests/Tools/DashboardToolsTest.php
---

## Decided
- PR #41 (whmcs_ops_summary 2.9.2): bloqueios reais eram exceção downstream derrubando o resumo (LocalApiClient lança DownstreamFailureException em falha não classificada), pedidos sem dedup entre páginas e totalresults ausente tratado como zero. Corrigido em 48dc1fa com read() por seção (AuthorizationException continua subindo), dedup por id e late_unknown.
- include_subject NÃO é exposição nova: whmcs_list_tickets fields=lite (ResponseRedactor::TICKET_LIST_LITE_KEEP) já devolve subject cru ao mesmo token; o defeito era a descrição prometer máscara. Texto agora diz "melhor esforço".
- Codex rodada 2: APROVAR COM RESSALVAS; pendentes baratos B01 (página repetida + vazia sem total), B02 (byte NUL na data -> ValueError), B03 (_at do upstream), A05 (última leitura do ticket vence).

## Tried and ruled out
- Suspeita de cache de discovery não invalidar: falso, version do addon = McpSdkAdapter::SERVER_VERSION e nt_mcp_upgrade apaga/reaquece mcp_elements.json.
- ToolAnnotations na allowlist de unserialize: DTO readonly sem métodos mágicos; seguro.

## Watch out
- Conector claude.ai "NT-MCP" aponta para PRODUÇÃO (client Claude em uso no banco de novo.ntweb.net.br); para validar no desenv usar o servidor Claude Code "whmcs-desenv" (hoje só no escopo do projeto modulo-chips).
- Desenv estava em 2.9.0: deploy da main leva também o PR #40 (OAuth), pode exigir reconectar.
- CLAUDE.md do repo manda usar FTP_PASS do .env.deploy do tema; está inválido desde 2026-09-29 — usar lftp -u desenvnt5442 com netrc e TLS verificado.
- Cada execução da tool grava 10–26 eventos no tblactivitylog (API_CALL + API_OK por chamada LocalAPI).
