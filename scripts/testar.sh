#!/bin/sh
# Roda a suíte de testes dentro do container composer:2 (instala o vendor/ se faltar).
# Uso: scripts/testar.sh [argumentos do phpunit, ex.: --filter BancoGeradorTest]
docker run --rm -u "$(id -u):$(id -g)" -v "$PWD:/app" -w /app composer:2 \
    sh -c '[ -d vendor ] || composer install -q --ignore-platform-reqs; php vendor/bin/phpunit "$@"' sh "$@"
