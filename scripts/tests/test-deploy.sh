#!/usr/bin/env bash
# Testa o deploy com o cliente FTP de verdade, apontado para uma pasta local. Sem rede.
set -euo pipefail
ORIGEM="$(cd "$(dirname "$0")/../.." && pwd)"
T="$(mktemp -d /tmp/deploy-addon-teste.XXXXXX)"
trap 'rm -rf "$T"' EXIT
falha() { echo "❌ $*" >&2; [[ ! -f "$T/saida" ]] || tail -15 "$T/saida" >&2; exit 1; }

# --- repositório de mentira, com "GitHub" local
R="$T/repo" S="$T/servidor" A=modules/addons/nt_mcp
mkdir -p "$R/$A"/{src/Tools,templates,tests,data} "$T/bin"
cp -r "$ORIGEM/scripts" "$R/"
g() { git -C "$R" -c user.name=t -c user.email=t@t "$@"; }
php_() { printf '<?php // %s\n' "$2" > "$R/$A/$1"; }
php_ nt_mcp.php v1; php_ mcp.php v1; php_ src/A.php v1; php_ src/Tools/B.php v1; php_ templates/t.php v1; php_ tests/X.php v1
echo '# proteção' > "$R/$A/.htaccess"; echo segredo-do-repo > "$R/$A/data/.htaccess"
echo antigo > "$R/$A/sobra.php"
git init -q --bare "$T/github.git"
g init -q -b main; g add -A; g commit -q -m v0; g rm -q "$A/sobra.php"; g commit -q -m v1; g remote add origin "$T/github.git"; g push -q origin main
V1="$(g rev-parse HEAD)"

# --- servidor = pasta com a v1 publicada, estado próprio e uma sobra
publica_v1() {
  rm -rf "$S"; mkdir -p "$S/$A/data/sessions"; echo x > "$S/configuration.php"
  git -C "$R" archive "$V1" -- "$A" | tar -xf - -C "$S"; rm -rf "$S/$A/tests"
  echo sessao > "$S/$A/data/sessions/viva"; echo antigo > "$S/$A/sobra.php"
  printf '{"git_sha": "%s"}\n' "$V1" > "$S/$A/BUILD.json"
}
publica_v1

