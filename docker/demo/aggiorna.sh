#!/usr/bin/env bash
# Porta la demo all'ultima versione del codice. Si lancia dalla copia della
# demo (vedi docs/demo.md), a mano insieme al rilascio della produzione oppure
# dal cron, prima del ripristino notturno.
#
#   bash docker/demo/aggiorna.sh
#
# Fa solo i passi che servono: l'immagine si ricostruisce sempre (se il
# Dockerfile non è cambiato Docker usa la cache e ci mette pochi secondi), il
# frontend solo se sono cambiati file del frontend. Poi le migrazioni, e alle
# tre di notte il ripristino rigenera i dati con il seeder nuovo. Con
# `--ripristina` li rigenera subito.
#
# Si rifiuta di girare fuori da una copia con DEMO=true: sulla produzione i
# passi di rilascio sono quelli di docs/operazioni.md, scelti a mano.

set -euo pipefail

cd "$(dirname "$0")/../.."

if ! grep -qE '^DEMO=true' src/.env 2>/dev/null; then
    echo "Questa non è la copia della demo (manca DEMO=true in src/.env)." >&2
    exit 1
fi

prima=$(git rev-parse HEAD)
git pull --ff-only
dopo=$(git rev-parse HEAD)

if [ "$prima" = "$dopo" ] && [ "${1:-}" != "--ripristina" ]; then
    echo "==> già all'ultima versione ($dopo)"
    exit 0
fi

echo "==> $prima -> $dopo"

docker compose build app

if [ "$prima" != "$dopo" ] && git diff --name-only "$prima" "$dopo" | grep -qE '^src/(resources/(js|css)/|package(-lock)?\.json|vite\.config\.js)'; then
    echo "==> frontend"
    docker compose run --rm --no-deps node sh -c "npm ci && npm run build"
fi

docker compose up -d

# Con l'immagine nuova `up -d` ricrea `app`, e il suo entrypoint lancia da sé
# `migrate --seed`. Lanciarne un secondo adesso vuol dire due migrazioni sullo
# stesso database nello stesso istante: una crea la tabella, l'altra la trova
# già lì e fallisce con «Base table or view already exists». Si aspetta che
# l'entrypoint abbia finito, cioè che il processo 1 sia diventato php-fpm.
echo "==> attendo l'avvio di app"
for _ in $(seq 1 100); do
    if [ "$(docker compose exec -T app cat /proc/1/comm 2>/dev/null)" = "php-fpm" ]; then
        break
    fi
    sleep 3
done

if [ "$prima" != "$dopo" ] && git diff --name-only "$prima" "$dopo" | grep -qE '^src/composer\.(json|lock)$'; then
    echo "==> dipendenze PHP"
    # Da un container a parte: `app` sta su una rete senza uscita e Packagist
    # non lo raggiunge (vedi «Due reti» in docker-compose.demo.yml).
    docker compose run --rm composer install --no-interaction --prefer-dist --optimize-autoloader
fi

docker compose exec app php artisan migrate --force
docker compose exec app php artisan optimize:clear

if [ "${1:-}" = "--ripristina" ]; then
    docker compose exec -u www-data app php artisan demo:ripristina --forza
fi

echo "==> demo aggiornata"
