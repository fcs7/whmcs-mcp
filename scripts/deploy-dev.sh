#!/usr/bin/env bash
# Publica o addon no DEV. Igual ao de produção, mas aceita qualquer branch e não pede PROD.
REPO="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
AMBIENTE=dev
source "$REPO/scripts/deploy.conf.sh"
source "$REPO/scripts/lib/deploy-addon.sh"
principal "$@"
