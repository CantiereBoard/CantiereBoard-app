#!/usr/bin/env bash
# Lancia le prove automatiche (docs/prove-automatiche.md).
#
#   bash docker/prove.sh                 tutte
#   bash docker/prove.sh --filter Isol   solo quelle il cui nome contiene «Isol»
#
# Gli argomenti passano a phpunit così come sono.
#
# Le prove girano in un container usa e getta con l'immagine dell'applicazione,
# accanto a quello acceso, e usano un database a parte, `cantiereboard_test`,
# sullo stesso MariaDB: lo svuotano e lo riempiono a ogni giro. Il database
# vero non lo toccano, e il programma acceso non se ne accorge. Lo script crea
# il database di prova se manca e dà all'utente dell'applicazione i permessi
# su quello solo.

set -euo pipefail

cd "$(dirname "$0")/.."

if ! docker compose ps --status running --services | grep -qx db; then
    echo "Il database è spento: accendilo con «docker compose up -d db»." >&2
    exit 1
fi

if [ ! -x src/vendor/bin/phpunit ]; then
    echo "Manca phpunit in src/vendor: le dipendenze sono state installate senza quelle di sviluppo." >&2
    echo "Installale con: docker compose exec app composer install --no-interaction --prefer-dist" >&2
    exit 1
fi

echo "==> database di prova"
# Le credenziali le legge il container dal proprio ambiente, come nel backup.
docker compose exec -T db sh -c '
    mariadb -uroot -p"$MYSQL_ROOT_PASSWORD" -e "
        CREATE DATABASE IF NOT EXISTS cantiereboard_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
        GRANT ALL PRIVILEGES ON cantiereboard_test.* TO \`$MYSQL_USER\`@\`%\`;"'

echo "==> prove"
# Come www-data, il proprietario di storage/: i file che le prove scrivono
# (storage/framework/testing) non devono restare di root.
#
# DB_DATABASE va dato anche qui. Compose lo mette nell'ambiente del container
# (docker-compose.yml), e PHP lo copia in $_SERVER, che Laravel legge prima di
# $_ENV: il force="true" di phpunit.xml scrive solo $_ENV e putenv, e perdeva.
# Le prove partivano sul database vero, e le fermava solo il controllo in
# tests/TestCase.php.
docker compose run --rm --no-deps -T --user www-data -e DB_DATABASE=cantiereboard_test --entrypoint php app \
    -d memory_limit=1G vendor/bin/phpunit "$@"
