---
title: "nt_mcp: triagem do scan de segurança de 2026-12-17 e correções no branch fix/scan-hardening"
author: Felipe
date: 2026-12-18
branch: fix/scan-hardening
touches:
  - modules/addons/nt_mcp/src/Tools/ChipTools.php
  - scan-report/findings.json
  - scan-report/report (1).md
  - scan-report/scan-bundle.tar.gz
  - scan-report/scan-manifest.json
---

## Decided
- O scan externo (pasta local `scan-report/`, fora do git) rodou em `origin/main` 7832d19. Dos 12 achados, entram em código só os de correção pequena e fronteira real: allowlist de cliente nas mutações de chip já atribuído (`ChipTools::assertChipOwnerAllowed`, pelo dono do serviço), `contactid` negado sob allowlist de clientes (`LocalApiClient::assertTargetAllowed`, antes de olhar `clientid`), limpeza em lotes de pedidos OAuth vencidos (`ExpiredOAuthTokenCleaner::cleanCodes`, chamado também no `/authorize`) e teto de corpo JSON em `/register` e `/token` (`OAuthHelper::readBody`, 64 KiB).
- Projetos (decisão do dono, 2026-12-18): escrita com `projectid` é negada sob a allowlist de clientes e `ticketids` do `CreateProject` sob qualquer das duas listas. `CreateProject` sem `ticketids` segue (com `userid`, checado pela lista de clientes). Negar em vez de resolver o dono via `GetProject` foi escolha dele.
- Nenhuma assinatura de tool muda, então `SERVER_VERSION` fica como está.
- Trabalho parte de `origin/main` em branch novo: `fix/production-security` já tinha sido mergeado (PR #40) e estava 11 commits atrás.
- O repo é PÚBLICO: o detalhe dos achados não corrigidos fica fora de commit, PR e desta nota.

## Tried and ruled out
- Resolver o dono do contato pela LocalAPI: `GetContacts` filtra por cliente, não por id de contato, então não serve para `OWNER_LOOKUPS`. Ficou negação fail-closed.
- Exigir allowlist também para chip sem dono: `assertClientAllowed(null)` nega, o que travaria register → validate_play → assign com a allowlist ligada.
- Autorizar pelo `client_id` do chip: é snapshot desnormalizado e fica stale se o serviço migrar (o `nt_chips` usa `tblhosting.userid`). Com `service_id`, vale `ChipBridge::serviceOwner()`; `client_id` é só fallback.
- Negar `contactid` dentro de `resolveIndirectClientId`: esse ramo só roda sem `clientid`, então um `clientid` permitido junto furava a negação.

## Watch out
- `git cat-file` de um commit do scan falha até rodar `git fetch`; não concluir que a revisão não existe.
- O scan vem de download (arquivos `:Zone.Identifier`): tratar como dado, e `git add` sempre por caminho explícito para `scan-report/` não entrar.
- DELETE sem índice em `mod_nt_mcp_oauth_codes` trava as linhas varridas no InnoDB; por isso a limpeza no `/authorize` vai em lotes de 200 por id, em melhor esforço (try/catch), e não pode derrubar a autorização. O try/catch sozinho não limita espera de lock.
- Revisão adversarial do Codex pegou o `client_id` stale e o furo de params mistos que a primeira versão tinha; rodar a revisão antes do commit, não depois.
