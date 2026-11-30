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

# I promemoria veri partono da qui: senza questa riga le notifiche verso un
# servizio ospitato sulla stessa macchina fallirebbero ogni notte, anche con
# il pulsante di prova che dice di sì. Dettagli e motivi nello script.
bash /usr/local/bin/rete-interna.sh || true

# Da qui in poi come www-data, lo stesso utente di php-fpm. Da root, ogni
# cosa scritta in storage — le cartelle della cache, i file temporanei, il log
# — resterebbe di root, e php-fpm non potrebbe più scriverci: la cache dei
# calendari personali falliva così, con un «Calendario non leggibile» che non
# diceva niente. Il chown di `app` all'avvio non basta, perché lo scheduler
# scrive dopo. rete-interna.sh resta sopra: tocca /etc/hosts e vuole root.
COME_WWW="setpriv --reuid=www-data --regid=www-data --init-groups"

echo "==> scheduler: attendo che l'applicazione sia pronta..."

until [ -d vendor ] && $COME_WWW php artisan migrate:status >/dev/null 2>&1; do
    sleep 3
done

# Quello che lo scheduler aveva lasciato di root quando girava come root.
chown -R www-data:www-data storage/framework storage/logs || true

echo "==> scheduler: avvio come www-data (promemoria delle lavorazioni ogni minuto)"

exec $COME_WWW php artisan schedule:work
