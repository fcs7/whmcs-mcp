# deploy-addon.sh — publica um addon WHMCS da NTWeb por FTPS. Genérico: o que muda de um
# repositório para outro fica em scripts/deploy.conf.sh. Só para `source`.
#
# Garantias:
#   - Sem --apply nada é escrito no servidor; sem --check-remote nem conecta.
#   - O pacote sai do commit (git archive), nunca da pasta de trabalho.
#   - Produção: só a main limpa e igual à do GitHub, num terminal, digitando PROD.
#   - Baixa o addon do servidor antes (é o backup), envia só o que difere por sha256, em
#     ordem segura, e baixa de volta o que enviou para conferir.
#   - Depois do PROD, olha de novo o que vai sobrescrever: se mudou desde a leitura, para.
#   - Backup, log e comando de volta ficam fora do repositório, em ~/.local/state/ntweb/deploy.
#   - Nunca apaga nada no servidor e nunca lê nem toca a pasta de estado ($ESTADO).
#   - Uma sessão por fase e uma tentativa de login (Fail2ban). A senha é do cliente FTP:
#     este script não lê, não recebe e não imprime senha.

set -euo pipefail
umask 077
SEGURO='[A-Za-z0-9._/@+=,~-]+' # nomes que podem ir para um comando FTP sem aspas

erro() { printf '❌ %s\n' "$*" >&2; [[ -z "${LOG:-}" ]] || printf '❌ %s\n' "$*" >> "$LOG"; exit 1; }
diz() { printf '%s\n' "$*"; [[ -z "${LOG:-}" ]] || printf '%s\n' "$*" >> "$LOG"; }

ajuda() {
  cat <<EOF
Uso: bash $0 [--check-remote | --apply]

  (sem opção)      ensaio sem conexão: monta o pacote e confere.
  --check-remote   lê o servidor e mostra o que mudaria. Não escreve nada.
  --apply          publica. Em produção exige a main igual à do GitHub e digitar PROD.

Ambiente: $AMBIENTE ($SITE). Addon: $ADDON
EOF
}

# Host, usuário e site ficam fora do repositório; a senha, só no cliente FTP.
ambiente() {
  local arq="${DEPLOY_SERVIDORES:-$HOME/.config/ntweb/deploy-servidores.sh}" v
  [[ -f "$arq" ]] || erro "falta $arq. Modelo: scripts/deploy.servidores.exemplo.sh"
  HOST="" USUARIO="" RAIZ="" SITE=""
  # shellcheck disable=SC1090
  source "$arq"
  for v in HOST USUARIO SITE; do
    [[ "${!v}" =~ ^[A-Za-z0-9._-]+$ ]] || erro "$v vazio ou inválido para '$AMBIENTE' em $arq"
  done
  LOGIN=(-u "$USUARIO")
  if [[ -n "${DEPLOY_TESTE_RAIZ:-}" ]]; then HOST=file:/// RAIZ="$DEPLOY_TESTE_RAIZ" LOGIN=(); fi
}

fim() {
  local rc=$?
  if [[ $rc -ne 0 && "${FASE:-}" == envio ]]; then
    printf '⚠️  O envio começou e não terminou bem: o servidor pode estar pela metade.\n   Para voltar ao que estava:\n   %s\n' "$(comando_volta)" >&2
  fi
  [[ -z "${TRAB:-}" ]] || rm -rf "$TRAB"
}

comando_volta() { echo "lftp --norc ${LOGIN[*]} -e \"source $SAIDA/voltar.txt\" $HOST"; }

# Um login por chamada. Sem senha cadastrada, o cliente FTP a pede no terminal sem escrever nada:
# por isso le_servidor avisa antes. Tirá-lo do terminal faria o Ctrl+C não chegar nele.
sessao() { # nome, comandos, arquivo de saída (padrão: o log)
  local arq="$TRAB/sessao-$1"
  cat > "$arq" <<EOF
set cmd:fail-exit yes
set ssl:verify-certificate yes
set ssl:check-hostname yes
set ftp:ssl-force yes
set ftp:ssl-protect-data yes
set ftp:passive-mode yes
set ftp:list-options -a
set net:max-retries 1
set net:timeout 30
set xfer:make-backup no
$2
bye
EOF
  lftp --norc "${LOGIN[@]}" -e "source $arq" "$HOST" < /dev/null >> "${3:-$LOG}" 2>&1
}

