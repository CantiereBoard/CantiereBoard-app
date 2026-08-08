#!/bin/bash
# Avvio dello scheduler di Laravel.
#
# Non riusa l'entrypoint di `app` di proposito: quello esegue composer install e
# `migrate --seed`, e due container che migrano lo stesso database nello stesso
# istante si pestano i piedi. Qui aspettiamo che sia `app` ad aver finito.
#
# `migrate:status` è la condizione giusta da attendere: fallisce sia se le
# dipendenze non sono ancora installate, sia se il database non risponde, sia se
# la tabella delle migrazioni non esiste ancora. Quando passa, c'è tutto.
set -e

cd /var/www/html

echo "==> scheduler: attendo che l'applicazione sia pronta..."

until [ -d vendor ] && php artisan migrate:status >/dev/null 2>&1; do
    sleep 3
done

echo "==> scheduler: avvio (promemoria delle lavorazioni ogni minuto)"

exec php artisan schedule:work
