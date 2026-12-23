# Configuração do deploy deste repositório, usada por scripts/lib/deploy-addon.sh.
ADDON=modules/addons/nt_mcp                                  # mesmo caminho no repositório e no servidor
ESTADO=data                                                  # sessões, cache e backups que o servidor grava: nunca tocar
NAO_SOBE='^(tests|docs|deploy)/|^phpunit\.xml$|^vendor/bin/|(^|/)\.git' # existe no repositório, não vai para o servidor
CARREGA_SOZINHO='^src/Tools/'                                # o SDK registra toda classe desta pasta: arquivo que sobra lá segue ativo
PHP_SERVIDOR=8.1                                             # versão que roda o addon em produção e no DEV
SITE_ESPERA=("200 /" "401 /modules/addons/nt_mcp/mcp.php")
if [[ "$AMBIENTE" == prod ]]; then
  SITE_ESPERA+=("404 /modules/addons/nt_mcp/vendor/autoload.php" "404 /modules/addons/nt_mcp/data/")
fi
DEPOIS='Falta no WHMCS: abrir a lista de Módulos Addon (roda a atualização se a versão mudou) e recarregar o
PHP-FPM do domínio (OPcache). Depois, testar uma conexão MCP e o Activity Log.'