trava_git() {
  local problemas=() sujo
  git -C "$REPO" fetch --quiet origin main || problemas+=("não consegui atualizar a main do GitHub")
  SHA="$(git -C "$REPO" rev-parse HEAD)"
  sujo="$(git -C "$REPO" status --porcelain)"
  [[ -z "$sujo" ]] || problemas+=("há alterações sem commit, que não entram no pacote")
  if [[ "$AMBIENTE" == prod && "$SHA" != "$(git -C "$REPO" rev-parse -q --verify origin/main || true)" ]]; then
    problemas+=("o commit ${SHA:0:7} não é a main do GitHub (para usar a main: git checkout --detach origin/main)")
  fi
  diz "Commit: ${SHA:0:7} ($(git -C "$REPO" log -1 --format=%s "$SHA"))"
  [[ ${#problemas[@]} -gt 0 ]] || return 0
  printf '⚠️  %s\n' "${problemas[@]}" >&2
  [[ $APLICAR -eq 0 || "$AMBIENTE" != prod ]] || erro "Produção recusada antes de conectar."
}

monta_pacote() {
  local f ruim
  mkdir -p "$TRAB/git"
  git -C "$REPO" archive "$SHA" -- "$ADDON" | tar -xf - -C "$TRAB/git"
  PACOTE="$TRAB/git/$ADDON"
  if [[ -f "$PACOTE/composer.lock" ]]; then
    composer install --working-dir="$PACOTE" --no-dev --no-interaction --no-progress \
      --optimize-autoloader --ignore-platform-req=ext-iconv >> "$LOG" 2>&1 || erro "composer install falhou: $LOG"
  fi
  rm -rf "${PACOTE:?}/$ESTADO"
  (cd "$PACOTE" && find . -type f -printf '%P\n') | { grep -E "$NAO_SOBE" || true; } | while IFS= read -r f; do rm -f "$PACOTE/$f"; done
  find "$PACOTE" -type l | grep -q . && erro "o pacote tem link simbólico"
  ruim="$(cd "$PACOTE" && find . -mindepth 1 -printf '%P\n' | LC_ALL=C grep -vxE "$SEGURO" || true)"
  [[ -z "$ruim" ]] || erro "nome de arquivo inseguro no pacote: $ruim"
  confere_sintaxe
  [[ -f "$PACOTE/$(basename "$ADDON").php" ]] || erro "pacote sem o arquivo principal do addon"
  # Diz, no servidor, qual commit está no ar.
  printf '{"git_sha": "%s"}\n' "$SHA" > "$PACOTE/BUILD.json"
  diz "Pacote: $(find "$PACOTE" -type f | wc -l) arquivos."
}

# O PHP desta máquina costuma ser mais novo que o do servidor e aceita o que lá é erro fatal.
confere_sintaxe() {
  local imagem="php:$PHP_SERVIDOR-cli-bookworm" rodar=(bash -c)
  # shellcheck disable=SC2016
  local cmd='cd "$0" && find . -name "*.php" -not -path "./vendor/*" -print0 | xargs -0 -r -n1 -P4 php -l'
  if [[ "$(php -r 'echo PHP_MAJOR_VERSION, ".", PHP_MINOR_VERSION;' 2>/dev/null)" == "$PHP_SERVIDOR" ]]; then
    "${rodar[@]}" "$cmd" "$PACOTE" >> "$LOG" 2>&1 || erro "erro de sintaxe no PHP $PHP_SERVIDOR. Log: $LOG"
  elif docker image inspect "$imagem" > /dev/null 2>&1; then
    docker run --rm --network none -v "$PACOTE:/pacote:ro" "$imagem" "${rodar[@]}" "$cmd" /pacote >> "$LOG" 2>&1 \
      || erro "erro de sintaxe no PHP $PHP_SERVIDOR. Log: $LOG"
  else
    [[ $APLICAR -eq 0 || "$AMBIENTE" != prod ]] || erro "não há PHP $PHP_SERVIDOR aqui para conferir a sintaxe (docker pull $imagem)"
    diz "⚠️  Sintaxe não conferida: falta o PHP $PHP_SERVIDOR (docker pull $imagem)."
    return 0
  fi
  diz "Sintaxe conferida no PHP $PHP_SERVIDOR."
}

lista() { # pasta → "sha256  caminho" ordenado pelo caminho, só nomes seguros
  (cd "$1" && LC_ALL=C find . -regextype posix-extended -type f -regex "$SEGURO" -printf '%P\0' | xargs -0 -r sha256sum --) | LC_ALL=C sort -k2
}

le_servidor() {
  diz "Lendo o servidor (serve de backup): $SAIDA/addon"
  diz "Leva alguns minutos. Se não sair daqui, falta cadastrar no cliente FTP a senha de $USUARIO em $HOST."
  mkdir -p "$SAIDA/addon"
  sessao leitura "cls -1 $RAIZ/configuration.php
mirror --parallel=4 --no-perms --no-symlinks -x '^$ESTADO/' $RAIZ/$ADDON $SAIDA/addon" \
    || erro "leitura do servidor falhou; nada foi enviado. Primeira instalação é manual. Log: $LOG"
  [[ -f "$SAIDA/addon/$(basename "$ADDON").php" ]] || erro "o backup veio sem o arquivo principal; nada foi enviado"
}

compara() { # gera $TRAB/plano: "situação caminho"
  lista "$PACOTE" > "$TRAB/novo"
  lista "$SAIDA/addon" > "$TRAB/atual"
  LC_ALL=C join -1 2 -2 2 -a 1 -a 2 -e - -o 0,1.1,2.1 "$TRAB/novo" "$TRAB/atual" | awk '
    $2 == "-" { print "SOBRA", $1; next }
    $3 == "-" { print "NOVO", $1; next }
    { print ($2 == $3 ? "IGUAL" : "MUDOU"), $1 }' > "$TRAB/plano"
  local l vendor
  # Sobras de vendor/, e o resto dele quando passa de 20, só no log: podem ser milhares.
  vendor="$(awk '($1 == "NOVO" || $1 == "MUDOU") && $2 ~ /^vendor\//' "$TRAB/plano" | wc -l)"
  LC_ALL=C sort "$TRAB/plano" | awk -v log_="$LOG" -v curto="$((vendor <= 20))" '
    $1 == "IGUAL" { next }
    { linha = "   " $1 "  " $2 }
    $2 ~ /^vendor\// && ($1 == "SOBRA" || !curto) { print linha >> log_; next }
    { print linha }' > "$TRAB/tela"
  while IFS= read -r l; do diz "$l"; done < "$TRAB/tela"
  while IFS= read -r -d '' l; do
    diz "⚠️  Nome fora do padrão no servidor, ignorado: $(printf %q "$l")"
  done < <(cd "$SAIDA/addon" && LC_ALL=C find . -regextype posix-extended -type f ! -regex "$SEGURO" -printf '%P\0')
  diz "Resumo: $(conta NOVO) novos, $(conta MUDOU) mudaram, $(conta IGUAL) iguais, $(conta SOBRA) só no servidor (ficam lá). Em vendor/, vão subir $vendor. Lista completa: $LOG"
  por_fora
  avisa_ativos
}
conta() { awk -v s="$1" '$1 == s' "$TRAB/plano" | wc -l; }

# O deploy não apaga nada: arquivo removido do repositório que o addon carrega sozinho segue valendo.
avisa_ativos() {
  local situacao arq
  while read -r situacao arq; do
    [[ "$situacao" == SOBRA && "$arq" =~ ${CARREGA_SOZINHO:-^$} ]] || continue
    diz "⚠️  Não está no commit, mas continua ATIVO até ser apagado no servidor: $arq"
  done < "$TRAB/plano"
}

# Alguém mexeu direto no servidor? Compara o que está lá com o commit do BUILD.json de lá.
por_fora() {
  local antes hash arq achou=0
  antes="$(sed -nE 's/.*"git_sha": *"([0-9a-f]{40})".*/\1/p' "$SAIDA/addon/BUILD.json" 2>/dev/null || true)"
  if [[ -z "$antes" ]] || ! git -C "$REPO" cat-file -e "$antes^{commit}" 2>/dev/null; then
    diz "⚠️  O servidor não diz de qual commit veio: não dá para saber se algo foi editado direto lá."
    return 0
  fi
  while read -r hash arq; do
    [[ "$arq" != vendor/* && "$arq" != BUILD.json ]] || continue
    if git -C "$REPO" cat-file -e "$antes:$ADDON/$arq" 2>/dev/null; then
      [[ "$(git -C "$REPO" show "$antes:$ADDON/$arq" | sha256sum | cut -d' ' -f1)" == "$hash" ]] && continue
      diz "⚠️  Editado direto no servidor desde ${antes:0:7}: $arq"
    else
      # Resto de versão antiga (o deploy não apaga nada) não conta.
      [[ -z "$(git -C "$REPO" log -1 --format=%h "$antes" -- "$ADDON/$arq")" ]] || continue
      diz "⚠️  Criado direto no servidor, não existe no repositório: $arq"
    fi
    achou=1
  done < "$TRAB/atual"
  while IFS= read -r -d '' arq; do
    arq="${arq#"$ADDON/"}"
    [[ ! -e "$SAIDA/addon/$arq" && "$arq" != "$ESTADO"/* && ! "$arq" =~ $NAO_SOBE ]] || continue
    diz "⚠️  Apagado direto no servidor (ou trocado por um link) desde ${antes:0:7}: $arq"
    achou=1
  done < <(git -C "$REPO" ls-tree -r -z --name-only "$antes" -- "$ADDON/")
  [[ $achou -eq 1 ]] || diz "✔ Fora de vendor/, nada foi mexido direto no servidor desde ${antes:0:7}."
}

# Quem é usado sobe antes de quem usa; o arquivo principal e o carimbo, por último.
em_ordem() {
  awk -v principal="$(basename "$ADDON").php" '
    $1 != "NOVO" && $1 != "MUDOU" { next }
    { g = 5 }
    $2 ~ /\// { g = 4 }
    $2 ~ /^(src|lib)\// { g = 2 }
    $2 ~ /^vendor\// { g = 1 }
    $2 ~ /^vendor\/composer\// { g = 3 }
    $2 == "vendor/composer/autoload_static.php" { g = 3.1 }
    $2 == "vendor/composer/autoload_real.php" { g = 3.2 }
    $2 == "vendor/autoload.php" { g = 3.3 }
    $2 == principal { g = 6 }
    $2 == "BUILD.json" { g = 7 }
    { print g, $1, $2 }' "$TRAB/plano" | LC_ALL=C sort -k1,1n -k3 | cut -d' ' -f2-
}

confirma() {
  [[ "$AMBIENTE" == prod ]] || return 0
  local resposta
  [[ -t 0 && -t 1 ]] || erro "produção exige um terminal; nada foi enviado"
  read -r -p "Digite PROD para publicar em $SITE: " resposta
  [[ "$resposta" == PROD ]] || erro "cancelado; nada foi enviado"
}

# Entre a leitura e o PROD pode passar muito tempo, e a leitura não vê links simbólicos: um envio
# por cima apagaria a mudança de outra pessoa, e a volta não a devolveria.
reconfere() {
  # O primeiro comando é fatal: login recusado ou queda não pode passar por "arquivo ausente".
  local situacao arq comandos="cls -1 $RAIZ/configuration.php"$'\n' mudou
  while read -r situacao arq; do
    if [[ "$situacao" == NOVO ]]; then
      comandos+="cls -1 $RAIZ/$ADDON/$arq && echo @@EXISTE $arq || echo ausente"$'\n'
    else
      mkdir -p "$TRAB/antes/$(dirname "$arq")"
      comandos+="get $RAIZ/$ADDON/$arq -o $TRAB/antes/$arq"$'\n'
    fi
  done < "$TRAB/ordem"
  sessao reconferencia "$comandos" "$TRAB/reconferencia" \
    || { cat "$TRAB/reconferencia" >> "$LOG"; erro "não consegui olhar o servidor de novo; nada foi enviado. Log: $LOG"; }
  mudou="$(sed -n 's/^@@EXISTE //p' "$TRAB/reconferencia")"
  while read -r situacao arq; do
    [[ "$situacao" == NOVO ]] || cmp -s "$SAIDA/addon/$arq" "$TRAB/antes/$arq" || mudou+=" $arq"
  done < "$TRAB/ordem"
  [[ -z "$mudou" ]] || erro "o servidor mudou depois da leitura (ou há um link no lugar do arquivo): $(xargs <<< "$mudou"). Nada foi enviado; rode de novo."
}

envia() {
  local situacao arq dir comandos="" apagar="" destino="$RAIZ/$ADDON"
  local -A criada=()
  printf 'set cmd:fail-exit yes\nset ssl:verify-certificate yes\nset ftp:ssl-force yes\nset ftp:ssl-protect-data yes\nset net:max-retries 1\nset xfer:make-backup no\n' > "$SAIDA/voltar.txt"
  while read -r situacao arq; do
    dir="$(dirname "$arq")"
    if [[ "$situacao" == NOVO ]]; then
      if [[ "$dir" != . && ! -d "$SAIDA/addon/$dir" && -z "${criada[$dir]:-}" ]]; then
        comandos+="mkdir -p -f $destino/$dir"$'\n'
        criada[$dir]=1
      fi
      apagar+="rm -f $destino/$arq || echo ausente"$'\n'
    else
      printf 'put %s/addon/%s -o %s/%s\n' "$SAIDA" "$arq" "$destino" "$arq" >> "$SAIDA/voltar.txt"
    fi
    comandos+="put $PACOTE/$arq -o $destino/$arq"$'\n'
  done < "$TRAB/ordem"
  # Primeiro devolve o que mudou; apagar os novos vem depois e tolera os que nem chegaram.
  printf '%sbye\n' "$apagar" >> "$SAIDA/voltar.txt"
  diz "Enviando $(wc -l < "$TRAB/ordem") arquivos. Se precisar voltar ao que estava: $(comando_volta)"
  FASE=envio
  sessao envio "$comandos" || erro "envio falhou. Log: $LOG"
}

confere() {
  local situacao arq comandos=""
  mkdir -p "$TRAB/volta"
  while read -r situacao arq; do
    mkdir -p "$TRAB/volta/$(dirname "$arq")"
    comandos+="get $RAIZ/$ADDON/$arq -o $TRAB/volta/$arq"$'\n'
  done < "$TRAB/ordem"
  sessao conferencia "$comandos" || erro "não consegui baixar de volta para conferir. Log: $LOG"
  while read -r situacao arq; do
    cmp -s "$PACOTE/$arq" "$TRAB/volta/$arq" || erro "o servidor recebeu diferente: $arq"
  done < "$TRAB/ordem"
  FASE=""
  diz "✔ Conferido: o que está no servidor é igual ao pacote."
}

testa_site() {
  local item esperado rota veio falhou=0
  for item in "${SITE_ESPERA[@]}"; do
    esperado="${item%% *}" rota="${item#* }"
    veio="$(curl --silent --output /dev/null --max-time 20 --write-out '%{http_code}' "https://$SITE$rota" || true)"
    if [[ "$veio" == "$esperado" ]]; then diz "✔ $veio $rota"; else diz "❌ $rota respondeu $veio, esperado $esperado"; falhou=1; fi
  done
  [[ $falhou -eq 0 ]] || erro "publicado, mas o site não respondeu como esperado. Para voltar: $(comando_volta)"
}

principal() {
  local pasta
  APLICAR=0 LER=0 FASE="" LOG="" TRAB=""
  ambiente
  case "${1:-}" in
    "") ;;
    --check-remote) LER=1 ;;
    --apply) LER=1 APLICAR=1 ;;
    -h | --help) ajuda; exit 0 ;;
    *) ajuda >&2; exit 2 ;;
  esac
  [[ $# -le 1 ]] || { ajuda >&2; exit 2; }
  [[ "$ESTADO" =~ ^[a-z0-9_-]+$ ]] || erro "ESTADO inválido na configuração"

  trap fim EXIT
  trap 'exit 130' INT
  trap 'exit 143' TERM HUP
  pasta="${XDG_STATE_HOME:-$HOME/.local/state}/ntweb/deploy/$(basename "$ADDON")"
  mkdir -p "$pasta"
  if [[ $APLICAR -eq 1 ]]; then
    exec 9> "$pasta/$AMBIENTE.trava"
    flock -n 9 || erro "outro deploy de $AMBIENTE está em andamento neste computador"
  fi
  SAIDA="$(mktemp -d "$pasta/$AMBIENTE-$(date +%Y%m%d-%H%M%S)-XXXX")"
  LOG="$SAIDA/deploy.log"
  : > "$LOG"
  TRAB="$(mktemp -d)"
  [[ "$SAIDA$TRAB$RAIZ" =~ ^$SEGURO$ ]] || erro "caminho com caractere inseguro: $SAIDA"

  diz "== $ADDON → $AMBIENTE ($SITE) =="
  trava_git
  monta_pacote
  if [[ $LER -eq 0 ]]; then
    diz "Ensaio sem conexão concluído. Para ver o que mudaria: --check-remote"
    rm -rf "$SAIDA"
    return 0
  fi
  le_servidor
  compara
  em_ordem > "$TRAB/ordem"
  if [[ $APLICAR -eq 0 ]]; then diz "Só leitura: nada foi enviado."; return 0; fi
  if [[ ! -s "$TRAB/ordem" ]]; then diz "O servidor já está igual ao commit: nada a enviar."; return 0; fi
  confirma
  reconfere
  envia
  confere
  testa_site
  diz "✅ Publicado: ${SHA:0:7} em $SITE. Backup: $SAIDA"
  diz "Para voltar ao que estava: $(comando_volta)"
  avisa_ativos
  diz "$DEPOIS"
}
