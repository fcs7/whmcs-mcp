#!/usr/bin/env bash
# Publica o addon em PRODUÇÃO. Ensaio é o padrão; ver --help e scripts/lib/deploy-addon.sh.
REPO="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
AMBIENTE=prod
source "$REPO/scripts/deploy.conf.sh"
source "$REPO/scripts/lib/deploy-addon.sh"
principal "$@"