# curl de mentira: devolve o que a configuração espera, salvo se QUEBRA casar com a rota
cat > "$T/bin/curl" <<'E'
#!/usr/bin/env bash
u="${!#}"; r="/${u#https://*/}"
[[ -z "${QUEBRA:-}" || "$r" != *"$QUEBRA"* ]] || { printf 500; exit; }
case "$r" in */mcp.php) printf 401 ;; */vendor/* | */data/) printf 404 ;; *) printf 200 ;; esac
E
chmod +x "$T/bin/curl"
# PHP do servidor de mentira: responde a versão pedida e confere a sintaxe com o PHP de verdade
export PHP_REAL="$(command -v php)"
printf '#!/bin/sh\n[ "$1" = -r ] && { printf "%%s" "${PHP_FINGE:-8.1}"; exit; }\nexec "$PHP_REAL" "$@"\n' > "$T/bin/php"
printf '#!/bin/sh\nexit 1\n' > "$T/bin/docker"
chmod +x "$T"/bin/*
printf 'HOST=ftp.invalid USUARIO=ninguem SITE=site.invalid\n[[ "$AMBIENTE" == prod || "$AMBIENTE" == dev ]] || SITE=""\n' > "$T/servidores.sh"
export XDG_STATE_HOME="$T/estado" # backup e log dos testes ficam aqui
D="$T/estado/ntweb/deploy/nt_mcp"
export PATH="$T/bin:$PATH" DEPLOY_TESTE_RAIZ="$S" DEPLOY_SERVIDORES="$T/servidores.sh"
roda() { (cd "$R" && bash "scripts/deploy-$1.sh" "${@:2}") > "$T/saida" 2>&1; }
cat > "$T/terminal.py" <<'E'
# Terminal de verdade (pty) que só digita a resposta quando a pergunta aparece.
# ENQUANTO_ESPERA: comando que roda com a pergunta na tela, antes da resposta.
import os, pty, subprocess, sys
resposta, saida, *cmd = sys.argv[1:]
pid, fd = pty.fork()
if pid == 0:
    os.execvp(cmd[0], cmd)
visto = b""
while True:
    try:
        parte = os.read(fd, 4096)
    except OSError:
        break
    if not parte:
        break
    visto += parte
    if b"Digite PROD" in visto and resposta:
        subprocess.run(os.environ.get("ENQUANTO_ESPERA") or "true", shell=True, check=True)
        os.write(fd, resposta.encode() + b"\n")
        resposta = ""
open(saida, "wb").write(visto)
sys.exit(os.waitstatus_to_exitcode(os.waitpid(pid, 0)[1]))
E
no_terminal() { # texto digitado, script, opções
  (cd "$R" && python3 "$T/terminal.py" "$1" "$T/saida" bash "scripts/deploy-$2.sh" "${@:3}")
}
foto() { (cd "$S" && find . -type f -print0 | LC_ALL=C sort -z | xargs -0 sha256sum); }
tem() { grep -qF -- "$1" "$T/saida" || falha "$2"; }
nao_tem() { ! grep -qF -- "$1" "$T/saida" || falha "$2"; }

# 0) sem o arquivo de servidores, ou com ele incompleto, para e diz o que falta
if DEPLOY_SERVIDORES="$T/nada" roda prod; then falha "seguiu sem servidores"; fi
tem 'deploy.servidores.exemplo.sh' "não apontou o modelo"
echo 'HOST=ftp.invalid USUARIO= SITE=site.invalid' > "$T/ruim.sh"
if DEPLOY_SERVIDORES="$T/ruim.sh" roda prod; then falha "aceitou usuário vazio"; fi

# 1) ensaio não conecta; leitura não escreve
antes="$(foto)"
DEPLOY_TESTE_RAIZ=/nao/existe roda prod || falha "ensaio sem conexão falhou"
roda prod --check-remote || falha "leitura falhou"
tem 'SOBRA  sobra.php' "não listou a sobra"
tem 'nada foi mexido direto' "não reconheceu o servidor intacto"
nao_tem viva "leu a pasta de estado"
[[ "$(foto)" == "$antes" ]] || falha "a leitura mudou o servidor"
[[ "$(ls "$D" | wc -l)" -eq 1 ]] || falha "o ensaio sem conexão deixou pasta para trás"

# 2) v2: muda, cria (em pasta nova) e tira arquivo
php_ nt_mcp.php v2; php_ src/A.php v2; mkdir -p "$R/$A/src/Nova/Sub"; php_ src/Nova/Sub/C.php v2; g rm -q "$A/templates/t.php"
g add -A; g commit -q -m v2

# 3) produção recusa sem conectar: main local à frente, árvore suja, sem terminal, sem PROD
if no_terminal PROD prod --apply; then falha "publicou commit que não está no GitHub"; fi
tem 'não é a main do GitHub' "não explicou a recusa"
g push -q origin main
php_ mcp.php sujo
if no_terminal PROD prod --apply; then falha "publicou com alteração sem commit"; fi
g checkout -q -- "$A/mcp.php"
if (cd "$R" && echo PROD | bash scripts/deploy-prod.sh --apply) > "$T/saida" 2>&1; then falha "aceitou PROD vindo de um pipe"; fi
if PHP_FINGE=8.5 no_terminal PROD prod --apply; then falha "publicou sem conferir no PHP do servidor"; fi
tem 'não há PHP 8.1' "não explicou a falta do PHP"
if no_terminal nao prod --apply; then falha "publicou sem digitar PROD"; fi
[[ "$(foto)" == "$antes" ]] || falha "uma recusa mudou o servidor"

# 4) publica: só o que mudou, sem apagar, sem tocar no estado, com carimbo e volta
touch -d '2020-01-01' "$S/$A/mcp.php"
no_terminal PROD prod --apply || falha "publicação falhou"
tem '✅ Publicado' "não confirmou"
grep -q v2 "$S/$A/nt_mcp.php" && grep -q v2 "$S/$A/src/Nova/Sub/C.php" || falha "não publicou a v2"
[[ "$(date -r "$S/$A/mcp.php" +%Y)" == 2020 ]] || falha "reenviou arquivo que não mudou"
[[ -f "$S/$A/sobra.php" && -f "$S/$A/templates/t.php" && "$(cat "$S/$A/data/sessions/viva")" == sessao ]] || falha "apagou algo no servidor"
[[ ! -e "$S/$A/tests" && "$(cat "$S/$A/data/.htaccess")" == segredo-do-repo ]] || falha "subiu o que não devia"
grep -q "$(g rev-parse HEAD)" "$S/$A/BUILD.json" || falha "sem carimbo do commit"
log="$(ls -t "$D"/prod-*/deploy.log | head -1)"
grep -q v1 "$(dirname "$log")/addon/nt_mcp.php" || falha "sem backup do que estava no ar"
[[ -z "$(g status --porcelain --ignored)" ]] || falha "deixou arquivo dentro do repositório"

