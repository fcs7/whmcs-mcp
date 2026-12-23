# Copie para ~/.config/ntweb/deploy-servidores.sh e preencha. Vale para todos os addons.
# Sem senha: ela fica no cadastro do cliente FTP da máquina.
case "$AMBIENTE" in
  prod) HOST=ftp.exemplo.com USUARIO=usuario RAIZ="" SITE=www.exemplo.com ;;
  dev) HOST=ftp.exemplo.com USUARIO=usuario-dev RAIZ=/httpdocs SITE=dev.exemplo.com ;;
esac
# RAIZ é a pasta do WHMCS vista por esse login: vazia quando ele já entra nela.