# 5) a volta gerada desfaz exatamente a publicação
volta="$(sed -nE 's/^Para voltar ao que estava: (.*)$/\1/p' "$log")"
[[ -n "$volta" ]] || falha "não imprimiu como voltar"
grep -qF "Se precisar voltar ao que estava: $volta" "$log" || falha "o log não diz como voltar antes de começar a enviar"
bash -c "$volta" < /dev/null > "$T/saida" 2>&1 || falha "a volta falhou"
[[ "$(foto | grep -v mcp.php)" == "$(grep -v mcp.php <<<"$antes")" ]] || falha "a volta não restaurou o servidor"
grep -q v1 "$S/$A/nt_mcp.php" || falha "a volta deixou a v2"

# 6) nada a enviar quando já está igual; edição direta no servidor é acusada
no_terminal PROD prod --apply || falha "segunda publicação falhou"
no_terminal PROD prod --apply || falha "republicar igual falhou"
tem 'nada a enviar' "reenviou sem mudança"
echo '<?php // remendo' > "$S/$A/src/A.php"; echo x > "$S/$A/src/intruso.php"
roda prod --check-remote || falha "leitura com remendo falhou"
tem 'Editado direto no servidor' "não acusou o remendo"
tem 'Criado direto no servidor, não existe no repositório: src/intruso.php' "não acusou o arquivo criado lá"
nao_tem 'repositório: sobra.php' "acusou resto de versão antiga"
nao_tem 'Apagado direto' "acusou como apagado algo que está lá ou que nunca sobe"
rm "$S/$A/src/intruso.php" "$S/$A/.htaccess"
roda prod --check-remote || falha "leitura sem a proteção falhou"
tem 'desde '"$(g rev-parse --short=7 HEAD)"': .htaccess' "não acusou o arquivo apagado lá"
rm "$S/$A/BUILD.json"; roda prod --check-remote || falha "leitura sem carimbo falhou"
tem 'não diz de qual commit veio' "não avisou que falta carimbo"
nao_tem 'nada foi mexido' "disse que está certo sem poder saber"
nao_tem 'direto no servidor' "acusou edição sem ter com o que comparar"

# 7) problemas param antes de enviar: raiz errada, addon ausente, erro de sintaxe
publica_v1; mv "$S/configuration.php" "$S/x"
if no_terminal PROD prod --apply; then falha "aceitou pasta que não é o WHMCS"; fi
tem 'leitura do servidor falhou' "só percebeu a pasta errada depois do PROD"
mv "$S/x" "$S/configuration.php"; mv "$S/$A" "$S/fora"
if no_terminal PROD prod --apply; then falha "aceitou servidor sem o addon"; fi
[[ ! -e "$S/$A" ]] || falha "criou o addon sem backup"
mv "$S/fora" "$S/$A"
echo '<?php function (' > "$R/$A/src/A.php"; g commit -qam quebrado; g push -q origin main
if no_terminal PROD prod --apply; then falha "publicou PHP quebrado"; fi
grep -q v1 "$S/$A/src/A.php" || falha "enviou antes de conferir a sintaxe"
php_ src/A.php v3; g commit -qam v3; g push -q origin main

# 8) envio interrompido e site fora do ar terminam em erro e dizem como voltar
publica_v1; mkdir -p "$R/$A/src/Nova2"; php_ src/0-primeiro.php v3; php_ src/Nova2/z.php v3; php_ zz.php v3; g add -A; g commit -qm v3b; g push -q origin main
antes="$(foto)"
chmod 500 "$S/$A/src/Tools" "$S/$A"   # src/ aceita, a raiz do addon não: cai no meio
if no_terminal PROD prod --apply; then falha "envio com erro terminou como sucesso"; fi
chmod 700 "$S/$A/src/Tools" "$S/$A"
tem 'pode estar pela metade' "não avisou que ficou pela metade"
[[ -f "$S/$A/src/0-primeiro.php" && ! -e "$S/$A/zz.php" ]] || falha "o teste não parou no meio do envio"
volta="$(grep -aoE 'lftp --norc.*file:///' "$T/saida" | tail -1)"
bash -c "$volta" < /dev/null > "$T/saida" 2>&1 || falha "a volta falhou depois de um envio pela metade"
[[ "$(foto)" == "$antes" ]] || falha "a volta não desfez o envio pela metade"
if QUEBRA=mcp.php no_terminal PROD prod --apply; then falha "site quebrado passou"; fi
tem 'publicado, mas o site' "não disse que já foi publicado"

# 9) DEV aceita branch e não pede PROD
publica_v1; g checkout -q -b teste; php_ src/A.php dev; g commit -qam dev
roda dev --apply || falha "DEV recusou uma branch"
grep -q dev "$S/$A/src/A.php" || falha "DEV não publicou"
nao_tem 'não é a main' "DEV reclamou de publicar uma branch"

# 10) alguém mexe no servidor enquanto o PROD não vem: para sem enviar nada
g checkout -q main
mexe() { # o que acontece, comando, arquivo que a mensagem deve citar
  publica_v1
  if ENQUANTO_ESPERA="$2" no_terminal PROD prod --apply; then falha "publicou por cima: $1"; fi
  tem 'mudou depois da leitura' "não explicou a parada: $1"
  tem "$3" "não disse qual arquivo: $1"
  grep -q v1 "$S/$A/nt_mcp.php" && [[ ! -e "$S/$A/src/0-primeiro.php" ]] || falha "enviou algo: $1"
}
mexe "arquivo editado" "echo remendo > $S/$A/src/A.php" src/A.php
[[ "$(cat "$S/$A/src/A.php")" == remendo ]] || falha "perdeu o remendo feito durante a espera"
mexe "arquivo criado" "echo outro > $S/$A/zz.php" zz.php
[[ "$(cat "$S/$A/zz.php")" == outro ]] || falha "perdeu o arquivo criado durante a espera"
echo alvo > "$T/alvo"
mexe "link no lugar do arquivo" "ln -s $T/alvo $S/$A/zz.php" zz.php
[[ "$(cat "$T/alvo")" == alvo ]] || falha "escreveu através do link"

publica_v1
if ENQUANTO_ESPERA="mv $S/configuration.php $S/x" no_terminal PROD prod --apply; then falha "publicou sem conseguir olhar de novo"; fi
tem 'não consegui olhar o servidor de novo; nada foi enviado' "não explicou que a segunda leitura falhou"
grep -q v1 "$S/$A/nt_mcp.php" || falha "enviou sem conseguir olhar de novo"

# 11) dois deploys ao mesmo tempo: o segundo não começa e o primeiro termina
publica_v1
segundo="cd $R && ! ENQUANTO_ESPERA= python3 $T/terminal.py PROD $T/saida2 bash scripts/deploy-prod.sh --apply"
ENQUANTO_ESPERA="$segundo" no_terminal PROD prod --apply || falha "o primeiro deploy não terminou"
grep -q 'está em andamento' "$T/saida2" || falha "o segundo deploy não foi barrado"

# 12) nomes estranhos no servidor não atrapalham; tool que saiu do repositório é avisada
publica_v1; php_ src/Tools/B.php v3; g commit -qam v3c; g push -q origin main
echo x > "$S/$A/mcp.php copia"; echo x > "$S/$A/-b"; echo x > "$S/$A/"$'quebra\nde linha'; echo x > "$S/$A/src/Tools/Velha.php"
no_terminal PROD prod --apply || falha "nome estranho no servidor impediu a publicação"
tem 'ignorado: mcp.php\ copia' "não avisou do nome com espaço"
nao_tem 'MUDOU  mcp.php' "confundiu 'mcp.php copia' com mcp.php"
tem 'SOBRA  -b' "não listou o arquivo -b"
[[ "$(grep -c 'continua ATIVO.*src/Tools/Velha.php' "$T/saida")" -eq 2 ]] || falha "não avisou da tool que continua ativa"
nao_tem 'servidor: src/Tools/B.php' "disse que uma tool do commit está sobrando"
grep -q v3 "$S/$A/src/Tools/B.php" || falha "não publicou"

# 13) vendor/: poucas mudanças aparecem na tela, muitas só no log
publica_v1; mkdir -p "$R/$A/vendor"; for i in {1..20}; do echo "$i" > "$R/$A/vendor/f$i.php"; done
g add -A; g commit -qm vendor; g push -q origin main
roda prod --check-remote || falha "leitura com vendor falhou"
tem 'NOVO  vendor/f20.php' "escondeu uma lista curta de vendor"
echo x > "$R/$A/vendor/f21.php"; g add -A; g commit -qm vendor21; g push -q origin main
roda prod --check-remote || falha "leitura com vendor grande falhou"
nao_tem 'NOVO  vendor/' "encheu a tela com vendor"
tem 'vão subir 21' "não contou vendor"
grep -q 'NOVO  vendor/f21.php' "$(ls -t "$D"/prod-*/deploy.log | head -1)" || falha "o log não tem a lista completa"

echo 'test-deploy: ok'
